import { ActivatedRoute, convertToParamMap, Router } from '@angular/router';
import { ToastController } from '@ionic/angular';
import { Observable, of, Subject } from 'rxjs';
import { ApiService, MealPlan, MealPlanPreflight } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService, HouseholdContextState } from '../services/household-context.service';
import { MealPlanPage } from './meal-plan.page';

describe('MealPlanPage date selection', () => {
  let component: MealPlanPage;

  beforeEach(() => {
    component = new MealPlanPage({} as never, {} as never, { user: { id: 1 } } as never, {} as never, {
      queryParamMap: of(convertToParamMap({})),
    } as never, {} as never);
    (component as any).periodStart = (component as any).startOfWeek(new Date());
    (component as any).setDays();
  });

  it('opens the first day for a week with no planned meals', () => {
    (component as any).selectUsefulDay();
    expect(component.dateOnly(component.selectedDay!)).toBe(component.dateOnly(component.days[0]));
  });

  it('opens the nearest upcoming planned day when today has no meal', () => {
    const upcoming = component.days.find(day => component.dateOnly(day) > component.dateOnly(new Date())) || component.days[6];
    component.plans = [planFor(component, upcoming)];

    (component as any).selectUsefulDay();

    expect(component.dateOnly(component.selectedDay!)).toBe(component.dateOnly(upcoming));
  });

  it('prefers today when a partially planned week includes a meal today', () => {
    const today = component.days.find(day => component.dateOnly(day) === component.dateOnly(new Date()));
    if (!today) { pending('Today is outside the local week.'); return; }
    component.plans = [planFor(component, component.days[6]), planFor(component, today, 2)];

    (component as any).selectUsefulDay();

    expect(component.dateOnly(component.selectedDay!)).toBe(component.dateOnly(today));
  });

  it('counts all meals in a fully generated week', () => {
    component.plans = component.days.reduce((plans: any[], day: Date) => plans.concat([planFor(component, day, 1, 'breakfast'), planFor(component, day, 2, 'lunch'), planFor(component, day, 3, 'dinner')]), []);
    expect(component.plannedMealCount).toBe(21);
    expect(component.allPlannedDays.length).toBe(7);
  });
});

function planFor(component: MealPlanPage, day: Date, id = 1, mealType = 'dinner'): any {
  return { id, recipe_id: id, planned_date: component.dateOnly(day), meal_type: mealType, servings: 1 };
}

