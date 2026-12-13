import { of, throwError } from 'rxjs';
import { ApiService, Profile } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { OnboardingPage } from './onboarding.page';

describe('OnboardingPage profile save', () => {
  const savedProfile: Profile = { health_conditions: [], allergies: [], dietary_restrictions: [], likes: [], dislikes: [], visible_to_family: {} };

  it('keeps onboarding open and shows the backend validation error when preferences fail to save', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['updateProfile']);
    api.updateProfile.and.returnValue(throwError(() => ({
      status: 422,
      error: { errors: { allergies: ['The allergies field is invalid.'] } },
    })));
    const router = jasmine.createSpyObj('Router', ['navigateByUrl']);
    const page = new OnboardingPage(api, router, { user: { id: 1 } } as AuthService, jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select']));

    page.allergies = 'peanuts';
    page.continueSolo();

    expect(page.error).toBe('The allergies field is invalid.');
    expect(page.submitting).toBeFalse();
    expect(page.profileSaveFailed).toBeTrue();
    expect(router.navigateByUrl).not.toHaveBeenCalled();
  });

  it('retries the profile save instead of creating the household a second time', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['updateProfile', 'createFamily']);
    api.updateProfile.and.returnValues(
      throwError(() => ({ status: 422, error: { message: 'Save failed.' } })),
      of(savedProfile),
    );
    const router = jasmine.createSpyObj('Router', ['navigateByUrl']);
    const page = new OnboardingPage(api, router, { user: { id: 1 } } as AuthService, {} as HouseholdContextService);

    page.continueSolo();
    page.createFamily();

    expect(api.updateProfile).toHaveBeenCalledTimes(2);
    expect(api.createFamily).not.toHaveBeenCalled();
    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/tabs/dashboard', { replaceUrl: true });
  });

  it('navigates only after the profile save succeeds', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['updateProfile']);
    api.updateProfile.and.returnValue(of(savedProfile));
    const router = jasmine.createSpyObj('Router', ['navigateByUrl']);
    const page = new OnboardingPage(api, router, { user: { id: 1 } } as AuthService, {} as HouseholdContextService);

    page.continueSolo();

    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/tabs/dashboard', { replaceUrl: true });
  });
});
