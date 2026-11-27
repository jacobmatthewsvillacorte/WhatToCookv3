import { Subject } from 'rxjs';
import { ApiService, Family } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { MorePage } from './more.page';

describe('MorePage invitations', () => {
  it('sends one accept request even when Accept is tapped twice', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['acceptInvitation']);
    const pending = new Subject<{ family: Family }>();
    api.acceptInvitation.and.returnValue(pending);
    const page = new MorePage({ user: { id: 1 } } as AuthService, api, jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select', 'refresh']));
    const invitation = { id: 3, family_id: 7, status: 'pending' as const, family: { id: 7, name: 'Santos', owner_id: 2 } };

    page.accept(invitation);
    page.accept(invitation);

    expect(api.acceptInvitation).toHaveBeenCalledTimes(1);
    expect(page.accepting.has(3)).toBeTrue();
  });
});
