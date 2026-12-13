import { Component } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { AlertController } from '@ionic/angular';
import { SubstituteOption } from '../services/api.models';
import { formatQuantity } from '../shared/quantity';
import { ApiService, RecipeDetail, RecipeNutrition, RecipePantryCheck, RecipePantryRow, RecipeReview } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { ExportService } from '../services/export.service';
import { HouseholdContextService } from '../services/household-context.service';
import { localDateString } from '../shared/dates';
import { apiErrorMessage } from '../shared/errors';
import { confirmHealthWarning, healthWarning } from '../shared/health-warning';
import { PantryChip, pantryChip } from '../shared/pantry-chip';
import { PdfDocument } from '../shared/pdf/simple-pdf';
import { scaleQuantity } from '../shared/quantity';

@Component({ selector: 'app-recipe-detail', templateUrl: './recipe-detail.page.html', styleUrls: ['./recipe-detail.page.scss'], standalone: false })
export class RecipeDetailPage {
  recipe?: RecipeDetail; nutrition?: RecipeNutrition; reviews: RecipeReview[] = []; servings = 2; rating = 0; reviewText = ''; favorite = false; loading = false; startingCooking = false; message = '';
  favoriteLoading = false; favoriteLoadError = ''; reviewsLoading = false; reviewsLoadError = '';
  /** Shown right under Cook now, so a failure is visible where the user tapped. */
  cookMessage = '';
  private requestedFamilyId?: number;
  /** The list this recipe was opened from asked for the personal pantry explicitly. */
  private requestedPersonal = false;
  constructor(private api: ApiService, private route: ActivatedRoute, private router: Router, private householdContext: HouseholdContextService, private auth: AuthService, private exports: ExportService, private alerts: AlertController) {}
  ionViewWillEnter(): void { const id = Number(this.route.snapshot.paramMap.get('id')); const familyId = Number(this.route.snapshot.queryParamMap.get('family_id')); this.requestedFamilyId = Number.isInteger(familyId) && familyId > 0 ? familyId : undefined; this.requestedPersonal = this.route.snapshot.queryParamMap.get('personal') === '1'; this.startingCooking = false; this.cookMessage = ''; this.resetShopping(); if (!Number.isInteger(id) || id < 1) { this.router.navigateByUrl('/tabs/recipes', { replaceUrl: true }); return; } this.load(id); }
  load(id: number): void { this.loading = true; this.message = ''; this.api.recipe(id).subscribe({ next: recipe => { this.recipe = recipe; this.servings = recipe.servings || 1; this.loading = false; this.loadReviews(id); this.loadFavorite(id); this.api.recipeNutrition(id).subscribe({ next: nutrition => this.nutrition = nutrition, error: () => this.nutrition = undefined }); this.loadPantryCheck(); }, error: () => { this.loading = false; this.message = 'Could not load this recipe.'; } }); }
  /** Scaled to the chosen servings; handles "1/2" and "1 1/2" (Number() made those NaN, so they never scaled). */
  ingredientQuantity(quantity?: string): string { return scaleQuantity(quantity, this.effectiveServings / Math.max(1, this.recipe?.servings || 1)); }
  /** The servings used for amounts, the pantry check and the shopping list: a whole number of at least 1 (the server's rule too). */
  get effectiveServings(): number { return Math.min(100, Math.max(1, Math.round(Number(this.servings) || this.recipe?.servings || 1))); }
  nutritionForSelectedServings(nutrient: string): number {
    if (!this.nutrition) return 0;
    return Math.round((this.nutrition.per_serving[nutrient] || 0) * this.effectiveServings * 100) / 100;
  }
  get cookingSteps(): string[] { return (this.recipe?.instructions || '').split(/\r?\n/).map(step => step.trim()).filter(Boolean); }
  get totalTime(): number { return (this.recipe?.prep_time || 0) + (this.recipe?.cook_time || 0); }
  unknownNutrientNames(): string[] { return Object.keys(this.nutrition?.unknown_nutrients || {}); }
  unavailableReason(reason: string): string { return reason === 'nutrition_food_not_linked' ? 'No food record linked' : 'Quantity cannot be converted to grams'; }
  recipeImage(): string { return this.recipe?.image_url || 'assets/shapes.svg'; }
  useFallbackImage(event: Event): void { (event.target as HTMLImageElement).src = 'assets/shapes.svg'; }
  /** In-flight guard: a double tap used to send both "favourite" and "unfavourite". */
  savingFavorite = false;
  toggleFavorite(): void {
    if (!this.recipe || this.savingFavorite || this.favoriteLoading || this.favoriteLoadError) return;
    this.savingFavorite = true;
    (this.favorite ? this.api.unfavoriteRecipe(this.recipe.id) : this.api.favoriteRecipe(this.recipe.id)).subscribe({
      next: () => { this.favorite = !this.favorite; this.savingFavorite = false; },
      error: () => { this.message = 'Could not update favorites.'; this.savingFavorite = false; },
    });
  }
  /** Nothing from a previous visit (messages, ticks, a half-finished check) may show on this one. */
  private resetShopping(): void {
    clearTimeout(this.servingsTimer);
    this.pantryRequest++;
    this.pantry = undefined; this.selected = {}; this.touched.clear(); this.swaps = {}; this.pdfMessage = '';
    this.listMessage = ''; this.listError = ''; this.addingToList = false;
  }
  /** Leaving cancels a pending servings re-check and ignores any answer still on its way. */
  ionViewWillLeave(): void { clearTimeout(this.servingsTimer); this.pantryRequest++; }

