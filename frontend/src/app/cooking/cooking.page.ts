import { Component, OnDestroy } from '@angular/core';
import { Subscription } from 'rxjs';
import { ActivatedRoute, Router } from '@angular/router';
import { ApiService, MealPlanPreflight, RecipeIngredient } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { CookingProgressService } from '../services/cooking-progress.service';
import { apiErrorMessage } from '../shared/errors';
import { setFlashMessage } from '../shared/flash-message';
import { clockLabel, parseSteps, stepTimers } from './cooking-steps';

/**
 * Cook mode (2026-11-28 redo, modelled on Paprika / Samsung Food / Tasty):
 * 1 · Get ready: the ingredient checklist first (mise en place), then
 * 2 · Cook: one large step at a time (swipe or Back/Next), timers detected from the step text
 * ("simmer 15-20 minutes" → 20 min countdown), the screen kept awake, and Finish on the last step.
 */
@Component({
  selector: 'app-cooking',
  templateUrl: './cooking.page.html',
  styleUrls: ['./cooking.page.scss'],
  standalone: false,
})
export class CookingPage implements OnDestroy {
  preflight?: MealPlanPreflight;
  steps: string[] = [];
  ingredientChecks: boolean[] = [];
  stepIndex = 0;
  loading = false;
  finishing = false;
  confirmingCook = false;
  confirmingWithoutDeduction = false;
  message = '';
  mealPlanId?: number;
  completionNotes = '';
  /** Which phase is shown: gather ingredients first, then cook step by step. */
  phase: 'prep' | 'cook' = 'prep';
  /** Countdown: total length and seconds left; 0 total = no timer set yet. */
  timerMinutes = 5;
  timerTotalSeconds = 0;
  timerRemainingSeconds = 0;
  timerRunning = false;
  timerDone = false;
  /** Shows the finish options after the last step. */
  showFinish = false;
  private timerHandle?: ReturnType<typeof setInterval>;
  /** Wall-clock end of the running countdown: correct even if the phone sleeps or the tab is hidden. */
  private timerEndsAt = 0;
  private wakeLock?: { release: () => Promise<void>; addEventListener?: (type: 'release', listener: () => void) => void };
  private wakeLockPending = false;
  /** True between ionViewWillLeave and the next ionViewWillEnter: nothing may re-acquire the wake lock. */
  private left = true;
  private loadSubscription?: Subscription;
  private swipeStartX?: number;
  private readonly onVisibilityChange = () => {
    if (document.visibilityState !== 'visible' || this.left) return;
    this.tickTimer();              // catch up a countdown that ran while hidden
    if (this.preflight) this.requestWakeLock();
  };

  readonly cookAlertButtons = [
    { text: 'Cancel', role: 'cancel' },
    { text: 'Cook & deduct pantry', role: 'confirm', handler: () => this.finishWithPantryDeduction() },
  ];
  readonly withoutDeductionAlertButtons = [
    { text: 'Cancel', role: 'cancel' },
    { text: 'Mark cooked', role: 'confirm', handler: () => this.finishWithoutPantryDeduction() },
  ];

  constructor(
    private api: ApiService,
    private auth: AuthService,
    private progress: CookingProgressService,
    private route: ActivatedRoute,
    private router: Router,
  ) {}

  ionViewWillEnter(): void {
    const id = Number(this.route.snapshot.paramMap.get('id'));
    if (!Number.isInteger(id) || id < 1 || !this.auth.user?.id) {
      this.router.navigateByUrl('/tabs/meal-plan', { replaceUrl: true });
      return;
    }
    this.mealPlanId = id;
    this.left = false;
    document.addEventListener('visibilitychange', this.onVisibilityChange);
    this.load();
  }

  get currentStep(): string | undefined { return this.steps[this.stepIndex]; }
  get isLastStep(): boolean { return this.stepIndex === this.steps.length - 1; }
  get progressValue(): number { return this.steps.length ? (this.stepIndex + 1) / this.steps.length : 0; }
  get progressLabel(): string { return this.steps.length ? `Step ${this.stepIndex + 1} of ${this.steps.length}` : 'No steps available'; }
  get totalTime(): number { return (this.preflight?.recipe.prep_time || 0) + (this.preflight?.recipe.cook_time || 0); }
  recipeImage(): string { return this.preflight?.recipe.image_url || 'assets/shapes.svg'; }
  useFallbackImage(event: Event): void { (event.target as HTMLImageElement).src = 'assets/shapes.svg'; }
  /** Timers written in the current step, e.g. [20] for "simmer 15-20 minutes". */
  get currentStepTimers(): number[] { return stepTimers(this.currentStep); }
  get allIngredientsChecked(): boolean { return this.ingredientChecks.length > 0 && this.ingredientChecks.every(Boolean); }
  get checkedIngredientCount(): number { return this.ingredientChecks.filter(Boolean).length; }
  get notReadyIngredients() { return this.preflight?.ingredients_by_status.low_stock.concat(this.preflight.ingredients_by_status.missing, this.preflight.ingredients_by_status.needs_review) || []; }
  get pantryReadinessMessage(): string {
    const items = this.notReadyIngredients;
    if (!items.length) return 'All required ingredients are ready in the pantry.';
    return `Pantry check: ${items.map(item => item.status === 'needs_review' ? `${item.name} needs review` : `${item.name} ${item.status === 'low_stock' ? `needs ${item.missing_quantity ?? 'more'}` : 'is missing'}`).join('; ')}.`;
  }

