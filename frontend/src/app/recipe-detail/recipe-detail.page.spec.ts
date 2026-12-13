import { ActivatedRoute, Router } from '@angular/router';
import { AlertController } from '@ionic/angular';
import { of, Subject, throwError } from 'rxjs';
import { ApiService, RecipeDetail, RecipePantryCheck, RecipePantryRow } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { ExportService } from '../services/export.service';
import { HouseholdContextService } from '../services/household-context.service';
import { RecipeDetailPage } from './recipe-detail.page';

describe('RecipeDetailPage shopping list', () => {
  let api: jasmine.SpyObj<ApiService>;
  let household: jasmine.SpyObj<HouseholdContextService>;
  let exportsSpy: jasmine.SpyObj<ExportService>;
  let alertsSpy: jasmine.SpyObj<AlertController>;
  let router: jasmine.SpyObj<Router>;
  const answer = (role: string) => alertsSpy.create.and.resolveTo({ present: () => Promise.resolve(), onDidDismiss: () => Promise.resolve({ role }) } as never);
  let page: RecipeDetailPage;

  const recipe = {
    id: 9, name: 'Chicken Tinola', instructions: 'Cook.', servings: 4,
    ingredients: [
      { id: 1, name: 'Chicken', quantity: '500', unit: 'g', substitutes: [] },
      { id: 2, name: 'Rice', quantity: '1', unit: 'kg', substitutes: [] },
      { id: 3, name: 'Tomatoes', quantity: '2', unit: 'pcs', substitutes: [] },
      { id: 4, name: 'Salt', quantity: '', unit: '', substitutes: [] },
    ],
  } as unknown as RecipeDetail;

  const row = (name: string, status: RecipePantryRow['status'], extra: Partial<RecipePantryRow> = {}): RecipePantryRow => ({ name, status, is_staple: false, on_list: false, ...extra });
  const check = (rows: RecipePantryRow[]): RecipePantryCheck => ({ scope: 'personal', servings: 4, ingredients: rows });
  const standard = check([
    row('Chicken', 'low_stock', { quantity: '500', unit: 'g', missing_quantity: 300 }),
    row('Rice', 'ready', { quantity: '1', unit: 'kg' }),
    row('Tomatoes', 'missing', { quantity: '2', unit: 'pcs' }),
    row('Salt', 'needs_review'),
  ]);

  const build = (query: Record<string, string> = {}, activeFamily: { id: number } | null = null) => {
    api = jasmine.createSpyObj<ApiService>('ApiService', ['recipe', 'recipeNutrition', 'recipeReviews', 'favorites', 'recipePantryCheck', 'addRecipeIngredientsToList', 'reviewRecipe', 'createMealPlan']);
    api.recipe.and.returnValue(of(recipe));
    api.recipeNutrition.and.returnValue(throwError(() => new Error('none')));
    api.recipeReviews.and.returnValue(of([]));
    api.favorites.and.returnValue(of([]));
    api.recipePantryCheck.and.returnValue(of(standard));
    exportsSpy = jasmine.createSpyObj<ExportService>('ExportService', ['downloadPdf']);
    household = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    household.refresh.and.returnValue(of({ activeFamily } as unknown as import("../services/household-context.service").HouseholdContextState));
    const route = { snapshot: { paramMap: { get: () => '9' }, queryParamMap: { get: (key: string) => query[key] ?? null } } } as unknown as ActivatedRoute;
    alertsSpy = jasmine.createSpyObj<AlertController>('AlertController', ['create']);
    router = jasmine.createSpyObj<Router>('Router', ['navigate', 'navigateByUrl']);
    page = new RecipeDetailPage(api, route, router, household, { user: { id: 7 } } as AuthService, exportsSpy, alertsSpy);
    page.ionViewWillEnter();
  };

  beforeEach(() => build());

  it('ticks what the pantry cannot cover and leaves the rest', () => {
    expect(api.recipePantryCheck).toHaveBeenCalledWith(9, 4, undefined);
    expect(page.selectedNames).toEqual(['Chicken', 'Tomatoes']);      // low stock + missing; rice is in the pantry; salt needs checking by hand
    expect(page.chipFor(standard.ingredients[0])?.label).toBe('Low: need 300 g more');
    expect(page.shoppingTarget).toBe('your personal list');
  });

  it('does not tick something that is already on the list, and says how much is there', () => {
    api.recipePantryCheck.and.returnValue(of(check([row('Tomatoes', 'missing', { on_list: true, list_quantity: '4', unit: 'pcs' })])));
    page.loadPantryCheck();

    expect(page.selectedNames).toEqual([]);
    expect(page.onListLabel(page.pantry!.ingredients[0])).toBe('Already on your list: 4 pcs');
  });

  it('shows the amounts for the chosen servings', () => {
    page.servings = 8;
    expect(page.rowLabel(standard.ingredients[0])).toBe('1000 g Chicken');
    expect(page.rowLabel(standard.ingredients[3])).toBe('Salt');
  });

  it('keeps what the cook ticked by hand when the servings change and the check reloads', () => {
    jasmine.clock().install();
    page.toggleIngredient('Rice', true);                              // tick something the pantry has
    page.toggleIngredient('Tomatoes', false);                         // untick something it ticked

    page.servings = 8;
    page.onServingsChange();
    page.onServingsChange();                                          // typing again restarts the wait
    jasmine.clock().tick(499);
    expect(api.recipePantryCheck).toHaveBeenCalledTimes(1);           // not yet
    jasmine.clock().tick(2);

    expect(api.recipePantryCheck).toHaveBeenCalledTimes(2);
    expect(api.recipePantryCheck.calls.mostRecent().args).toEqual([9, 8, undefined]);
    expect(page.selectedNames).toEqual(['Chicken', 'Rice']);          // chicken by default, rice by hand, tomatoes unticked by hand
    jasmine.clock().uninstall();
  });

  it('ignores an old answer that arrives after a newer one', () => {
    const slow = new Subject<RecipePantryCheck>();
    api.recipePantryCheck.and.returnValues(slow, of(check([row('Rice', 'missing')])));
    page.loadPantryCheck();                                           // slow request
    page.loadPantryCheck();                                           // newer request answers first
    slow.next(check([row('Chicken', 'missing')]));                    // the old one answers late

    expect(page.pantry!.ingredients.map(item => item.name)).toEqual(['Rice']);
  });

  describe('swapping an ingredient', () => {
    const tamari = { name: 'tamari', amount: 1, unit: 'pcs', note: 'Same amount.', in_pantry: false, approximate: true };
    const aminos = { name: 'coconut aminos', amount: 1, unit: 'pcs', note: 'Milder.', in_pantry: true, approximate: true };
    const withSwaps = () => {
      api.recipePantryCheck.and.returnValue(of(check([
        row('Chicken', 'ready', { quantity: '500', unit: 'g' }),
        row('Tomatoes', 'missing', { quantity: '2', unit: 'pcs', substitute_options: [tamari, aminos] }),
      ])));
      page.loadPantryCheck();
    };

    it('ticks a swap that has to be bought, unticks one already in the pantry, and goes back to the original', () => {
      withSwaps();
      const tomatoes = page.pantry!.ingredients[1];
      expect(page.selected['Tomatoes']).toBeTrue();

      page.chooseSwap(tomatoes, aminos);
      expect(page.swapFor(tomatoes)?.name).toBe('coconut aminos');
      expect(page.selected['Tomatoes']).toBeFalse();                 // nothing to buy

      page.chooseSwap(tomatoes, tamari);
      expect(page.selected['Tomatoes']).toBeTrue();

      page.chooseSwap(tomatoes, null);
      expect(page.swapFor(tomatoes)).toBeNull();
      expect(page.selected['Tomatoes']).toBeTrue();                  // the original is missing again
    });

    it('sends only the swaps for ticked rows, and forgets them once they are on the list', () => {
      withSwaps();
      api.addRecipeIngredientsToList.and.returnValue(of({ items: [], message: 'Added 1 item to your personal shopping list.' }));
      page.chooseSwap(page.pantry!.ingredients[1], tamari);

      page.addSelectedToList();

      expect(api.addRecipeIngredientsToList.calls.mostRecent().args[1]).toEqual({ names: ['Tomatoes'], servings: 4, familyId: undefined, swaps: { Tomatoes: 'tamari' } });
      expect(page.swaps).toEqual({});
    });

    it('prints what to buy now, and what it replaces, in the PDF', () => {
      withSwaps();
      page.chooseSwap(page.pantry!.ingredients[1], tamari);

      const lines = page.pdfDocument().sections[0].lines;
      expect(lines).toEqual([{ text: 'tamari (about 1 pcs)', note: 'instead of Tomatoes' }]);
    });
  });

  it('adds exactly the ticked items, scaled, and refreshes so they show as already on the list', () => {
    api.addRecipeIngredientsToList.and.returnValue(of({ items: [], message: 'Added 2 items to your personal shopping list.' }));
    page.servings = 6;

    page.addSelectedToList();

    expect(api.addRecipeIngredientsToList).toHaveBeenCalledOnceWith(9, { names: ['Chicken', 'Tomatoes'], servings: 6, familyId: undefined });
    expect(page.listMessage).toBe('Added 2 items to your personal shopping list.');
    expect(api.recipePantryCheck).toHaveBeenCalledTimes(2);           // looked again after adding
  });

  it('cannot be double-tapped while adding', () => {
    const pending = new Subject<{ items: never[]; message: string }>();
    api.addRecipeIngredientsToList.and.returnValue(pending);

    page.addSelectedToList();
    page.addSelectedToList();

    expect(api.addRecipeIngredientsToList).toHaveBeenCalledTimes(1);
    expect(page.addingToList).toBeTrue();
    pending.next({ items: [], message: 'ok' });
    expect(page.addingToList).toBeFalse();
  });

  it('reports a favorite status failure and allows retry without replacing the last known value', () => {
    page.favorite = true;
    api.favorites.and.returnValue(throwError(() => ({ status: 422, error: { message: 'Could not load favorites.' } })));

    page.load(9);

    expect(page.favoriteLoadError).toBe('Could not load favorites.');
    expect(page.favorite).toBeTrue();
    expect(page.favoriteLoading).toBeFalse();

    api.favorites.and.returnValue(of([{ id: 9 } as never]));
    page.retryFavoriteStatus();

    expect(page.favoriteLoadError).toBe('');
    expect(page.favorite).toBeTrue();
  });

  it('shows review load failures instead of presenting an empty rating state and preserves known reviews', () => {
    const previous = { id: 1, rating: 5, review: 'Great', user: { id: 2, name: 'Cook' } };
    page.reviews = [previous];
    api.recipeReviews.and.returnValue(throwError(() => ({ status: 422, error: { message: 'Ratings are unavailable.' } })));

    page.load(9);

    expect(page.reviewsLoadError).toBe('Ratings are unavailable.');
    expect(page.reviewsLoading).toBeFalse();
    expect(page.reviews).toEqual([previous]);

    api.recipeReviews.and.returnValue(of([]));
    page.retryReviews();

    expect(page.reviewsLoadError).toBe('');
    expect(page.reviews).toEqual([]);
  });

  it('shows a clear error beside the button and lets the cook try again', () => {
    api.addRecipeIngredientsToList.and.returnValue(throwError(() => ({ status: 500 })));

    page.addSelectedToList();

    expect(page.listError).toContain('Could not add to the shopping list');
    expect(page.addingToList).toBeFalse();
    expect(page.listMessage).toBe('');
  });

  it('adds nothing when nothing is ticked', () => {
    page.selectAllIngredients(false);

    page.addSelectedToList();

    expect(page.selectedNames).toEqual([]);
    expect(api.addRecipeIngredientsToList).not.toHaveBeenCalled();
    page.selectAllIngredients(true);
    expect(page.selectedNames.length).toBe(4);
  });

  it('uses the household pantry and list when a household is active, and the personal ones when asked', () => {
    build({}, { id: 5 });
    expect(api.recipePantryCheck).toHaveBeenCalledWith(9, 4, 5);
    expect(page.shoppingTarget).toBe('your household list');
    api.addRecipeIngredientsToList.and.returnValue(of({ items: [], message: 'ok' }));
    page.addSelectedToList();
    expect(api.addRecipeIngredientsToList.calls.mostRecent().args[1].familyId).toBe(5);

    build({ personal: '1' }, { id: 5 });                              // opened from a personal list on purpose
    expect(api.recipePantryCheck).toHaveBeenCalledWith(9, 4, undefined);
    expect(page.shoppingTarget).toBe('your personal list');

    build({ family_id: '8' }, null);                                  // opened from a household's page
    expect(api.recipePantryCheck).toHaveBeenCalledWith(9, 4, 8);
  });

  it('keeps the last good check when a later one cannot load (for example offline)', () => {
    const before = page.pantry;
    api.recipePantryCheck.and.returnValue(throwError(() => ({ status: 500 })));
    page.loadPantryCheck();

    expect(before).toBeDefined();
    expect(page.pantry).toBe(before);
  });

  it('never uses more than 100 servings (the server limit) and whole numbers only', () => {
    page.servings = 150 as never;
    expect(page.effectiveServings).toBe(100);
    page.servings = 1.4 as never;
    expect(page.effectiveServings).toBe(1);
  });

  it('uses one whole-number servings value for the amounts, the check and the list', () => {
    page.servings = 2.5 as never;
    expect(page.effectiveServings).toBe(3);
    expect(page.rowLabel(standard.ingredients[0])).toBe('375 g Chicken');   // 500 g for 4 servings, scaled to 3

    page.servings = 0 as never;
    expect(page.effectiveServings).toBe(4);                                 // falls back to the recipe's own servings
    page.servings = '' as never;
    expect(page.effectiveServings).toBe(4);
  });

  it('treats a recipe with no servings as written (the same rule the server uses)', () => {
    const noServings = { ...recipe, servings: undefined } as unknown as RecipeDetail;
    api.recipe.and.returnValue(of(noServings));
    page.ionViewWillEnter();

    expect(page.effectiveServings).toBe(1);
    expect(page.rowLabel(standard.ingredients[0])).toBe('500 g Chicken');
    expect(api.recipePantryCheck.calls.mostRecent().args[1]).toBe(1);
  });

  it('shows each row\'s own amount when an ingredient appears twice', () => {
    const twice = check([row('Salt', 'missing', { quantity: '1', unit: 'tsp' }), row('Salt', 'missing', { quantity: '3', unit: 'tbsp' })]);

    expect(page.rowLabel(twice.ingredients[0])).toBe('1 tsp Salt');
    expect(page.rowLabel(twice.ingredients[1])).toBe('3 tbsp Salt');
  });

  it('cancels a pending servings re-check when the page is left, and ignores an answer still on its way', () => {
    jasmine.clock().install();
    page.servings = 8 as never;
    page.onServingsChange();
    const callsBefore = api.recipePantryCheck.calls.count();

    page.ionViewWillLeave();
    jasmine.clock().tick(1000);

    expect(api.recipePantryCheck.calls.count()).toBe(callsBefore);        // the re-check never fired
    jasmine.clock().uninstall();

    const slow = new Subject<RecipePantryCheck>();
    api.recipePantryCheck.and.returnValue(slow);
    page.loadPantryCheck();
    page.ionViewWillLeave();
    slow.next(check([row('Rice', 'missing')]));
    expect(page.pantry!.ingredients.map(item => item.name)).not.toEqual(['Rice']); // a late answer after leaving is dropped
  });

  it('starts every visit clean: no old message, ticks or half-finished state', () => {
    api.addRecipeIngredientsToList.and.returnValue(of({ items: [], message: 'Added 2 items to your personal shopping list.' }));
    page.toggleIngredient('Rice', true);
    page.addSelectedToList();
    expect(page.listMessage).not.toBe('');

    page.ionViewWillLeave();
    page.ionViewWillEnter();                                              // back on the page

    expect(page.listMessage).toBe('');
    expect(page.listError).toBe('');
    expect(page.addingToList).toBeFalse();
    expect(page.selectedNames).toEqual(['Chicken', 'Tomatoes']);          // pantry defaults again, not last visit's choices
  });

  describe('star rating', () => {
    const review = (rating: number, userId = 99, text?: string) => ({ id: userId * 10 + rating, rating, review: text ?? null, user: { id: userId, name: 'Someone' } });

    it('shows the average to one decimal with the number of ratings, or "no ratings"', () => {
      expect(page.averageRating).toBeNull();
      expect(page.ratingCount).toBe(0);

      page.reviews = [review(5, 1), review(4, 2), review(4, 3)];
      expect(page.averageRating).toBe(4.3);
      expect(page.ratingCount).toBe(3);
      expect(page.stars.map(n => page.averageStarIcon(n))).toEqual(['star', 'star', 'star', 'star', 'star-outline']);
      page.reviews = [review(3, 1), review(4, 2)];                      // 3.5 shows four stars with the last half
      expect(page.stars.map(n => page.averageStarIcon(n))).toEqual(['star', 'star', 'star', 'star-half', 'star-outline']);
    });

    it('shows my own earlier rating and comment when the reviews load', () => {
      api.recipeReviews.and.returnValue(of([review(2, 99), review(5, 7, 'Lovely')]));    // I am user 7
      page.rating = 0;
      page.ionViewWillEnter();

      expect(page.myReview?.rating).toBe(5);
      expect(page.rating).toBe(5);
      expect(page.reviewText).toBe('Lovely');
    });

    it('starts with nothing chosen and cannot save until a star is picked', () => {
      expect(page.rating).toBe(0);
      page.submitReview();
      expect(api.reviewRecipe).not.toHaveBeenCalled();
    });

    it('picks a rating by tap and by keyboard, staying between 1 and 5', () => {
      const key = (name: string) => ({ key: name, preventDefault: () => undefined, currentTarget: null } as unknown as KeyboardEvent);
      page.setRating(4);
      expect(page.rating).toBe(4);
      page.onStarKey(key('ArrowRight'), 4);
      expect(page.rating).toBe(5);
      page.onStarKey(key('ArrowRight'), 5);                              // cannot go past 5
      expect(page.rating).toBe(5);
      page.onStarKey(key('Home'), 5);
      expect(page.rating).toBe(1);
      page.onStarKey(key('ArrowLeft'), 1);                               // cannot go below 1
      expect(page.rating).toBe(1);
      page.onStarKey(key('End'), 1);
      expect(page.rating).toBe(5);
      page.onStarKey(key('a'), 5);                                       // other keys do nothing
      expect(page.rating).toBe(5);
    });

    it('saves once, confirms, and reloads the ratings', () => {
      api.reviewRecipe.and.returnValue(of({}));
      page.setRating(4);
      page.reviewText = 'Good';

      page.submitReview();

      expect(api.reviewRecipe).toHaveBeenCalledOnceWith(9, 4, 'Good');
      expect(page.ratingMessage).toBe('Your rating was saved.');
      expect(page.savingRating).toBeFalse();
      expect(api.recipeReviews).toHaveBeenCalledTimes(2);                 // loaded at open, and again after saving
    });

    it('shows an error beside the button when saving fails and lets the cook try again', () => {
      api.reviewRecipe.and.returnValue(throwError(() => ({ status: 500 })));
      page.setRating(3);

      page.submitReview();

      expect(page.ratingError).toContain('Could not save your rating');
      expect(page.ratingMessage).toBe('');
      expect(page.savingRating).toBeFalse();
    });

    it('cannot be double-submitted while saving', () => {
      const pending = new Subject<unknown>();
      api.reviewRecipe.and.returnValue(pending);
      page.setRating(5);

      page.submitReview();
      page.submitReview();

      expect(api.reviewRecipe).toHaveBeenCalledTimes(1);
    });
  });

  describe('PDF of the ticked items', () => {
    it('lists only the ticked items, at the chosen servings, with their pantry notes', () => {
      page.servings = 8 as never;
      const document = page.pdfDocument();

      expect(document.title).toBe('Shopping list: Chicken Tinola');
      expect(document.subtitle).toContain('For 8 servings');
      expect(document.subtitle).toContain('your personal pantry');
      expect(document.sections[0].lines).toEqual([
        { text: '1000 g Chicken', note: 'Low: need 300 g more' },
        { text: '4 pcs Tomatoes', note: 'Not in your pantry' },
      ]);                                                              // rice (in the pantry) and salt (check the amount) were not ticked
    });

    it('says household when a household is active', () => {
      build({}, { id: 5 });

      expect(page.pdfDocument().subtitle).toContain('your household pantry');
    });

    it('saves a file named after the recipe and confirms it', async () => {
      exportsSpy.downloadPdf.and.returnValue(Promise.resolve());
      page.downloadPdf();
      await Promise.resolve(); await Promise.resolve();

      expect(exportsSpy.downloadPdf).toHaveBeenCalledOnceWith('whattocook-shopping-chicken-tinola.pdf', jasmine.objectContaining({ title: 'Shopping list: Chicken Tinola' }));
      expect(page.pdfMessage).toBe('Saved whattocook-shopping-chicken-tinola.pdf.');
    });

    it('does nothing when nothing is ticked', () => {
      page.selectAllIngredients(false);

      page.downloadPdf();

      expect(exportsSpy.downloadPdf).not.toHaveBeenCalled();
    });
  });

  describe("Cook now and the diabetic warning", () => {
    const warning = { status: 422, error: { code: "health_warning", message: "This recipe has rice, so it does not fit a diabetic or low-sugar profile.", errors: { recipe_id: ["This recipe has rice, so it does not fit a diabetic or low-sugar profile."] } } };
    const plan = { id: 77 } as never;

    it("asks first, then cooks anyway and sends the confirmation", async () => {
      api.createMealPlan.and.returnValues(throwError(() => warning) as never, of({ id: 77 }) as never);
      answer("confirm");

      page.cookNow();
      await new Promise(resolve => setTimeout(resolve));

      expect(alertsSpy.create).toHaveBeenCalledTimes(1);
      expect(api.createMealPlan).toHaveBeenCalledTimes(2);
      expect(api.createMealPlan.calls.argsFor(0)[0].acknowledge_health_warning).toBeUndefined();
      expect(api.createMealPlan.calls.argsFor(1)[0].acknowledge_health_warning).toBeTrue();
      expect(router.navigate).toHaveBeenCalledWith(["/cooking", 77]);
    });

    it("stops quietly when the cook says not now", async () => {
      api.createMealPlan.and.returnValue(throwError(() => warning));
      answer("cancel");

      page.cookNow();
      await new Promise(resolve => setTimeout(resolve));

      expect(api.createMealPlan).toHaveBeenCalledTimes(1);
      expect(page.startingCooking).toBeFalse();
      expect(page.cookMessage).toBe("");
      expect(router.navigate).not.toHaveBeenCalled();
    });

    it("never offers to override anything else, such as an allergy", async () => {
      api.createMealPlan.and.returnValue(throwError(() => ({ status: 422, error: { message: "has shrimp", errors: { recipe_id: ["This recipe has shrimp, which a diner here avoids."] } } })));

      page.cookNow();
      await new Promise(resolve => setTimeout(resolve));

      expect(alertsSpy.create).not.toHaveBeenCalled();
      expect(page.cookMessage).toContain("shrimp");
    });
  });
});
