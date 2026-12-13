import { throwError } from 'rxjs';
import { ApiService } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { ProfilePage } from './profile.page';

describe('ProfilePage save', () => {
  it('shows backend validation details and clears its saving state on failure', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['updateProfile']);
    api.updateProfile.and.returnValue(throwError(() => ({
      status: 422,
      error: { errors: { allergies: ['The allergies field may not contain duplicates.'] } },
    })));
    const page = new ProfilePage(api, {} as AuthService);

    page.save();

    expect(page.message).toBe('The allergies field may not contain duplicates.');
    expect(page.saving).toBeFalse();
  });
});