  ingredientLabel(ingredient: RecipeIngredient): string {
    return [ingredient.quantity, ingredient.unit, ingredient.name].filter(Boolean).join(' ');
  }

  previous(): void { if (this.showFinish) { this.showFinish = false; return; } this.setStep(this.stepIndex - 1); }
  /** On the last step, Next becomes Finish and reveals the finish options. */
  next(): void {
    if (this.showFinish) return;
    if (this.isLastStep) {
      this.showFinish = true;
      // Finish disables the button that had focus; move focus (and the view) to the finish panel.
      setTimeout(() => { document.getElementById('finish-cooking')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); document.getElementById('finish-heading')?.focus(); }, 50);
      return;
    }
    this.setStep(this.stepIndex + 1);
  }
  startCooking(): void { this.phase = 'cook'; }
  setPhase(phase: 'prep' | 'cook'): void { this.phase = phase; }

  // Swipe left/right on the step card (pointer events: touch, pen and mouse).
  onSwipeStart(event: PointerEvent): void {
    // Only one finger / the main mouse button; a pinch or right-drag is not a swipe.
    this.swipeStartX = event.isPrimary !== false && (event.pointerType !== 'mouse' || event.button === 0) ? event.clientX : undefined;
  }
  onSwipeCancel(): void { this.swipeStartX = undefined; }
  onSwipeEnd(event: PointerEvent): void {
    if (this.swipeStartX === undefined) return;
    const dx = event.clientX - this.swipeStartX;
    this.swipeStartX = undefined;
    // Dragging to select step text is not a swipe.
    if (Math.abs(dx) < 60 || (window.getSelection?.()?.toString() || '').trim()) return;
    if (dx < 0) this.next(); else this.previous();
  }
  toggleIngredient(index: number, checked: boolean): void { this.ingredientChecks[index] = checked; }
  /** Start a countdown: from a step's detected minutes, or from the custom minutes field. Resumes when paused. */
  startTimer(minutes?: number): void {
    if (this.timerRunning) this.stopInterval();
    if (minutes !== undefined || !this.timerTotalSeconds || this.timerDone) {
      this.timerMinutes = Math.max(1, Math.min(240, Number(minutes ?? this.timerMinutes) || 1));
      this.timerTotalSeconds = this.timerMinutes * 60;
      this.timerRemainingSeconds = this.timerTotalSeconds;
      this.timerDone = false;
    }
    this.timerEndsAt = Date.now() + this.timerRemainingSeconds * 1000;
    this.timerRunning = true;
    this.timerHandle = setInterval(() => this.tickTimer(), 1000);
  }
  pauseTimer(): void { this.tickTimer(); this.timerRunning = false; this.stopInterval(); }
  resetTimer(): void { this.timerRunning = false; this.stopInterval(); this.timerTotalSeconds = 0; this.timerRemainingSeconds = 0; this.timerDone = false; }
  /** Custom minutes can only be typed when no countdown is set (paused timers resume, they don't restart). */
  get timerLocked(): boolean { return this.timerRunning || (this.timerTotalSeconds > 0 && !this.timerDone); }
  get timerLabel(): string { return clockLabel(this.timerTotalSeconds ? this.timerRemainingSeconds : this.timerMinutes * 60); }
  get timerProgress(): number { return this.timerTotalSeconds ? 1 - this.timerRemainingSeconds / this.timerTotalSeconds : 0; }
  get timerStateLabel(): string { return this.timerRunning ? 'Running' : this.timerTotalSeconds && !this.timerDone ? 'Paused' : this.timerDone ? 'Finished' : 'Not started'; }
  /** Remaining time from the wall clock (setInterval is throttled while the phone sleeps). */
  private tickTimer(): void {
    if (!this.timerRunning) return;
    this.timerRemainingSeconds = Math.max(0, Math.ceil((this.timerEndsAt - Date.now()) / 1000));
    if (this.timerRemainingSeconds === 0) this.timerFinished();
  }
  private stopInterval(): void { if (this.timerHandle) clearInterval(this.timerHandle); this.timerHandle = undefined; }
  private timerFinished(): void {
    this.timerRunning = false;
    this.stopInterval();
    this.timerDone = true;
    try { navigator.vibrate?.([300, 150, 300]); } catch { /* not supported */ }
  }
  requestFinishWithPantryDeduction(): void {
    if (this.finishing) return;
    if (!this.preflight?.can_cook_from_pantry) {
      // With no item flagged, "all ingredients are ready … add the ingredients" contradicted itself.
      this.message = this.notReadyIngredients.length
        ? `${this.pantryReadinessMessage} Add or update the ingredients before deducting pantry stock.`
        : 'The pantry check could not confirm every ingredient. Reload this page to check again, or finish without updating the pantry.';
      return;
    }
    this.confirmingCook = true;
  }
  requestFinishWithoutPantryDeduction(): void { if (!this.finishing) this.confirmingWithoutDeduction = true; }

  finishWithPantryDeduction(): void {
    if (!this.mealPlanId || this.finishing) return;
    this.confirmingCook = false;
    this.finish(this.api.cookMealPlan(this.mealPlanId, this.completionNotes), 'Meal cooked and pantry stock updated.');
  }

  finishWithoutPantryDeduction(): void {
    if (!this.mealPlanId || this.finishing) return;
    this.confirmingWithoutDeduction = false;
    this.finish(this.api.completeMealPlanWithoutDeduction(this.mealPlanId, this.completionNotes), 'Meal marked as cooked; pantry stock was not changed.');
  }

  private load(): void {
    if (!this.mealPlanId) return;
    // Returning to the same meal refreshes quietly: no skeleton over a running timer.
    const returning = this.preflight?.meal_plan.id === this.mealPlanId;
    this.loading = !returning;
    this.message = '';
    this.loadSubscription?.unsubscribe();
    this.loadSubscription = this.api.mealPlanPreflight(this.mealPlanId).subscribe({
      next: preflight => {
        // Preflight's slim meal_plan carries status/completion_method (not completed_at).
        if (preflight.meal_plan.status === 'completed' || preflight.meal_plan.completion_method) {
          this.router.navigate(['/meal-details', this.mealPlanId], { replaceUrl: true });
          return;
        }
        this.preflight = preflight;
        this.steps = this.parseSteps(preflight.recipe.instructions);
        this.ingredientChecks = preflight.recipe.ingredients.map(() => false);
        this.stepIndex = this.progress.load(this.auth.user!.id, this.mealPlanId!, this.steps.length).stepIndex;
        // A fresh session starts with "Get ready"; a resumed one goes straight back to its step.
        // Coming back to the same meal keeps the phase the cook was in.
        if (!returning) { this.phase = this.stepIndex > 0 ? 'cook' : 'prep'; this.showFinish = false; }
        this.loading = false;
        this.requestWakeLock();
      },
      error: error => { this.loading = false; this.message = apiErrorMessage(error, 'Could not load this cooking session.'); },
    });
  }

  private setStep(index: number): void {
    if (index < 0 || index >= this.steps.length || !this.mealPlanId || !this.auth.user) return;
    this.stepIndex = index;
    this.progress.save(this.auth.user.id, this.mealPlanId, index);
  }

  private finish(request: ReturnType<ApiService['cookMealPlan']>, fallback: string): void {
    if (!this.mealPlanId || !this.auth.user) return;
    this.finishing = true;
    this.message = '';
    request.subscribe({
      next: result => {
        this.progress.clear(this.auth.user!.id, this.mealPlanId!);
        setFlashMessage(result.message || fallback); // read once by Home (router state arrives too late there)
        this.router.navigate(['/tabs/dashboard'], { state: { message: result.message || fallback }, replaceUrl: true });
      },
      error: error => { this.finishing = false; this.message = apiErrorMessage(error, 'Could not finish this meal. Please try again.'); },
    });
  }

  private parseSteps(instructions?: string): string[] { return parseSteps(instructions); }

  /** Keep the screen on while cooking (Screen Wake Lock API; silently skipped where unsupported).
   *  One lock at a time, never acquired after leaving, released on leave. */
  private async requestWakeLock(): Promise<void> {
    const api = (navigator as Navigator & { wakeLock?: { request: (type: 'screen') => Promise<NonNullable<CookingPage['wakeLock']>> } }).wakeLock;
    if (!api || this.left || this.wakeLock || this.wakeLockPending) return;
    this.wakeLockPending = true;
    try {
      const lock = await api.request('screen');
      if (this.left) { lock.release().catch(() => undefined); return; }
      this.wakeLock = lock;
      lock.addEventListener?.('release', () => { if (this.wakeLock === lock) this.wakeLock = undefined; });
    } catch {
      /* e.g. battery saver: cooking still works */
    } finally {
      this.wakeLockPending = false;
    }
  }

  private releaseWakeLock(): void {
    this.wakeLock?.release().catch(() => undefined);
    this.wakeLock = undefined;
  }

  /** The countdown keeps running if you step back to check the meal; it's cleared when the page is destroyed. */
  ionViewWillLeave(): void {
    this.left = true;
    this.loadSubscription?.unsubscribe();
    document.removeEventListener('visibilitychange', this.onVisibilityChange);
    this.releaseWakeLock();
  }

  ngOnDestroy(): void { this.ionViewWillLeave(); this.stopInterval(); }
}
