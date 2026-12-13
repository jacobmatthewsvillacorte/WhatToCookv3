import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpClientTestingModule } from '@angular/common/http/testing';
import { IonicModule } from '@ionic/angular';
import { FormsModule } from '@angular/forms';


import { DashboardPage } from './dashboard.page';
import { of, Subject, throwError } from 'rxjs';
import { NavigationEnd } from '@angular/router';
import { ApiService, Family } from '../services/api.service';
import { HouseholdContextService } from '../services/household-context.service';
import { AuthService } from '../services/auth.service';
import { StateComponent } from '../shared/state/state.component';
import { setFlashMessage, takeFlashMessage } from '../shared/flash-message';
import { HealthBadgeComponent } from '../shared/health-badge/health-badge.component';
import { CravingChipsComponent } from '../shared/craving-chips/craving-chips.component';
import { QuickNavComponent } from '../shared/quick-nav/quick-nav.component';
import { Recommendation } from '../services/api.service';

describe('DashboardPage', () => {
  let component: DashboardPage;
  let fixture: ComponentFixture<DashboardPage>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      declarations: [DashboardPage],
      imports: [StateComponent, HealthBadgeComponent, CravingChipsComponent, QuickNavComponent, IonicModule.forRoot(), FormsModule, HttpClientTestingModule]
    }).compileComponents();

    fixture = TestBed.createComponent(DashboardPage);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });

  it('loads personal stock alongside every authorized household inventory', () => {
    const family: Family = { id: 7, name: 'Santos', owner_id: 1 };
    const secondFamily: Family = { id: 8, name: 'Reyes', owner_id: 2 };
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['pantry', 'recommendations']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.pantry.and.returnValue(of([{ id: 1, name: 'Salt' }, { id: 2, name: 'Rice', family_id: 7 }, { id: 3, name: 'Eggs', family_id: 8 }]));
    api.recommendations.and.returnValue(of({ recommendations: [] }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    context.refresh.and.returnValue(of({ userId: 1, families: [family, secondFamily], activeFamily: family }));
    const page = new DashboardPage(api, context, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']), { user: { id: 1 } } as AuthService);

    page.loadDashboardData();

    expect(api.pantry).toHaveBeenCalledWith();
    expect(page.personalItems.map(item => item.name)).toEqual(['Salt']);
    expect(page.householdItems.map(item => item.name)).toEqual(['Rice', 'Eggs']);
    expect(page.families.map(item => item.name)).toEqual(['Santos', 'Reyes']);
    expect(page.sharedItems(family.id).map(item => item.name)).toEqual(['Rice']);
    expect(page.sharedItems(secondFamily.id).map(item => item.name)).toEqual(['Eggs']);
  });

  it('ranks ideas by craving, counts each craving, and keeps the craving across a refresh', () => {
    const rec = (id: number, name: string, match: number, score: number, tags: Recommendation['tags']): Recommendation => ({
      recipe: { id, name }, match_percentage: match, available_ingredients: [], missing_ingredients: [], health: { grade: 'B', score, reasons: [] }, tags,
    });
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['pantry', 'recommendations']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.pantry.and.returnValue(of([]));
    api.recommendations.and.returnValue(of({
      recommendations: [rec(1, 'Adobo', 100, 23, ['comfort']), rec(2, 'Chopsuey', 60, 83, ['quick', 'use_it_up'])],
      expiring_items: [{ name: 'cabbage', expiry_date: '2026-11-29', days_left: 1 }],
    }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    context.refresh.and.returnValue(of({ userId: 1, families: [], activeFamily: null }));
    const page = new DashboardPage(api, context, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']), { user: { id: 1 } } as AuthService);

    page.loadDashboardData();
    // For you = half pantry match, half health: Chopsuey 71.5 beats Adobo 61.5 despite Adobo's full pantry.
    expect(page.topPick?.recipe.name).toBe('Chopsuey');
    page.setCraving('healthiest');
    expect(page.ideas.map(item => item.recipe.name)).toEqual(['Chopsuey', 'Adobo']);
    page.setCraving('use_it_up');
    expect(page.ideas.map(item => item.recipe.name)).toEqual(['Chopsuey']);
    expect(page.cravingCounts).toEqual(jasmine.objectContaining({ use_it_up: 1, comfort: 1, quick: 1, light: 0 }));
    expect(page.expiringItems.length).toBe(1);

    page.loadDashboardData();
    expect(page.craving).toBe('use_it_up');
    expect(page.ideas.length).toBe(1);
  });

  it('opens one servings prompt for a quick double tap on Cook now, so only one meal is created', async () => {
    const alerts = jasmine.createSpyObj('AlertController', ['create']);
    let dismiss!: () => void;
    const alert = { present: () => Promise.resolve(), onDidDismiss: () => new Promise<void>(resolve => dismiss = resolve) };
    alerts.create.and.returnValue(Promise.resolve(alert));
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['createMealPlan']);
    const page = new DashboardPage(api, jasmine.createSpyObj('HouseholdContextService', ['refresh']), jasmine.createSpyObj('Router', ['navigate']), alerts, { user: { id: 1 } } as AuthService);
    const item: Recommendation = { recipe: { id: 5, name: 'Tinola' }, match_percentage: 50, available_ingredients: [], missing_ingredients: [] };
    const tap = () => page.cookRecommendation(new Event('click'), item);

    const first = tap();
    await tap();
    await Promise.resolve();
    dismiss();
    await first;

    expect(alerts.create).toHaveBeenCalledTimes(1);
    expect(api.createMealPlan).not.toHaveBeenCalled(); // prompt dismissed without a value
    // After cancelling, Cook now works again.
    const again = tap();
    await Promise.resolve(); await Promise.resolve();
    expect(alerts.create).toHaveBeenCalledTimes(2);
    dismiss();
    await again;
  });

  it('shows the confirmation handed over by the cooking screen (via the one-shot flash message)', () => {
    takeFlashMessage(); // clear anything left pending by other specs
    setFlashMessage('Meal marked as cooked; pantry stock was not changed.');
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['pantry', 'recommendations']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.pantry.and.returnValue(of([]));
    api.recommendations.and.returnValue(of({ recommendations: [] }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    context.refresh.and.returnValue(of({ userId: 1, families: [], activeFamily: null }));
    const router = jasmine.createSpyObj('Router', ['navigate', 'getCurrentNavigation']);
    router.getCurrentNavigation.and.returnValue(null);
    const page = new DashboardPage(api, context, router, jasmine.createSpyObj('AlertController', ['create']), { user: { id: 1 } } as AuthService);

    page.ionViewWillEnter();

    expect(page.notice).toBe('Meal marked as cooked; pantry stock was not changed.');
    page.ionViewWillLeave(); // leaving Home clears it: shown once, not forever
    expect(page.notice).toBe('');
    router.getCurrentNavigation.and.returnValue(null);
    page.ionViewWillEnter(); // a later visit with nothing pending
    expect(page.notice).toBe('');
  });

  it('shows the cooking confirmation when you come back to Home even though ionViewWillEnter does not fire', () => {
    takeFlashMessage();
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['pantry', 'recommendations']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.pantry.and.returnValue(of([]));
    api.recommendations.and.returnValue(of({ recommendations: [] }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh']);
    context.refresh.and.returnValue(of({ userId: 1, families: [], activeFamily: null }));
    const events = new Subject<unknown>();
    const router = { navigate: jasmine.createSpy('navigate'), getCurrentNavigation: () => null, events };
    const page = new DashboardPage(api, context, router as never, jasmine.createSpyObj('AlertController', ['create']), { user: { id: 1 } } as AuthService);
    page.loadDashboardData(); // Home was loaded before the user left for cook mode

    setFlashMessage('Meal cooked and pantry stock updated.');
    events.next(new NavigationEnd(5, '/tabs/dashboard', '/tabs/dashboard'));

    expect(page.notice).toBe('Meal cooked and pantry stock updated.');
    expect(api.pantry).toHaveBeenCalledTimes(2); // and it refreshed quietly
    page.ngOnDestroy();
  });

  it('switches the recommendation scope without combining pantry boundaries', () => {
    const family: Family = { id: 7, name: 'Santos', owner_id: 1 };
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['pantry', 'recommendations']);
    Object.defineProperty(api, 'hasToken', { value: true });
    api.pantry.and.returnValue(of([{ id: 1, name: 'Salt' }, { id: 2, name: 'Rice', family_id: 7 }]));
    api.recommendations.and.returnValue(of({ recommendations: [] }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['refresh', 'select']);
    context.refresh.and.returnValues(
      of({ userId: 1, families: [family], activeFamily: family }),
      of({ userId: 1, families: [family], activeFamily: null }),
    );
    const page = new DashboardPage(api, context, jasmine.createSpyObj('Router', ['navigate']), jasmine.createSpyObj('AlertController', ['create']), { user: { id: 1 } } as AuthService);

    page.loadDashboardData();
    page.householdScope = 'personal';
    page.changeHousehold();

    expect(context.select).toHaveBeenCalledWith(1, null);
    expect(page.personalItems.map(item => item.name)).toEqual(['Salt']);
    expect(page.householdItems.map(item => item.name)).toEqual(['Rice']);
  });

  it("asks before cooking a dish that fails only the diabetic guideline, then cooks it with the confirmation", async () => {
    const warning = { status: 422, error: { code: "health_warning", errors: { recipe_id: ["It has rice, so it does not fit a diabetic or low-sugar profile."] } } };
    const alerts = jasmine.createSpyObj("AlertController", ["create"]);
    alerts.create.and.resolveTo({ present: () => Promise.resolve(), onDidDismiss: () => Promise.resolve({ role: "confirm" }) });
    const api = jasmine.createSpyObj<ApiService>("ApiService", ["createMealPlan"]);
    api.createMealPlan.and.returnValues(throwError(() => warning) as never, of({ id: 9 }) as never);
    const router = jasmine.createSpyObj("Router", ["navigate"]);
    const page = new DashboardPage(api, jasmine.createSpyObj("HouseholdContextService", ["refresh"]), router, alerts, { user: { id: 1 } } as AuthService);
    spyOn(page as never, "chooseServings").and.resolveTo(2 as never);
    const item: Recommendation = { recipe: { id: 5, name: "Rice dish" }, match_percentage: 50, available_ingredients: [], missing_ingredients: [] };

    await page.cookRecommendation(new Event("click"), item);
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
    const page = new DashboardPage(api, jasmine.createSpyObj("HouseholdContextService", ["refresh"]), router, alerts, { user: { id: 1 } } as AuthService);
    spyOn(page as never, "chooseServings").and.resolveTo(2 as never);
    const item: Recommendation = { recipe: { id: 5, name: "Shrimp rice" }, match_percentage: 50, available_ingredients: [], missing_ingredients: [] };

    await page.cookRecommendation(new Event("click"), item);
    await new Promise(resolve => setTimeout(resolve));

    expect(alerts.create).not.toHaveBeenCalled();
    expect(page.cookError?.message).toContain("shrimp");
  });
});
