import { ActivatedRoute, Router } from '@angular/router';
import { of, Subject, throwError } from 'rxjs';
import { AuthService } from '../services/auth.service';
import { ApiService, MealPlanPreflight } from '../services/api.service';
import { CookingProgressService } from '../services/cooking-progress.service';
import { CookingPage } from './cooking.page';

describe('CookingPage', () => {
  let api: jasmine.SpyObj<ApiService>;
  let router: jasmine.SpyObj<Router>;
  let progress: jasmine.SpyObj<CookingProgressService>;
  let component: CookingPage;

  const preflight: MealPlanPreflight = {
    meal_plan: { id: 42, recipe_id: 9, planned_date: '2099-08-03', meal_type: 'dinner', servings: 3 },
    recipe: { id: 9, name: 'Chicken Tinola', instructions: '  Prepare the chicken.\n\n Simmer with ginger. \n   ', ingredients: [{ name: 'Chicken', quantity: '1', unit: 'kg', substitutes: [] }] },
    diners: [], pantry_scope: 'personal', can_cook_from_pantry: true, can_mark_cooked_without_deduction: true,
    match_percentage: 100, ingredients: [], ingredients_by_status: { ready: [], low_stock: [], missing: [], needs_review: [] },
  };

  beforeEach(() => {
    api = jasmine.createSpyObj<ApiService>('ApiService', ['mealPlanPreflight', 'cookMealPlan', 'completeMealPlanWithoutDeduction', 'addMealPlanShortagesToShoppingList']);
    router = jasmine.createSpyObj<Router>('Router', ['navigate', 'navigateByUrl']);
    progress = jasmine.createSpyObj<CookingProgressService>('CookingProgressService', ['load', 'save', 'clear']);
    progress.load.and.returnValue({ stepIndex: 0 });
    const route = { snapshot: { paramMap: { get: () => '42' } } } as unknown as ActivatedRoute;
    component = new CookingPage(api, { user: { id: 7 } } as AuthService, progress, route, router);
  });

  it('parses only non-empty instruction lines and persists navigation', () => {
    api.mealPlanPreflight.and.returnValue(of(preflight));

    component.ionViewWillEnter();
    component.next();

    expect(component.steps).toEqual(['Prepare the chicken.', 'Simmer with ginger.']);
    expect(component.ingredientChecks).toEqual([false]);
    expect(component.progressLabel).toBe('Step 2 of 2');
    expect(progress.load).toHaveBeenCalledWith(7, 42, 2);
    expect(progress.save).toHaveBeenCalledWith(7, 42, 1);
  });

  it('keeps the ingredient checklist local to the guided cooking session', () => {
    api.mealPlanPreflight.and.returnValue(of(preflight));
    component.ionViewWillEnter();
    component.toggleIngredient(0, true);

    expect(component.checkedIngredientCount).toBe(1);
    expect(component.ingredientChecks).toEqual([true]);
  });

  it('uses the existing pantry-deduction completion action at finish', () => {
    api.mealPlanPreflight.and.returnValue(of(preflight));
    api.cookMealPlan.and.returnValue(of({ meal_plan: preflight.meal_plan, message: 'Done' }));
    component.ionViewWillEnter();
    component.finishWithPantryDeduction();

    expect(api.cookMealPlan).toHaveBeenCalledWith(42, '');
    expect(progress.clear).toHaveBeenCalledWith(7, 42);
    expect(router.navigate).toHaveBeenCalledWith(['/tabs/dashboard'], jasmine.objectContaining({ replaceUrl: true }));
  });

  it('counts a step timer down, can pause and resume, and says when time is up', () => {
    jasmine.clock().install();
    jasmine.clock().mockDate(new Date(2026, 10, 28, 12, 0, 0)); // the timer reads the wall clock

    component.startTimer(1);                 // e.g. from a "1 min timer" button on the step
    expect(component.timerLabel).toBe('1:00');
    jasmine.clock().tick(2000);
    expect(component.timerLabel).toBe('0:58');
    expect(component.timerRunning).toBeTrue();

    component.pauseTimer();
    jasmine.clock().tick(5000);
    expect(component.timerLabel).toBe('0:58'); // paused
    component.startTimer();                  // resume keeps the remaining time
    jasmine.clock().tick(58000);

    expect(component.timerLabel).toBe('0:00');
    expect(component.timerRunning).toBeFalse();
    expect(component.timerDone).toBeTrue();
    jasmine.clock().uninstall();
  });

  it('starts fresh sessions on "Get ready", resumes in Cook, and turns Next into Finish on the last step', () => {
    api.mealPlanPreflight.and.returnValue(of({ ...preflight, recipe: { ...preflight.recipe, instructions: '1. Prepare.\n2. Simmer 15-20 minutes.' } }));
    component.ionViewWillEnter();

    expect(component.phase).toBe('prep');
    expect(component.steps).toEqual(['Prepare.', 'Simmer 15-20 minutes.']);
    component.startCooking();
    component.next();
    expect(component.currentStepTimers).toEqual([20]);
    expect(component.isLastStep).toBeTrue();
    component.next();                        // Finish
    expect(component.showFinish).toBeTrue();
    component.previous();                    // back from the finish panel to the last step
    expect(component.showFinish).toBeFalse();
    expect(component.stepIndex).toBe(1);

    progress.load.and.returnValue({ stepIndex: 1 });
    component.ionViewWillEnter();
    expect(component.phase).toBe('cook');
  });

  it('never keeps the screen awake after leaving, even if loading finishes later', async () => {
    const request = jasmine.createSpy('request').and.resolveTo({ release: () => Promise.resolve() });
    const original = Object.getOwnPropertyDescriptor(navigator, 'wakeLock');
    Object.defineProperty(navigator, 'wakeLock', { value: { request }, configurable: true });
    const pendingLoad = new Subject<MealPlanPreflight>();
    api.mealPlanPreflight.and.returnValue(pendingLoad);

    component.ionViewWillEnter();
    component.ionViewWillLeave();            // user taps back while it is still loading
    pendingLoad.next(preflight);             // late response is ignored (request was cancelled)
    await Promise.resolve();

    expect(request).not.toHaveBeenCalled();
    expect(component.preflight).toBeUndefined();
    if (original) Object.defineProperty(navigator, 'wakeLock', original); else delete (navigator as unknown as Record<string, unknown>)['wakeLock'];
  });

  it('changes step with a horizontal swipe but not a small drag', () => {
    api.mealPlanPreflight.and.returnValue(of(preflight));
    component.ionViewWillEnter();
    component.startCooking();

    component.onSwipeStart({ clientX: 300 } as PointerEvent);
    component.onSwipeEnd({ clientX: 280 } as PointerEvent);
    expect(component.stepIndex).toBe(0);
    component.onSwipeStart({ clientX: 300 } as PointerEvent);
    component.onSwipeEnd({ clientX: 150 } as PointerEvent);
    expect(component.stepIndex).toBe(1);
  });

  it('explains which pantry ingredients block deduction', () => {
    component.preflight = {
      ...preflight,
      can_cook_from_pantry: false,
      ingredients_by_status: {
        ready: [],
        low_stock: [{ name: 'Chicken', status: 'low_stock', available: true, sufficient: false, missing_quantity: 1 }],
        missing: [{ name: 'Ginger', status: 'missing', available: false, sufficient: false }],
        needs_review: [{ name: 'Water', status: 'needs_review', available: true, sufficient: false }],
      },
    };

    component.requestFinishWithPantryDeduction();

    expect(component.confirmingCook).toBeFalse();
    expect(component.message).toContain('Chicken needs 1');
    expect(component.message).toContain('Ginger is missing');
    expect(component.message).toContain('Water needs review');
  });

  it('sends an already-cooked meal to its details instead of reopening cooking', () => {
    api.mealPlanPreflight.and.returnValue(of({ ...preflight, meal_plan: { ...preflight.meal_plan, status: 'completed' as const, completion_method: 'pantry_deducted' as const } }));

    component.ionViewWillEnter();

    expect(router.navigate).toHaveBeenCalledWith(['/meal-details', 42], { replaceUrl: true });
    expect(component.preflight).toBeUndefined();
  });


  // ---- Get ready list uses the pantry check --------------------------------------------------------------
  const pantryPlan = (overrides: Partial<MealPlanPreflight> = {}, order: number[] = [0, 1, 2, 3, 4]): MealPlanPreflight => {
    const recipeIngredients = [
      { id: 1, name: 'mung beans', quantity: '1', unit: 'cup', substitutes: [] },
      { id: 2, name: 'pork', quantity: '200', unit: 'g', substitutes: [] },
      { id: 3, name: 'tomato', quantity: '1', unit: 'pc', substitutes: [] },
      { id: 4, name: 'salt', quantity: '', unit: '', substitutes: [] },
      { id: 5, name: 'tofu', quantity: '100', unit: 'g', substitutes: [], is_substitute: true },
    ];
    const checks = [
      { name: 'mung beans', required_quantity: 1, unit: 'cup', available: true, sufficient: true, pantry_quantity: 2, missing_quantity: 0, status: 'ready' as const },
      { name: 'pork', required_quantity: 250, unit: 'g', available: true, sufficient: false, pantry_quantity: 100, missing_quantity: 150, status: 'low_stock' as const },
      { name: 'tomato', required_quantity: 1, unit: 'pc', available: false, sufficient: false, pantry_quantity: null, missing_quantity: 1, status: 'missing' as const },
      { name: 'salt', required_quantity: null, unit: '', available: false, sufficient: true, is_staple: true, status: 'ready' as const },
      { name: 'tofu', required_quantity: 100, unit: 'g', available: false, sufficient: false, status: 'missing' as const },
    ];
    const recipeOrdered = order.map(i => recipeIngredients[i]);
    const checksOrdered = order.map(i => checks[i]);
    const by = (status: string) => checksOrdered.filter(check => check.status === status);
    return {
      ...preflight,
      can_cook_from_pantry: false,
      recipe: { ...preflight.recipe, ingredients: recipeOrdered },
      ingredients: checksOrdered,
      ingredients_by_status: { ready: by('ready'), low_stock: by('low_stock'), missing: by('missing'), needs_review: by('needs_review') },
      ...overrides,
    } as MealPlanPreflight;
  };

  it('tags every ingredient with what the pantry says, in words', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();
    const chip = (name: string) => component.prepRows.find(row => row.ingredient.name === name)?.chip;

    expect(chip('mung beans')).toEqual(jasmine.objectContaining({ label: 'In your pantry', tone: 'success' }));
    expect(chip('pork')).toEqual(jasmine.objectContaining({ label: 'Low: need 150 g more', tone: 'warning' }));
    expect(chip('tomato')).toEqual(jasmine.objectContaining({ label: 'Not in your pantry', tone: 'danger' }));
    expect(chip('salt')).toEqual(jasmine.objectContaining({ label: 'Always have', tone: 'neutral' }));
    expect(chip('tofu')).toEqual(jasmine.objectContaining({ label: 'Alternative', tone: 'neutral' }));
  });

  it('says "check the amount" when the pantry cannot compare the units', () => {
    const plan = pantryPlan();
    plan.ingredients[1] = { ...plan.ingredients[1], status: 'needs_review' };
    api.mealPlanPreflight.and.returnValue(of(plan));
    component.ionViewWillEnter();

    expect(component.prepRows.find(row => row.ingredient.name === 'pork')?.chip?.label).toBe('Check the amount');
    expect(component.needsReviewCount).toBe(1);
  });

  it('lists problems first, alternatives last, and ticking still maps to the right ingredient', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();

    expect(component.prepRows.map(row => row.ingredient.name)).toEqual(['pork', 'tomato', 'mung beans', 'salt', 'tofu']);
    const tomato = component.prepRows.find(row => row.ingredient.name === 'tomato')!;
    component.toggleIngredient(tomato.index, true);
    expect(component.ingredientChecks[2]).toBeTrue();              // tomato is index 2 in the recipe
    expect(component.prepRows.map(row => row.ingredient.name)[1]).toBe('tomato'); // and the list does not jump around
  });

  it('pre-ticks what the pantry has, counts only real ingredients, and offers a way to sort out the rest', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();

    expect(component.ingredientChecks).toEqual([true, false, false, true, false]); // beans + salt ticked; tofu (alternative) never
    expect(component.checkedIngredientCount).toBe(2);
    expect(component.mainIngredientCount).toBe(4);                   // the alternative is not counted
    expect(component.problemCount).toBe(2);                          // pork + tomato, not the alternative
    expect(component.hasShortages).toBeTrue();
    expect(component.allIngredientsChecked).toBeFalse();
    expect(component.prepHint).toContain('Ticked items are in your pantry');
  });

  it('starts everything ticked, with no warning, when the pantry covers the whole recipe', () => {
    const plan = pantryPlan({ can_cook_from_pantry: true });
    plan.ingredients = plan.ingredients.map(check => ({ ...check, status: 'ready' as const }));
    api.mealPlanPreflight.and.returnValue(of(plan));
    component.ionViewWillEnter();

    expect(component.problemCount).toBe(0);
    expect(component.allIngredientsChecked).toBeTrue();              // button reads "Start cooking"
    expect(component.prepHint).toContain('Everything is in your pantry');
  });

  it('never offers the shopping list for an alternative that is not in the pantry', () => {
    const plan = pantryPlan();
    plan.ingredients = plan.ingredients.map(check => (check.name === 'tofu' ? check : { ...check, status: 'ready' as const }));
    api.mealPlanPreflight.and.returnValue(of(plan));
    component.ionViewWillEnter();

    expect(component.problemCount).toBe(0);
    expect(component.hasShortages).toBeFalse();
  });

  it('shows the same scaled amount on the row as the pantry check uses', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();
    const pork = component.prepRows.find(row => row.ingredient.name === 'pork')!;

    expect(pork.ingredient.quantity).toBe('200');                    // the recipe is written for fewer servings
    expect(component.rowLabel(pork)).toBe('250 g pork');             // this meal needs 250 g, as the chip says
    expect(component.rowLabel(component.prepRows.find(row => row.ingredient.name === 'salt')!)).toBe('salt');
  });

  it('never shows another ingredient\'s status when the lists do not line up', () => {
    const plan = pantryPlan();
    plan.ingredients = [{ ...plan.ingredients[1], name: 'something else' }, ...plan.ingredients.slice(1)];
    api.mealPlanPreflight.and.returnValue(of(plan));
    component.ionViewWillEnter();

    expect(component.prepRows.find(row => row.ingredient.name === 'mung beans')?.chip).toBeNull(); // no status beats the wrong one
    expect(component.prepRows.find(row => row.ingredient.name === 'pork')?.chip?.label).toBe('Low: need 150 g more'); // found by name
  });

  it('keeps what the cook ticked when the page refreshes, even if the ingredient order changed', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();
    component.toggleIngredient(2, true);                              // tick the tomato by hand
    component.toggleIngredient(0, false);                             // and untick the beans

    api.mealPlanPreflight.and.returnValue(of(pantryPlan({}, [4, 3, 2, 1, 0]))); // reloaded in another order
    component.ionViewWillEnter();

    const ticked = (name: string) => component.ingredientChecks[component.preflight!.recipe.ingredients.findIndex(item => item.name === name)];
    expect(ticked('tomato')).toBeTrue();
    expect(ticked('mung beans')).toBeFalse();
  });

  it('adds the shortages to the shopping list once, and says when items need checking by hand', () => {
    const plan = pantryPlan();
    plan.ingredients = [...plan.ingredients.slice(0, 3), { ...plan.ingredients[3], status: 'needs_review' as const, is_staple: false }, plan.ingredients[4]];
    api.mealPlanPreflight.and.returnValue(of(plan));
    api.addMealPlanShortagesToShoppingList.and.returnValue(of({ items: [], message: 'Added 2 items to your shopping list.' }));
    component.ionViewWillEnter();

    component.addShortagesToShoppingList();
    component.addShortagesToShoppingList();                           // a second tap must not double the quantities

    expect(api.addMealPlanShortagesToShoppingList).toHaveBeenCalledOnceWith(42);
    expect(component.shoppingAdded).toBeTrue();
    expect(component.shoppingMessage).toBe('Added 2 items to your shopping list. 1 item needs checking by hand.');
  });

  it('shows a clear error next to the button when adding to the shopping list fails', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    api.addMealPlanShortagesToShoppingList.and.returnValue(throwError(() => ({ status: 500 })));
    component.ionViewWillEnter();

    component.addShortagesToShoppingList();

    expect(component.shoppingAdded).toBeFalse();
    expect(component.shoppingBusy).toBeFalse();
    expect(component.shoppingError).toContain('Could not add to the shopping list');
  });

  it('lets automatic ticks follow the pantry on a refresh but keeps the ones the cook set by hand', () => {
    api.mealPlanPreflight.and.returnValue(of(pantryPlan()));
    component.ionViewWillEnter();
    component.toggleIngredient(0, false);                              // the cook unticks the beans by hand
    expect(component.ingredientChecks[2]).toBeFalse();                 // tomato: missing, so not ticked

    // The cook opens the pantry, adds tomatoes, and comes back: the pantry now has them.
    const updated = pantryPlan();
    updated.ingredients = updated.ingredients.map(check => (check.name === 'tomato' ? { ...check, available: true, sufficient: true, status: 'ready' as const } : check));
    api.mealPlanPreflight.and.returnValue(of(updated));
    component.ionViewWillEnter();

    expect(component.ingredientChecks[2]).toBeTrue();                  // tomato is in the pantry now, so it is ticked
    expect(component.ingredientChecks[0]).toBeFalse();                 // the beans stay unticked: the cook chose that
    expect(component.prepRows.find(row => row.ingredient.name === 'tomato')?.chip?.label).toBe('In your pantry');
  });
});