describe('MealPlanPage request bounds', () => {
  let api: jasmine.SpyObj<ApiService>;
  let context: jasmine.SpyObj<HouseholdContextService>;
  let toastController: jasmine.SpyObj<ToastController>;
  let component: MealPlanPage;

  beforeEach(() => {
    api = jasmine.createSpyObj<ApiService>('ApiService', ['recommendations', 'mealPlans', 'mealPlanPreflight', 'createMealPlan']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.recommendations.and.returnValue(of({ recommendations: [] }));
    api.mealPlans.and.returnValue(of([]));
    api.mealPlanPreflight.and.callFake(planId => of({ can_cook_from_pantry: planId % 2 === 0 } as unknown as MealPlanPreflight));
    api.createMealPlan.and.returnValue(of({ id: 12, recipe_id: 9, planned_date: '2099-08-03', meal_type: 'dinner', servings: 2 } as MealPlan));
    context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    context.refresh.and.returnValue(of(personalContext()));
    toastController = jasmine.createSpyObj<ToastController>('ToastController', ['create']);
    toastController.create.and.resolveTo({ present: () => Promise.resolve() } as never);
    component = new MealPlanPage(
      api,
      context,
      { user: { id: 1 } } as AuthService,
      jasmine.createSpyObj<Router>('Router', ['navigate']),
      { queryParamMap: of(convertToParamMap({})) } as unknown as ActivatedRoute,
      toastController,
    );
  });

  it('loads only the visible week and preflights no more than its selected day', () => {
    const today = component.dateOnly(new Date());
    api.mealPlans.and.returnValue(of([
      meal(1, today, 'breakfast'),
      meal(2, today, 'lunch'),
      meal(3, today, 'dinner'),
      meal(4, '2001-01-01', 'dinner'),
      meal(5, '2099-01-01', 'dinner'),
    ]));

    component.load();

    const start = component.dateOnly((component as any).periodStart);
    const end = component.dateOnly((component as any).addDays((component as any).periodStart, 6));
    expect(api.mealPlans).toHaveBeenCalledWith(undefined, start, end);
    expect(api.mealPlanPreflight.calls.allArgs()).toEqual([[1], [2], [3]]);
  });

  it('keeps one same-week load in flight when lifecycle hooks fire twice', () => {
    const refresh = new Subject<HouseholdContextState>();
    context.refresh.and.returnValue(refresh);

    component.ionViewWillEnter();
    component.ionViewWillEnter();

    expect(context.refresh).toHaveBeenCalledTimes(1);
  });

  it('cancels an in-flight readiness request when the page is left', () => {
    const today = component.dateOnly(new Date());
    let cancelled = false;
    api.mealPlans.and.returnValue(of([meal(1, today, 'dinner')]));
    api.mealPlanPreflight.and.returnValue(new Observable(() => () => { cancelled = true; }));

    component.load();
    component.ionViewWillLeave();

    expect(cancelled).toBeTrue();
  });

  it('shows editor validation inside the editor, not behind it', () => {
    component.draft = { date: '2099-08-03', mealType: 'Dinner', recipeId: null, servings: 2, dinerIds: [], carbChoice: 'white_rice', includeCarb: true };
    component.message = '';

    component.save();

    expect(component.editorMessage).toBe('Choose a recipe before saving this meal.');
    expect(component.message).toBe('');
  });

  it('confirms a saved meal with a top-positioned toast rather than a page-top message', async () => {
    component.draft = { date: '2099-08-03', mealType: 'Dinner', recipeId: 9, servings: 2, dinerIds: [], carbChoice: 'white_rice', includeCarb: true };

    component.save();
    await Promise.resolve();

    expect(toastController.create).toHaveBeenCalledWith(jasmine.objectContaining({ message: 'Meal scheduled.', position: 'top' }));
    expect(component.message).toBe('');
  });

});

function personalContext(): HouseholdContextState {
  return { userId: 1, families: [], activeFamily: null };
}

function meal(id: number, plannedDate: string, mealType: string): MealPlan {
  return { id, recipe_id: id, planned_date: plannedDate, meal_type: mealType, servings: 1 };
}

describe("MealPlanPage several dishes in one meal", () => {
  let component: MealPlanPage;
  const dish = (id: number, order: number, extra: Partial<MealPlan> = {}): MealPlan => ({ id, recipe_id: id, planned_date: "2099-08-03", meal_type: "dinner", servings: 4, dish_order: order, ...extra } as MealPlan);

  beforeEach(() => {
    component = new MealPlanPage({} as never, {} as never, { user: { id: 1 } } as never, {} as never, { queryParamMap: of(convertToParamMap({})) } as never, {} as never);
  });

  it("lists a meal's dishes main first, counts a meal once, and counts every dish for the day", () => {
    const day = new Date("2099-08-03T12:00:00");
    component.plans = [dish(3, 3), dish(1, 1), dish(2, 2), dish(9, 1, { meal_type: "lunch" })];

    expect(component.plansFor(day, "Dinner").map(plan => plan.id)).toEqual([1, 2, 3]);
    expect(component.planFor(day, "Dinner")?.id).toBe(1);
    expect(component.plannedCount(day)).toBe(2);                              // dinner and lunch, not 4
    expect(component.plansForDay(day).length).toBe(4);
  });

  it("says how much to cook when a meal has several dishes", () => {
    expect(component.cookLabel(dish(1, 1, { cook_servings: 2.6 }), 2)).toBe("Cook about 2.6 servings (4 people)");
    expect(component.cookLabel(dish(1, 1, { cook_servings: 1 }), 3)).toBe("Cook about 1 serving (4 people)");
    expect(component.cookLabel(dish(1, 1, { cook_servings: 4 }), 1)).toBe("4 servings");           // single dish: as before
    expect(component.cookLabel(dish(1, 1, { cook_servings: 6, portion_share: 1.5 }), 1)).toBe("Cook about 6 servings (4 people)");   // a hand-set amount is always shown
    expect(component.cookLabel(dish(1, 1, { servings: 1 }), 1)).toBe("1 serving");
  });

  it("does not offer rice or the side dish when adding another dish, nor when editing a dish after the first", () => {
    component.plans = [dish(1, 1), dish(2, 2)];
    component.draft = { date: "2099-08-03", mealType: "Dinner", recipeId: null, servings: 4, dinerIds: [], carbChoice: "white_rice", includeCarb: true } as never;
    expect(component.draftIsExtra).toBeTrue();                                 // a new dish in an occupied slot

    (component.draft as never as { planId: number }).planId = 2;
    expect(component.draftIsExtra).toBeTrue();                                 // editing dish 2

    (component.draft as never as { planId: number }).planId = 1;
    expect(component.draftIsExtra).toBeFalse();                                // editing the main dish

    component.plans = [];
    (component.draft as never as { planId?: number }).planId = undefined;
    expect(component.draftIsExtra).toBeFalse();                                // an empty slot gets a normal first dish
  });
});
