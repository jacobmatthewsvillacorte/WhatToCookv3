import { Component, OnDestroy } from '@angular/core';
import { Subscription } from 'rxjs';
import { ActivatedRoute, Router } from '@angular/router';
import { ApiService, MealPlanIngredientCheck, MealPlanPreflight, RecipeIngredient } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { CookingProgressService } from '../services/cooking-progress.service';
import { apiErrorMessage } from '../shared/errors';
import { setFlashMessage } from '../shared/flash-message';
import { PantryChip, pantryChip } from '../shared/pantry-chip';
import { clockLabel, parseSteps, stepTimers } from './cooking-steps';

/** One line of the "Get ready" list: the recipe ingredient plus what the pantry says about it. */
export interface PrepRow { index: number; ingredient: RecipeIngredient; check?: MealPlanIngredientCheck; chip: PantryChip | null; notReady: boolean; alternative: boolean; }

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
  /** Ticked = gathered. Ingredients the pantry says are ready start ticked; the cook can untick any of them. */
  ingredientChecks: boolean[] = [];
  /** The "Get ready" rows, problem ingredients first. Built once per load. */
  prepRows: PrepRow[] = [];
  shoppingBusy = false;
  shoppingAdded = false;
  shoppingMessage = '';
  shoppingError = '';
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
  /** Alternatives ("or use tofu") are optional extras: they never count toward "everything gathered". */
  private get mainRows(): PrepRow[] { return this.prepRows.filter(row => !row.alternative); }
  get allIngredientsChecked(): boolean { return this.mainRows.length > 0 && this.mainRows.every(row => this.ingredientChecks[row.index]); }
  get checkedIngredientCount(): number { return this.mainRows.filter(row => this.ingredientChecks[row.index]).length; }
  get mainIngredientCount(): number { return this.mainRows.length; }
  /** Ingredients the pantry cannot cover yet: not enough, missing, or an amount that needs checking. */
  get problemCount(): number { return this.prepRows.filter(row => row.notReady).length; }
  /** Only shortages can be put on a shopping list ("check the amount" cannot). */
  get hasShortages(): boolean { return this.mainRows.some(row => row.check?.status === 'low_stock' || row.check?.status === 'missing'); }
  /** Rows the shopping list cannot take: the amount must be checked by hand. */
  get needsReviewCount(): number { return this.mainRows.filter(row => row.check?.status === 'needs_review').length; }
  get prepHint(): string {
    if (!this.preflight?.ingredients.length) return 'Gather and tick off each ingredient before you start.';
    return this.problemCount
      ? 'Ticked items are in your pantry. Check the rest, and untick anything you cannot find.'
      : 'Everything is in your pantry and ticked. Untick anything you cannot find.';
  }

  /** The pantry's answer for one recipe ingredient. The server builds both lists from the same recipe, so the
   *  positions normally match; the name check makes sure we never show another ingredient's status. */
  ingredientCheck(index: number): MealPlanIngredientCheck | undefined {
    const preflight = this.preflight;
    const name = preflight?.recipe.ingredients[index]?.name;
    if (!preflight || name === undefined) return undefined;
    const byPosition = preflight.ingredients[index];
    return byPosition && byPosition.name === name ? byPosition : preflight.ingredients.find(check => check.name === name);
  }

  pantryChip(check?: MealPlanIngredientCheck): PantryChip | null { return pantryChip(check); }

  private buildPrepRows(preflight: MealPlanPreflight): PrepRow[] {
    const rows: PrepRow[] = preflight.recipe.ingredients.map((ingredient, index) => {
      const alternative = !!ingredient.is_substitute;
      const check = this.ingredientCheck(index);
      return {
        index, ingredient, check, alternative,
        // An alternative is optional: it gets a plain tag, never a "missing" status.
        chip: alternative ? { label: 'Alternative', tone: 'neutral', icon: 'swap-horizontal-outline' } : this.pantryChip(check),
        notReady: !alternative && !!check && check.status !== 'ready',
      };
    });
    // Problems first, then the rest in recipe order, alternatives last.
    const rank = (row: PrepRow) => (row.alternative ? 2 : row.notReady ? 0 : 1);
    return rows.sort((a, b) => rank(a) - rank(b) || a.index - b.index);
  }

  /** Puts this meal's shortages (missing and low-stock items) on the right shopping list. */
  addShortagesToShoppingList(): void {
    if (!this.mealPlanId || this.shoppingBusy || this.shoppingAdded) return;
    this.shoppingBusy = true;
    this.shoppingError = '';
    this.api.addMealPlanShortagesToShoppingList(this.mealPlanId).subscribe({
      next: result => {
        this.shoppingBusy = false;
        this.shoppingAdded = true;
        const base = result.message || 'Added to your shopping list.';
        const review = this.needsReviewCount;
        this.shoppingMessage = review ? `${base} ${review} ${review === 1 ? 'item needs' : 'items need'} checking by hand.` : base;
      },
      error: error => { this.shoppingBusy = false; this.shoppingError = apiErrorMessage(error, 'Could not add to the shopping list. Please try again.'); },
    });
  }

  get notReadyIngredients() { return this.preflight?.ingredients_by_status.low_stock.concat(this.preflight.ingredients_by_status.missing, this.preflight.ingredients_by_status.needs_review) || []; }
  get pantryReadinessMessage(): string {
    const items = this.notReadyIngredients;
    if (!items.length) return 'All required ingredients are ready in the pantry.';
    return `Pantry check: ${items.map(item => item.status === 'needs_review' ? `${item.name} needs review` : `${item.name} ${item.status === 'low_stock' ? `needs ${item.missing_quantity ?? 'more'}` : 'is missing'}`).join('; ')}.`;
  }

  /** "200 g pork" using the amount scaled to this meal's servings, the same number the pantry check uses. */
  rowLabel(row: PrepRow): string {
    const scaled = row.check?.required_quantity;
    const quantity = scaled != null ? String(Math.round(scaled * 100) / 100) : row.ingredient.quantity;
    return [quantity, row.ingredient.unit, row.ingredient.name].filter(Boolean).join(' ');
  }

  openPantry(): void { this.router.navigateByUrl('/tabs/pantry'); }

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
  /** Ticks the cook set by hand (by ingredient id, or name). Ticks the app made from the pantry are not kept: they follow the pantry. */
  private manualTicks = new Map<number | string, boolean>();
  private tickKey(index: number): number | string { const item = this.preflight?.recipe.ingredients[index]; return item?.id ?? item?.name ?? index; }
  toggleIngredient(index: number, checked: boolean): void { this.ingredientChecks[index] = checked; this.manualTicks.set(this.tickKey(index), checked); }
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
        this.steps = this.parseSteps(preflight.recipe.instructions);
        if (!returning) this.manualTicks.clear();
        this.preflight = preflight;
        this.prepRows = this.buildPrepRows(preflight);
        // Ingredients the pantry says are ready start ticked. A refresh keeps only what the cook ticked or unticked by hand,
        // so an item they just added to the pantry becomes ticked, and one they removed becomes unticked.
        this.ingredientChecks = preflight.recipe.ingredients.map((item, index) => {
          const key = item.id ?? item.name;
          return this.manualTicks.has(key) ? !!this.manualTicks.get(key) : !item.is_substitute && this.ingredientCheck(index)?.status === 'ready';
        });
        if (!returning) { this.shoppingAdded = false; this.shoppingMessage = ''; this.shoppingError = ''; }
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