  // ---- Shopping list: choose ingredients, scaled to the servings, and add them to the personal or household list ----
  pantry?: RecipePantryCheck;
  /** Which ingredients are ticked (by name). Starts with whatever still needs buying. */
  selected: Record<string, boolean> = {};
  addingToList = false;
  listMessage = '';
  listError = '';
  /** Which list the items go to; known once the household has been looked up. */
  shoppingFamilyId?: number;
  private touched = new Set<string>();
  /** Ingredient name -> the swap the cook chose for it ("Soy sauce" -> "tamari"). */
  swaps: Record<string, string> = {};
  private servingsTimer?: ReturnType<typeof setTimeout>;
  private pantryRequest = 0;

  /** The pantry's view of the recipe at the chosen servings and in the right pantry (personal or household). */
  loadPantryCheck(): void {
    const recipe = this.recipe, userId = this.auth.user?.id;
    if (!recipe || !userId) return;
    const request = ++this.pantryRequest;
    this.householdContext.refresh(userId).subscribe({
      next: context => {
        this.shoppingFamilyId = this.requestedFamilyId ?? (this.requestedPersonal ? undefined : context.activeFamily?.id);
        this.api.recipePantryCheck(recipe.id, this.effectiveServings, this.shoppingFamilyId).subscribe({
          next: check => { if (request === this.pantryRequest) this.applyPantryCheck(check); },
          error: () => { if (request === this.pantryRequest && !this.pantry) this.pantry = undefined; }, // keep the last good check; the plain list still works
        });
      },
      error: () => { if (request === this.pantryRequest) this.pantry = undefined; },
    });
  }

  private applyPantryCheck(check: RecipePantryCheck): void {
    this.pantry = check;
    const next: Record<string, boolean> = {};
    for (const row of check.ingredients) {
      // Keep what the cook ticked or unticked by hand; otherwise tick what still needs buying and is not already on the list.
      next[row.name] = this.touched.has(row.name) ? !!this.selected[row.name] : this.needsBuying(row) && !row.on_list;
    }
    this.selected = next;
  }

  /**
   * The cook picked a swap for an ingredient (or went back to the original). A swap that is already in the pantry
   * needs no shopping, so its row is unticked; any other swap is ticked so it goes on the list in place of the original.
   */
  chooseSwap(row: RecipePantryRow, option: SubstituteOption | null): void {
    this.touched.add(row.name);
    this.listMessage = ''; this.listError = ''; this.pdfMessage = '';
    if (option) {
      this.swaps = { ...this.swaps, [row.name]: option.name };
      this.selected[row.name] = !option.in_pantry;
    } else {
      const { [row.name]: _removed, ...rest } = this.swaps;
      this.swaps = rest;
      this.selected[row.name] = this.needsBuying(row) && !row.on_list;
    }
  }
  /** The chosen swap for a row, as the option the server offered (null when none, or it is no longer offered). */
  swapFor(row: RecipePantryRow): SubstituteOption | null {
    const name = this.swaps[row.name];
    return name ? (row.substitute_options || []).find(option => option.name === name) ?? null : null;
  }
  /** "tamari, about 1/2 cup" for the swapped row. */
  swapLabel(option: SubstituteOption): string {
    const amount = option.amount ? ` (about ${[formatQuantity(option.amount), option.unit].filter(Boolean).join(' ')})` : '';
    return `${option.name}${amount}`;
  }
  private needsBuying(row: RecipePantryRow): boolean { return row.status === 'low_stock' || row.status === 'missing'; }

  /** The servings box changed: look again after the typing settles (the amounts and the pantry check depend on it). */
  onServingsChange(): void {
    clearTimeout(this.servingsTimer);
    this.pdfMessage = '';
    this.servingsTimer = setTimeout(() => this.loadPantryCheck(), 500);
  }

