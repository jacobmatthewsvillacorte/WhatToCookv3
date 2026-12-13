import { Component, OnDestroy } from '@angular/core';
import { Router } from '@angular/router';
import { ApiService, Family, PackageItem, Recommendation, RecipeIngredient } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { AlertController } from '@ionic/angular';
import { Subscription } from 'rxjs';
import { localDateString } from '../shared/dates';
import { apiErrorMessage } from '../shared/errors';
import { confirmHealthWarning, healthWarning } from '../shared/health-warning';
import { Craving, CRAVING_EMPTY, pantryLine, tasteNote, TasteNote } from '../shared/meal-insights';

@Component({ selector: 'app-recipes', templateUrl: 'recipes.page.html', styleUrls: ['recipes.page.scss'], standalone: false })
export class RecipesPage implements OnDestroy {
  recipes: Recommendation[] = [];
  loading = false;
  /** Set after the first successful load: later visits refresh quietly instead of showing a skeleton. */
  private hasLoaded = false;
  /** Scope of the list on screen: a household switched elsewhere must not show the old household's matches. */
  private loadedScopeKey?: string;
  loadingMore = false;
  searchError = '';
  message = '';
  favorites = new Set<number>();
  favoritesLoading = false;
  favoritesError = '';
  householdName = '';
  families: Family[] = [];
  cookingScope: 'personal' | number = 'personal';
  searchTerm = '';
  mealType = '';
  difficulty = '';
  /** 0 = any time (the API only receives a positive limit). */
  maxTime = 0;
  showFilters = false;
  currentPage = 1;
  lastPage = 1;
  confirmingIngredient?: RecipeIngredient;
  confirmingPackage?: PackageItem;
  packageAmount?: number;
  packageUnit = 'g';
  savingConversion = false;
  startingRecipeId?: number;
  /** "What are you craving?" chip; 'healthiest' sorts, tag cravings filter (both server-side, before paging). */
  craving: Craving = 'for_you';
  /** A Cook now failure, shown inside the card that was tapped. */
  cookError?: { recipeId: number; message: string };
  private cookBusy = false;
  /** Set once the user picks a scope on this page; until then follow the household selected elsewhere. */
  private scopeChosenHere = false;
  private activeFamilyId?: number;
  private searchTimer?: ReturnType<typeof setTimeout>;
  private searchSubscription?: Subscription;

  constructor(private api: ApiService, private householdContext: HouseholdContextService, private auth: AuthService, private router: Router, private alerts: AlertController) {}
  ionViewWillEnter(): void {
    this.startingRecipeId = undefined;
    this.addedToList = new Set<number>();
    this.shoppingListAction = undefined;
    this.loadRecipeDiscovery();
  }
  ngOnDestroy(): void {
    if (this.searchTimer) clearTimeout(this.searchTimer);
    this.searchSubscription?.unsubscribe();
  }

  get cookingScopeDescription(): string {
    return this.activeFamilyId ? `${this.householdName}'s shared pantry and household dietary safety rules are used.` : 'Only your personal pantry and your own dietary preferences are used.';
  }
  get hasMore(): boolean { return this.currentPage < this.lastPage; }

