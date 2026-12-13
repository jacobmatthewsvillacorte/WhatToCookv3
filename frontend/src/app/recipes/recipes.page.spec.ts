import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpClientTestingModule } from '@angular/common/http/testing';
import { FormsModule } from '@angular/forms';
import { IonicModule } from '@ionic/angular';
import { RouterTestingModule } from '@angular/router/testing';


import { RecipesPage } from './recipes.page';
import { of, Subject, throwError } from 'rxjs';
import { ApiService, Family, Recommendation } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { StateComponent } from '../shared/state/state.component';
import { HealthBadgeComponent } from '../shared/health-badge/health-badge.component';
import { CravingChipsComponent } from '../shared/craving-chips/craving-chips.component';

describe('RecipesPage', () => {
  let component: RecipesPage;
  let fixture: ComponentFixture<RecipesPage>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      declarations: [RecipesPage],
      imports: [StateComponent, HealthBadgeComponent, CravingChipsComponent, IonicModule.forRoot(), FormsModule, HttpClientTestingModule, RouterTestingModule]
    }).compileComponents();

    fixture = TestBed.createComponent(RecipesPage);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });

  it('keeps a personal recipe scope local instead of selecting global personal context', () => {
    const family: Family = { id: 9, name: 'Santos', owner_id: 1 };
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes']);
    api.searchRecipes.and.returnValue(of({ data: [], current_page: 1, last_page: 1, total: 0 }));
    Object.defineProperty(api, 'hasToken', { value: true });
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select']);
    const page = new RecipesPage(api, context, { user: { id: 1 } } as AuthService, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']));
    page.families = [family];
    page.cookingScope = 'personal';

    page.changeCookingScope();

    expect(context.select).not.toHaveBeenCalled();
    expect(api.searchRecipes).toHaveBeenCalledWith('', undefined, jasmine.objectContaining({ page: 1 }));
  });

  it('requests the next page when more recipes are available', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes']);
    api.searchRecipes.and.returnValue(of({ data: [], current_page: 2, last_page: 3, total: 30 }));
    const page = new RecipesPage(api, jasmine.createSpyObj('HouseholdContextService', ['refresh']), { user: { id: 1 } } as AuthService, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']));
    page.currentPage = 1; page.lastPage = 3;
    page.loadMore();
    expect(api.searchRecipes).toHaveBeenCalledWith('', undefined, jasmine.objectContaining({ page: 2 }));
  });

  it('re-enables Cook now when the page is shown again', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes']);
    Object.defineProperty(api, 'hasToken', { value: false });
    const page = new RecipesPage(api, jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']), { user: undefined } as unknown as AuthService, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']));
    page.startingRecipeId = 5;   // left over from a previous Cook now

    page.ionViewWillEnter();

    expect(page.startingRecipeId).toBeUndefined();
  });

  it('opens a recipe from the personal view with an explicit personal scope', () => {
    const router = jasmine.createSpyObj('Router', ['navigate']);
    const page = new RecipesPage(jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes']), jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select']), { user: { id: 1 } } as AuthService, router, jasmine.createSpyObj('AlertController', ['create']));

    page.showRecipeDetails({ recipe: { id: 3, name: 'Adobo' } } as never);

    expect(router.navigate).toHaveBeenCalledWith(['/recipes', 3], { queryParams: { personal: 1 } });
  });

  it('reports a favorites load failure without discarding known favorites and retries', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['favorites']);
    api.favorites.and.returnValue(throwError(() => ({ status: 422, error: { message: 'Favorites are unavailable.' } })));
    const page = new RecipesPage(api, {} as HouseholdContextService, {} as AuthService, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']));
    page.favorites = new Set([9]);

    page.retryFavorites();

    expect(page.favoritesError).toBe('Favorites are unavailable.');
    expect(page.favorites.has(9)).toBeTrue();
    expect(page.favoritesLoading).toBeFalse();

    api.favorites.and.returnValue(of([{ id: 9 } as never]));
    page.retryFavorites();

    expect(page.favoritesError).toBe('');
    expect(page.favorites.has(9)).toBeTrue();
  });

  describe('"Add to list" on a recipe card', () => {
    const recommendation = { recipe: { id: 31, name: 'Chicken Tinola' } } as never;
    const build = () => {
      const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes', 'addMissingToList', 'favorites']);
      api.searchRecipes.and.returnValue(of({ data: [], current_page: 1, last_page: 1, total: 0 }));
      api.favorites.and.returnValue(of([]));
      Object.defineProperty(api, 'hasToken', { value: true });
      const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select', 'refresh']);
      context.refresh.and.returnValue(of({ userId: 1, families: [], activeFamily: null }));
      Object.defineProperty(context, 'snapshot', { value: { activeFamily: null } });
      const router = jasmine.createSpyObj('Router', ['navigate']);
      const page = new RecipesPage(api, context, { user: { id: 1 } } as AuthService, router, jasmine.createSpyObj('AlertController', ['create']));
      return { api, context, page, router };
    };

    it('names the destination and only marks the recipe already listed when the backend reports no new additions', () => {
      const { api, context, page } = build();
      api.addMissingToList.and.returnValue(of({ items: [], message: 'Added missing items.', added: 2, already_on_list: 1 }));

      page.addMissingIngredientsToShoppingList(recommendation);

      expect(page.addedToList.has(31)).toBeFalse();
      expect(page.message).toContain('Added 2 missing ingredients');
      expect(page.message).toContain('your personal list');
    });

    it('marks existing entries and resets the status when the page is re-entered', () => {
      const { api, context, page } = build();
      api.addMissingToList.and.returnValue(of({ items: [], message: 'Already listed.', added: 0, already_on_list: 2 }));

      page.addMissingIngredientsToShoppingList(recommendation);

      expect(page.addedToList.has(31)).toBeTrue();
      expect(page.message).toContain('already on the list');

      page.ionViewWillEnter();

      expect(page.addedToList.has(31)).toBeFalse();
      expect(context.refresh).toHaveBeenCalled();
    });

    it('selects the recipe household before showing its list when the page scope differs', () => {
      const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes', 'addMissingToList']);
      api.searchRecipes.and.returnValue(of({ data: [], current_page: 1, last_page: 1, total: 0 }));
      api.addMissingToList.and.returnValue(of({ items: [], message: 'Added.', added: 1, already_on_list: 0 }));
      Object.defineProperty(api, 'hasToken', { value: true });
      const family: Family = { id: 9, name: 'Santos', owner_id: 1 };
      const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select', 'refresh']);
      Object.defineProperty(context, 'snapshot', { value: { activeFamily: null } });
      const router = jasmine.createSpyObj('Router', ['navigate']);
      const page = new RecipesPage(api, context, { user: { id: 1 } } as AuthService, router, jasmine.createSpyObj('AlertController', ['create']));
      page.families = [family];
      page.cookingScope = 9;
      page.changeCookingScope();

      page.addMissingIngredientsToShoppingList(recommendation);
      page.viewShoppingList();

      expect(page.message).toContain("Santos's shared list");
      expect(page.shoppingListAction?.family).toEqual(family);
      expect(context.select).toHaveBeenCalledWith(1, family);
      expect(router.navigate).toHaveBeenCalledWith(['/shopping-list']);
    });

    it('ignores a second tap while the first is still sending', () => {
      const { api, page } = build();
      const pending = new Subject<{ items: never[]; message: string }>();
      api.addMissingToList.and.returnValue(pending);

      page.addMissingIngredientsToShoppingList(recommendation);
      page.addMissingIngredientsToShoppingList(recommendation);

      expect(api.addMissingToList).toHaveBeenCalledTimes(1);
      expect(page.addingToListId).toBe(31);
      pending.next({ items: [], message: 'ok' });
      expect(page.addingToListId).toBeUndefined();
    });

    it('lets the cook try again after a failure and says so', () => {
      const { api, page } = build();
      api.addMissingToList.and.returnValue(throwError(() => ({ status: 422, error: { errors: { family_id: ['You cannot use this household.'] } } })));

      page.addMissingIngredientsToShoppingList(recommendation);

      expect(page.message).toBe('You cannot use this household.');
      expect(page.addedToList.has(31)).toBeFalse();
      expect(page.addingToListId).toBeUndefined();
    });
  });

  it("asks before cooking a dish that fails only the diabetic guideline, then cooks it with the confirmation", async () => {
    const warning = { status: 422, error: { code: "health_warning", errors: { recipe_id: ["It has rice, so it does not fit a diabetic or low-sugar profile."] } } };
    const alerts = jasmine.createSpyObj("AlertController", ["create"]);
    alerts.create.and.resolveTo({ present: () => Promise.resolve(), onDidDismiss: () => Promise.resolve({ role: "confirm" }) });
    const api = jasmine.createSpyObj<ApiService>("ApiService", ["createMealPlan"]);
    api.createMealPlan.and.returnValues(throwError(() => warning) as never, of({ id: 9 }) as never);
    const router = jasmine.createSpyObj("Router", ["navigate"]);
    const page = new RecipesPage(api, jasmine.createSpyObj("HouseholdContextService", ["refresh"]), { user: { id: 1 } } as AuthService, router, alerts);
    spyOn(page as never, "chooseServings").and.resolveTo(2 as never);
    const item: Recommendation = { recipe: { id: 5, name: "Rice dish" }, match_percentage: 50, available_ingredients: [], missing_ingredients: [] };

    await page.cookNow(item);
    await new Promise(resolve => setTimeout(resolve));

    expect(alerts.create).toHaveBeenCalledTimes(1);
    expect(api.createMealPlan.calls.argsFor(1)[0].acknowledge_health_warning).toBeTrue();
    expect(router.navigate).toHaveBeenCalledWith(["/cooking", 9]);
  });

  it("shows an allergy refusal as an error and never offers to override it", async () => {
    const alerts = jasmine.createSpyObj("AlertController", ["create"]);
    const api = jasmine.createSpyObj<ApiService>("ApiService", ["createMealPlan"]);
    api.createMealPlan.and.returnValue(throwError(() => ({ status: 422, error: { message: "x", errors: { recipe_id: ["This recipe has shrimp, which a diner here avoids."] } } })));
    const router = jasmine.createSpyObj("Router", ["navigate"]);
    const page = new RecipesPage(api, jasmine.createSpyObj("HouseholdContextService", ["refresh"]), { user: { id: 1 } } as AuthService, router, alerts);
    spyOn(page as never, "chooseServings").and.resolveTo(2 as never);
    const item: Recommendation = { recipe: { id: 5, name: "Shrimp rice" }, match_percentage: 50, available_ingredients: [], missing_ingredients: [] };

    await page.cookNow(item);
    await new Promise(resolve => setTimeout(resolve));

    expect(alerts.create).not.toHaveBeenCalled();
    expect(page.cookError?.message).toContain("shrimp");
  });
});
