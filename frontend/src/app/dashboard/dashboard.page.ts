import { Component } from '@angular/core';
import { AlertController } from '@ionic/angular';
import { ApiService, ExpiringItem, Family, PantryItem, Recommendation } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { Router } from '@angular/router';
import { forkJoin, of, Subscription } from 'rxjs';
import { catchError, map, switchMap } from 'rxjs/operators';
import { localDateString, parseLocalDate } from '../shared/dates';
import { apiErrorMessage } from '../shared/errors';
import { applyCraving, Craving, CRAVING_EMPTY, CRAVINGS, pantryLine } from '../shared/meal-insights';

/**
 * Home: "What are you craving?" → a top pick with its health grade → more ideas →
 * items to use soon → pantry overview. Ranking rules live in shared/meal-insights.ts
 * and the backend (app/Services/MealInsights.php).
 */
@Component({ selector: 'app-dashboard', templateUrl: 'dashboard.page.html', styleUrls: ['dashboard.page.scss'], standalone: false })
export class DashboardPage {
  personalItems: PantryItem[] = [];
  householdItems: PantryItem[] = [];
  families: Family[] = [];
  activeFamily?: Family;
  /** Every safe recommendation for the selected pantry, as returned by the API. */
  allRecommendations: Recommendation[] = [];
  expiringItems: ExpiringItem[] = [];
  craving: Craving = 'for_you';
  /** allRecommendations filtered and ordered for the chosen craving. */
  ideas: Recommendation[] = [];
  cravingCounts: Partial<Record<Craving, number>> = {};
  householdScope: 'personal' | number = 'personal';
  loading = false;
  error = '';
  notice = '';
  /** Recipe being started, so a double tap cannot create two meals. */
  startingRecipeId?: number;
  /** A Cook now failure, shown inside the card that was tapped. */
  cookError?: { recipeId: number; message: string };
  /** True from the first Cook now tap until the meal is created or the prompt is cancelled. */
  private cookBusy = false;
  private loadSubscription?: Subscription;

  constructor(private api: ApiService, private householdContext: HouseholdContextService, private router: Router, private alerts: AlertController, public auth: AuthService) {}

  ionViewWillEnter(): void { this.loadDashboardData(); }

  get greeting(): string {
    const hour = new Date().getHours();
    if (hour < 12) return 'Good morning';
    if (hour < 18) return 'Good afternoon';
    return 'Good evening';
  }

  get selectedPantryLabel(): string {
    return this.activeFamily ? `${this.activeFamily.name} shared pantry` : 'your personal pantry';
  }

  get topPick(): Recommendation | undefined { return this.ideas[0]; }
  get moreIdeas(): Recommendation[] { return this.ideas.slice(1, 5); }
  get emptyIdeasMessage(): string { return CRAVING_EMPTY[this.craving]; }
  get cravingLabel(): string { return CRAVINGS.find(option => option.key === this.craving)?.label || ''; }

  sharedItems(familyId: number): PantryItem[] { return this.householdItems.filter(item => item.family_id === familyId); }
  overviewItems(): PantryItem[] { return [...this.personalItems, ...this.householdItems]; }
  pantryOwner(item: PantryItem): string { return item.family_id ? this.families.find(family => family.id === item.family_id)?.name || 'Shared pantry' : 'Personal'; }
  pantryLine(item: Recommendation): string { return pantryLine(item); }
  totalTime(item: Recommendation): number { return (item.recipe.prep_time || 0) + (item.recipe.cook_time || 0); }
  /** The good things about a dish, e.g. "4 vegetables · High protein". */
  highlights(item: Recommendation): string { return (item.health?.reasons || []).filter(reason => reason.positive).slice(0, 3).map(reason => reason.text).join(' · '); }

  setCraving(craving: Craving): void {
    this.craving = craving;
    this.ideas = applyCraving(this.allRecommendations, craving);
  }

