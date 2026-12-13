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

  it('sends one decline request and removes the invitation only after success', () => {
    const api = jasmine.createSpyObj<ApiService>('ApiService', ['acceptInvitation', 'declineInvitation']);
    const pending = new Subject<{ message: string }>();
    api.declineInvitation.and.returnValue(pending);
    const page = new MorePage({ user: { id: 1 } } as AuthService, api, jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select', 'refresh']));
    const invitation = { id: 4, family_id: 8, status: 'pending' as const, family: { id: 8, name: 'Santos', owner_id: 2 } };
    page.invitations = [invitation];

    page.decline(invitation);
    page.decline(invitation);

    expect(api.declineInvitation).toHaveBeenCalledOnceWith(4);
    expect(page.declining.has(4)).toBeTrue();
    expect(page.invitations).toEqual([invitation]);

    pending.next({ message: 'Invitation declined.' });

    expect(page.declining.has(4)).toBeFalse();
    expect(page.invitations).toEqual([]);
    expect(page.message).toBe('Invitation declined.');
  });
});
