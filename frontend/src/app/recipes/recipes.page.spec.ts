import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpClientTestingModule } from '@angular/common/http/testing';
import { FormsModule } from '@angular/forms';
import { IonicModule } from '@ionic/angular';
import { RouterTestingModule } from '@angular/router/testing';


import { RecipesPage } from './recipes.page';
import { of, Subject, throwError } from 'rxjs';
import { ApiService, Family } from '../services/api.service';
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


  describe('"Add to list" on a recipe card', () => {
    const recommendation = { recipe: { id: 31, name: 'Chicken Tinola' } } as never;
    const build = () => {
      const api = jasmine.createSpyObj<ApiService>('ApiService', ['searchRecipes', 'addMissingToList']);
      api.searchRecipes.and.returnValue(of({ data: [], current_page: 1, last_page: 1, total: 0 }));
      Object.defineProperty(api, 'hasToken', { value: true });
      const page = new RecipesPage(api, jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select']), { user: { id: 1 } } as AuthService, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']));
      return { api, page };
    };

    it('adds once, shows what the server did, and cannot be pressed again', () => {
      const { api, page } = build();
      api.addMissingToList.and.returnValue(of({ items: [], message: 'Added 2 missing items to your personal shopping list.' }));

      page.addMissingIngredientsToShoppingList(recommendation);
      page.addMissingIngredientsToShoppingList(recommendation);          // a second tap

      expect(api.addMissingToList).toHaveBeenCalledTimes(1);
      expect(page.addedToList.has(31)).toBeTrue();
      expect(page.message).toBe('Chicken Tinola: Added 2 missing items to your personal shopping list.');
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
      api.addMissingToList.and.returnValue(throwError(() => ({ status: 500 })));

      page.addMissingIngredientsToShoppingList(recommendation);

      expect(page.message).toBe('Could not update the shopping list.');
      expect(page.addedToList.has(31)).toBeFalse();
      expect(page.addingToListId).toBeUndefined();
    });
  });
});