  toggleIngredient(name: string, checked: boolean): void { this.touched.add(name); this.selected[name] = checked; this.pdfMessage = ''; this.listMessage = ''; this.listError = ''; }
  selectAllIngredients(checked: boolean): void { (this.pantry?.ingredients || []).forEach(row => { this.touched.add(row.name); this.selected[row.name] = checked; }); }
  get selectedNames(): string[] { return (this.pantry?.ingredients || []).filter(row => this.selected[row.name]).map(row => row.name); }
  get shoppingTarget(): string { return this.shoppingFamilyId ? 'your household list' : 'your personal list'; }
  chipFor(row: RecipePantryRow): PantryChip | null { return pantryChip(row); }
  /** "Already on your list: 3 kg" (the amount already there is added to, never replaced). */
  onListLabel(row: RecipePantryRow): string { return row.list_quantity ? `Already on your list: ${[row.list_quantity, row.unit].filter(Boolean).join(' ')}` : 'Already on your list'; }
  /** "1 1/2 cup rice" at the chosen servings (same scaling as the plain list). */
  rowLabel(row: RecipePantryRow): string {
    return [this.ingredientQuantity(row.quantity ?? undefined), row.unit ?? '', row.name].filter(Boolean).join(' ').replace(/\s+/g, ' ');
  }

  pdfMessage = '';
  /** The ticked items as a printable checklist (a real PDF file), for taking to the market. */
  pdfDocument(): PdfDocument {
    const rows = (this.pantry?.ingredients || []).filter(row => this.selected[row.name]);
    const servings = this.effectiveServings;
    const made = new Date().toLocaleDateString('en-PH', { day: 'numeric', month: 'long', year: 'numeric' });
    return {
      title: `Shopping list: ${this.recipe?.name ?? 'Recipe'}`,
      subtitle: `For ${servings} serving${servings === 1 ? '' : 's'}  |  checked against ${this.shoppingFamilyId ? 'your household pantry' : 'your personal pantry'} on ${made}`,
      sections: [{ heading: 'To buy', lines: rows.map(row => {
        const swap = this.swapFor(row);
        // A swapped row prints what to buy now, and says what it replaces.
        return swap ? { text: this.swapLabel(swap), note: `instead of ${row.name}` } : { text: this.rowLabel(row), note: this.chipFor(row)?.label };
      }) }],
      footer: 'WhatToCook',
    };
  }
  downloadPdf(): void {
    if (!this.recipe || !this.selectedNames.length) return;
    const slug = this.recipe.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'recipe';
    const filename = `whattocook-shopping-${slug}.pdf`;
    this.pdfMessage = '';
    Promise.resolve(this.exports.downloadPdf(filename, this.pdfDocument()))
      .then(() => { this.pdfMessage = `Saved ${filename}.`; })
      .catch(() => { this.pdfMessage = 'Could not save the file on this device.'; });
  }

  addSelectedToList(): void {
    const recipe = this.recipe, names = this.selectedNames;
    if (!recipe || !names.length || this.addingToList) return;
    this.addingToList = true; this.listMessage = ''; this.listError = '';
    // Only swaps for ticked rows count, and only ones the server still offers (the check may have refreshed since).
    const swaps: Record<string, string> = {};
    for (const row of this.pantry?.ingredients || []) {
      if (names.includes(row.name) && this.swapFor(row)) swaps[row.name] = this.swaps[row.name];
    }
    this.api.addRecipeIngredientsToList(recipe.id, { names, servings: this.effectiveServings, familyId: this.shoppingFamilyId, ...(Object.keys(swaps).length ? { swaps } : {}) }).subscribe({
      next: result => {
        this.addingToList = false;
        this.listMessage = result.message || 'Added to your shopping list.';
        names.forEach(name => { this.touched.delete(name); delete this.swaps[name]; }); // they are on the list now: the next check marks them "Already on your list"
        this.loadPantryCheck();
      },
      error: error => { this.addingToList = false; this.listError = apiErrorMessage(error, 'Could not add to the shopping list. Please try again.'); },
    });
  }

  cookNow(): void {
    if (!this.recipe || this.startingCooking) return;
    const userId = this.auth.user?.id;
    if (!userId) { this.cookMessage = 'Sign in before starting a cooking session.'; return; }
    this.cookMessage = '';
    this.startingCooking = true;
    this.householdContext.refresh(userId).subscribe({
      next: context => this.startMeal(this.requestedFamilyId ?? (this.requestedPersonal ? undefined : context.activeFamily?.id), false),
      error: () => { this.startingCooking = false; this.cookMessage = 'Could not determine which pantry to cook from.'; },
    });
  }