  onSearchChanged(): void {
    if (this.searchTimer) clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.loadRecipes(), 300);
  }
  applyFilters(): void { this.loadRecipes(); }
  get activeFilterCount(): number { return [this.mealType, this.difficulty, Number(this.maxTime) > 0].filter(Boolean).length; }
  clearFilters(): void { this.mealType = ''; this.difficulty = ''; this.maxTime = 0; this.loadRecipes(); }
  setCraving(craving: Craving): void { this.craving = craving; this.loadRecipes(); }
  get emptyMessage(): string { return this.craving === 'for_you' || this.craving === 'healthiest' ? 'Try changing the filters or search terms.' : CRAVING_EMPTY[this.craving]; }
  pantryLine(item: Recommendation): string { return pantryLine(item); }
  taste(item: Recommendation): TasteNote | null { return tasteNote(item.preference); }

  loadRecipeDiscovery(): void {
    const userId = this.auth.user?.id;
    if (!this.api.hasToken || !userId) { this.message = 'Connect your account on Home to browse recipes.'; return; }
    // A household switched on another screen: show loading now, not the old household's matches.
    const snapshotScope = String(this.householdContext.snapshot?.activeFamily?.id ?? 'personal');
    this.loading = !this.hasLoaded || (!this.scopeChosenHere && this.loadedScopeKey !== undefined && snapshotScope !== this.loadedScopeKey);
    this.searchError = '';
    this.householdContext.refresh(userId).subscribe({
      next: context => {
        this.families = context.families;
        if (!this.scopeChosenHere) this.cookingScope = context.activeFamily?.id ?? 'personal';
        const selected = this.cookingScope === 'personal' ? undefined : context.families.find(family => family.id === Number(this.cookingScope));
        this.activeFamilyId = selected?.id;
        this.householdName = selected?.name || '';
        this.loadFavorites();
        const scopeKey = String(this.activeFamilyId ?? 'personal');
        this.loadRecipes(1, false, scopeKey === this.loadedScopeKey);
        this.loadedScopeKey = scopeKey;
      },
      error: () => { this.searchError = 'Could not load your household context. Check your connection and try again.'; this.loading = false; },
    });
  }

  changeCookingScope(): void {
    this.scopeChosenHere = true;
    const family = this.cookingScope === 'personal' ? undefined : this.families.find(item => item.id === Number(this.cookingScope));
    this.activeFamilyId = family?.id;
    this.householdName = family?.name || '';
    this.addedToList = new Set<number>();
    this.shoppingListAction = undefined;
    this.loadRecipes();
  }

  loadMore(): void { if (this.hasMore && !this.loadingMore) this.loadRecipes(this.currentPage + 1, true); }
  showRecipeDetails(recipe: Recommendation): void { this.router.navigate(['/recipes', recipe.recipe.id], { queryParams: this.activeFamilyId ? { family_id: this.activeFamilyId } : { personal: 1 } }); }
  /** Recipes for which the backend confirmed every missing ingredient was already on the list. */
  addedToList = new Set<number>();
  addingToListId?: number;
  shoppingListAction?: { family: Family | null };
  addMissingIngredientsToShoppingList(recipe: Recommendation): void {
    const id = recipe.recipe.id;
    if (this.addingToListId || this.addedToList.has(id)) return;
    this.addingToListId = id;
    this.api.addMissingToList(id, this.activeFamilyId).subscribe({
      next: result => {
        this.addingToListId = undefined;
        const added = Number(result.added) || 0;
        const alreadyOnList = Number(result.already_on_list) || 0;
        this.addedToList = new Set(this.addedToList);
        if (added === 0 && alreadyOnList > 0) this.addedToList.add(id);
        else this.addedToList.delete(id);

        const targetFamily = this.activeFamilyId
          ? this.families.find(family => family.id === this.activeFamilyId) || null
          : null;
        const targetList = targetFamily ? `${targetFamily.name}'s shared list` : 'your personal list';
        const summary = added > 0
          ? `Added ${added} missing ingredient${added === 1 ? '' : 's'}`
          : alreadyOnList > 0
            ? `${alreadyOnList} missing ingredient${alreadyOnList === 1 ? '' : 's'} already on the list; no new items were added`
            : result.message || 'Shopping list updated';
        this.message = `${recipe.recipe.name}: ${summary}. Items are on ${targetList}.`;

        const currentFamily = this.householdContext.snapshot.activeFamily;
        if ((currentFamily?.id ?? null) !== (targetFamily?.id ?? null)) {
          const currentList = currentFamily ? `${currentFamily.name}'s shared list` : 'your personal list';
          this.message += ` The Shopping list is currently showing ${currentList}, so these items will not appear there.`;
          this.shoppingListAction = { family: targetFamily };
        } else {
          this.shoppingListAction = undefined;
        }
      },
      error: error => { this.addingToListId = undefined; this.message = apiErrorMessage(error, 'Could not update the shopping list.'); },
    });
  }
  viewShoppingList(): void {
    if (!this.shoppingListAction) return;
    this.householdContext.select(this.auth.user?.id, this.shoppingListAction.family);
    void this.router.navigate(['/shopping-list']);
  }
  async cookNow(recipe: Recommendation): Promise<void> {
    // Claimed before the servings prompt: two quick taps used to open two prompts and create two meals.
    if (this.startingRecipeId || this.cookBusy) return;
    this.cookBusy = true;
    const servings = await this.chooseServings(recipe);
    if (!servings) { this.cookBusy = false; return; }
    this.startingRecipeId = recipe.recipe.id;
    this.cookError = undefined;
    this.startMeal(recipe, servings, false);
  }
  /** Creates the meal; a diabetic / low-sugar warning asks the cook first, anything else (allergy...) is an error. */
  private startMeal(recipe: Recommendation, servings: number, acknowledged: boolean): void {
    this.api.createMealPlan({ recipe_id: recipe.recipe.id, family_id: this.activeFamilyId, planned_date: localDateString(), meal_type: recipe.recipe.meal_type || 'dinner', servings, ...(acknowledged ? { acknowledge_health_warning: true } : {}) }).subscribe({
      next: plan => { this.startingRecipeId = undefined; this.cookBusy = false; this.router.navigate(['/cooking', plan.id]); },
      error: async error => {
        const warning = acknowledged ? null : healthWarning(error);
        if (warning && await confirmHealthWarning(this.alerts, warning)) { this.startMeal(recipe, servings, true); return; }
        this.startingRecipeId = undefined; this.cookBusy = false;
        this.cookError = warning ? undefined : { recipeId: recipe.recipe.id, message: apiErrorMessage(error, 'Could not start cooking. Please try again.') };
      },
    });
  }
  private async chooseServings(recipe: Recommendation): Promise<number | undefined> {
    let servings: number | undefined;
    const alert = await this.alerts.create({ header: `Cook ${recipe.recipe.name}?`, message: 'One serving is roughly one person.', inputs: [{ name: 'servings', type: 'number', value: String(recipe.recipe.servings || 1), min: 1, max: 100, label: 'People to cook for' }], buttons: [{ text: 'Cancel', role: 'cancel' }, { text: 'Start cooking', role: 'confirm', handler: values => { servings = Math.max(1, Math.min(100, Number(values.servings) || 1)); } }] });
    await alert.present(); await alert.onDidDismiss(); return servings;
  }
  toggleFavorite(recipe: Recommendation): void {
    if (this.favoritesLoading || this.favoritesError) return;
    const id = recipe.recipe.id;
    const isFavorite = this.favorites.has(id);
    (isFavorite ? this.api.unfavoriteRecipe(id) : this.api.favoriteRecipe(id)).subscribe({
      next: () => isFavorite ? this.favorites.delete(id) : this.favorites.add(id),
      error: () => this.message = 'Could not update favorites.',
    });
  }
  recipeImage(recipe: Recommendation): string { return recipe.recipe.image_url || 'assets/shapes.svg'; }
  useFallbackImage(event: Event): void { (event.target as HTMLImageElement).src = 'assets/shapes.svg'; }
  openPackageConfirmation(ingredient: RecipeIngredient): void { const item = ingredient.package_items?.[0]; if (!item) return; this.confirmingIngredient = ingredient; this.confirmingPackage = item; this.packageAmount = undefined; this.packageUnit = ingredient.unit || 'g'; }
  closePackageConfirmation(): void { this.confirmingIngredient = undefined; this.confirmingPackage = undefined; }
  savePackageConversion(): void {
    if (!this.confirmingPackage || !this.packageAmount || this.packageAmount <= 0 || this.savingConversion) return;
    this.savingConversion = true;
    this.api.confirmPackageConversion(this.confirmingPackage.id, this.packageAmount, this.packageUnit).subscribe({
      next: result => { this.savingConversion = false; this.message = result.message; this.closePackageConfirmation(); this.loadRecipes(); },
      error: () => { this.savingConversion = false; this.message = 'Could not save that package conversion.'; },
    });
  }

  private loadRecipes(page = 1, append = false, quiet = false): void {
    // Returning to the tab refreshes quietly; a new search, chip, filter or scope shows loading.
    if (!append) { this.loading = !(quiet && this.hasLoaded); this.searchError = ''; }
    else this.loadingMore = true;
    this.searchSubscription?.unsubscribe();
    this.searchSubscription = this.api.searchRecipes(this.searchTerm.trim(), this.activeFamilyId, {
      mealType: this.mealType, difficulty: this.difficulty, maxTime: this.maxTime, page,
      craving: this.craving === 'for_you' || this.craving === 'healthiest' ? undefined : this.craving,
      sort: this.craving === 'healthiest' ? 'healthiest' : this.craving === 'for_you' ? 'for_you' : 'name',
    }).subscribe({
      next: response => {
        this.recipes = append ? [...this.recipes, ...response.data] : response.data;
        this.currentPage = response.current_page;
        this.lastPage = response.last_page;
        this.hasLoaded = true;
        this.loading = false;
        this.loadingMore = false;
      },
      error: () => { this.searchError = 'Could not load recipes right now. Check your connection and try again.'; this.loading = false; this.loadingMore = false; },
    });
  }
  retryFavorites(): void { this.loadFavorites(); }
  private loadFavorites(): void {
    this.favoritesLoading = true;
    this.favoritesError = '';
    this.api.favorites().subscribe({
      next: recipes => {
        this.favorites = new Set(recipes.map(recipe => recipe.id));
        this.favoritesLoading = false;
      },
      error: error => {
        this.favoritesLoading = false;
        this.favoritesError = apiErrorMessage(error, 'Could not load your saved recipes. Try again.');
      },
    });
  }
}