  loadDashboardData(): void {
    const userId = this.auth.user?.id;
    if (!this.api.hasToken || !userId) return;
    this.loading = true;
    this.error = '';
    this.notice = history.state?.message || '';
    // A newer load (e.g. a quick household switch) cancels the older one, so stale ideas can't overwrite fresh ones.
    this.loadSubscription?.unsubscribe();
    this.loadSubscription = this.householdContext.refresh(userId).pipe(
      switchMap(context => {
        this.families = context.families;
        this.activeFamily = context.activeFamily || undefined;
        this.householdScope = this.activeFamily?.id || 'personal';
        return forkJoin({
          // The dashboard deliberately receives all pantries the user can see.
          // A selected household changes recipe matching only, never visibility.
          inventory: this.api.pantry().pipe(
            map(items => ({ items, failed: false })),
            catchError(() => of({ items: [] as PantryItem[], failed: true })),
          ),
          recommendations: this.api.recommendations(this.activeFamily?.id).pipe(
            map(response => ({ response, failed: false })),
            catchError(() => of({ response: { recommendations: [] as Recommendation[], expiring_items: [] as ExpiringItem[] }, failed: true })),
          ),
        });
      }),
    ).subscribe({
      next: ({ inventory, recommendations }) => {
        this.personalItems = inventory.items.filter(item => !item.family_id);
        this.householdItems = inventory.items.filter(item => !!item.family_id);
        this.allRecommendations = recommendations.response.recommendations;
        this.expiringItems = recommendations.response.expiring_items || [];
        this.cravingCounts = this.countCravings(this.allRecommendations);
        this.setCraving(this.craving);
        if (inventory.failed || recommendations.failed) this.notice = 'Some kitchen details could not be refreshed. Tap refresh to try again.';
        this.loading = false;
      },
      error: () => {
        this.personalItems = [];
        this.householdItems = [];
        this.allRecommendations = [];
        this.ideas = [];
        this.error = 'Unable to load your household. Please refresh and try again.';
        this.loading = false;
      },
    });
  }

  changeHousehold(): void {
    const family = this.householdScope === 'personal'
      ? null
      : this.families.find(item => item.id === Number(this.householdScope)) || null;
    this.householdContext.select(this.auth.user?.id, family);
    this.activeFamily = family || undefined;
    this.allRecommendations = [];
    this.ideas = [];
    this.loadDashboardData();
  }

  /** Whole calendar days from local today to a YYYY-MM-DD date (0 = today, 1 = tomorrow). */
  daysUntil(date: string): number {
    const today = parseLocalDate(localDateString());
    return Math.round((parseLocalDate(date).getTime() - today.getTime()) / (24 * 60 * 60 * 1000));
  }

  attention(items: PantryItem[]): PantryItem[] {
    return items.filter(item => item.freshness_status === 'review' || (item.expiry_date && this.daysUntil(item.expiry_date) <= 3)).slice(0, 4);
  }

  attentionLabel(item: PantryItem): string {
    if (!item.expiry_date) return 'Check freshness';
    const days = this.daysUntil(item.expiry_date);
    if (days < 0) return 'Past due';
    if (days === 0) return 'Use today';
    if (days === 1) return 'Use tomorrow';
    return `Use in ${days} days`;
  }

  /** From "Use soon": show the recipes that use those items and bring them into view. */
  showUseItUp(): void {
    this.setCraving('use_it_up');
    document.getElementById('meal-ideas')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  recipeImage(item: Recommendation): string { return item.recipe.image_url || 'assets/shapes.svg'; }
  useFallbackImage(event: Event): void { (event.target as HTMLImageElement).src = 'assets/shapes.svg'; }

  async cookRecommendation(event: Event, item: Recommendation): Promise<void> {
    event.preventDefault();
    event.stopPropagation();
    // Claimed before the servings prompt opens: two quick taps used to open two prompts and create two meals.
    if (!item.recipe.id || this.cookBusy) return;
    this.cookBusy = true;
    const servings = await this.chooseServings(item);
    if (!servings) { this.cookBusy = false; return; }
    this.cookError = undefined;
    this.startingRecipeId = item.recipe.id;
    this.api.createMealPlan({
      recipe_id: item.recipe.id,
      family_id: this.activeFamily?.id,
      planned_date: localDateString(),
      meal_type: item.recipe.meal_type || 'dinner',
      servings,
    }).subscribe({
      next: plan => { this.startingRecipeId = undefined; this.cookBusy = false; this.router.navigate(['/cooking', plan.id]); },
      error: error => {
        this.startingRecipeId = undefined;
        this.cookBusy = false;
        this.cookError = { recipeId: item.recipe.id, message: apiErrorMessage(error, 'Could not start cooking. Please try again.') };
      },
    });
  }

  private countCravings(items: Recommendation[]): Partial<Record<Craving, number>> {
    const counts: Partial<Record<Craving, number>> = {};
    for (const option of CRAVINGS) {
      if (option.key !== 'for_you' && option.key !== 'healthiest') counts[option.key] = items.filter(item => item.tags?.includes(option.key as never)).length;
    }
    return counts;
  }

  private async chooseServings(item: Recommendation): Promise<number | undefined> {
    let servings: number | undefined;
    const alert = await this.alerts.create({
      header: `Cook ${item.recipe.name}?`, message: 'One serving is roughly one person.',
      inputs: [{ name: 'servings', type: 'number', value: String(item.recipe.servings || 1), min: 1, max: 100, label: 'People to cook for' }],
      buttons: [{ text: 'Cancel', role: 'cancel' }, { text: 'Start cooking', role: 'confirm', handler: values => { servings = Math.max(1, Math.min(100, Number(values.servings) || 1)); } }],
    });
    await alert.present(); await alert.onDidDismiss(); return servings;
  }
}