  /** Creates the meal; a diabetic / low-sugar warning asks the cook first, anything else (allergy...) is an error. */
  private startMeal(familyId: number | undefined, acknowledged: boolean): void {
    this.api.createMealPlan({
      recipe_id: this.recipe!.id,
      // Cook in the scope the recipe was opened in; fall back to the selected household only when none was given.
      family_id: familyId,
      planned_date: localDateString(),
      meal_type: this.recipe!.meal_type || 'dinner',
      servings: this.effectiveServings,
      ...(acknowledged ? { acknowledge_health_warning: true } : {}),
    }).subscribe({
      next: plan => { this.startingCooking = false; this.router.navigate(['/cooking', plan.id]); },
      error: async error => {
        const warning = acknowledged ? null : healthWarning(error);
        if (warning && await confirmHealthWarning(this.alerts, warning)) { this.startMeal(familyId, true); return; }
        this.startingCooking = false;
        this.cookMessage = warning ? '' : apiErrorMessage(error, 'Could not start cooking. Please try again.');
      },
    });
  }
  // ---- Star rating ----
  savingRating = false;
  ratingMessage = '';
  ratingError = '';
  readonly stars = [1, 2, 3, 4, 5];
  get ratingCount(): number { return this.reviews.length; }
  /** The average of everyone's ratings, to one decimal; null when nobody has rated yet. */
  get averageRating(): number | null {
    return this.reviews.length ? Math.round(this.reviews.reduce((sum, review) => sum + review.rating, 0) / this.reviews.length * 10) / 10 : null;
  }
  get myReview(): RecipeReview | undefined { const id = this.auth.user?.id; return id ? this.reviews.find(review => review.user?.id === id) : undefined; }
  /** Shape of star number n in the average display: full, half or empty. */
  averageStarIcon(n: number): string {
    const average = this.averageRating ?? 0;
    return average >= n ? 'star' : average >= n - 0.5 ? 'star-half' : 'star-outline';
  }
  setRating(value: number): void { this.rating = Math.min(5, Math.max(1, Math.round(value))); this.ratingMessage = ''; this.ratingError = ''; }
  /** Arrow keys move the rating (radio-group behaviour); Home and End jump to 1 and 5. */
  onStarKey(event: KeyboardEvent, value: number): void {
    const next = ({ ArrowRight: value + 1, ArrowUp: value + 1, ArrowLeft: value - 1, ArrowDown: value - 1, Home: 1, End: 5 } as Record<string, number | undefined>)[event.key];
    if (next === undefined) return;
    event.preventDefault();
    this.setRating(next);
    const buttons = (event.currentTarget as HTMLElement | null)?.parentElement?.querySelectorAll('button');
    buttons?.[this.rating - 1]?.focus();
  }
  submitReview(): void { if (!this.recipe || !this.rating || this.savingRating) return; this.saveRating(); }
  private saveRating(): void {
    const recipe = this.recipe!;
    this.savingRating = true; this.ratingMessage = ''; this.ratingError = '';
    this.api.reviewRecipe(recipe.id, this.rating, this.reviewText).subscribe({
      next: () => { this.savingRating = false; this.ratingMessage = 'Your rating was saved.'; this.loadReviews(recipe.id); },
      error: error => { this.savingRating = false; this.ratingError = apiErrorMessage(error, 'Could not save your rating. Please try again.'); },
    });
  }
  private loadReviews(id: number): void {
    this.reviewsLoading = true;
    this.reviewsLoadError = '';
    this.api.recipeReviews(id).subscribe({
      next: response => {
        this.reviews = Array.isArray(response) ? response : response.reviews;
        this.reviewsLoading = false;
        const mine = this.myReview;
        if (mine && !this.rating) { this.rating = mine.rating; this.reviewText = mine.review ?? ''; } // show what I rated before
      },
      error: error => {
        this.reviewsLoading = false;
        this.reviewsLoadError = apiErrorMessage(error, 'Could not load ratings. Try again.');
      },
    });
  }
  retryReviews(): void { if (this.recipe) this.loadReviews(this.recipe.id); }
  private loadFavorite(id: number): void {
    this.favoriteLoading = true;
    this.favoriteLoadError = '';
    this.api.favorites().subscribe({
      next: recipes => {
        this.favorite = recipes.some(recipe => recipe.id === id);
        this.favoriteLoading = false;
      },
      error: error => {
        this.favoriteLoading = false;
        this.favoriteLoadError = apiErrorMessage(error, 'Could not load saved status. Try again.');
      },
    });
  }
  retryFavoriteStatus(): void { if (this.recipe) this.loadFavorite(this.recipe.id); }
}
