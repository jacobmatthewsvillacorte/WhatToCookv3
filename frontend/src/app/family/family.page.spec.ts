import { of } from 'rxjs';
import { ApiService, Family, HouseholdProfile } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { FamilyPage } from './family.page';

describe('FamilyPage health picker', () => {
  let api: jasmine.SpyObj<ApiService>;
  let component: FamilyPage;
  const family = { id: 7, name: 'Santos', owner_id: 1 } as Family;

  beforeEach(() => {
    api = jasmine.createSpyObj<ApiService>('ApiService', ['updateHouseholdProfile', 'createHouseholdProfile', 'householdProfiles']);
    api.updateHouseholdProfile.and.returnValue(of({ household_profile: {} as HouseholdProfile }));
    api.createHouseholdProfile.and.returnValue(of({ household_profile: {} as HouseholdProfile }));
    api.householdProfiles.and.returnValue(of({ household_profiles: [] }));
    component = new FamilyPage(api, {} as HouseholdContextService, { user: { id: 1 } } as unknown as AuthService);
    component.selected = family;
  });

  describe('FamilyPage invitations', () => {
    it('shows the backend invitation status instead of claiming the member has joined', () => {
      const family = { id: 7, name: 'Santos', owner_id: 1 } as Family;
      const api = jasmine.createSpyObj<ApiService>('ApiService', ['addFamilyMember', 'householdProfiles']);
      api.addFamilyMember.and.returnValue(of({ invitation: { id: 3, family_id: 7, status: 'pending', family } as never, message: 'Invitation sent. The account must accept before joining.' }));
      api.householdProfiles.and.returnValue(of({ household_profiles: [] }));
      const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['invalidateFamilies', 'refresh']);
      context.refresh.and.returnValue(of({ userId: 1, families: [family], activeFamily: family }));
      const page = new FamilyPage(api, context, { user: { id: 1 } } as AuthService);
      page.selected = family;
      page.inviteEmail = 'member@example.test';

      page.invite();

      expect(page.message).toBe('Invitation sent. The account must accept before joining.');
      expect(context.invalidateFamilies).toHaveBeenCalled();
    });
  });

  it('reads the picker from health_conditions and keeps it out of the free-text field', () => {
    component.startProfile({ id: 3, family_id: 7, name: 'Lola', health_conditions: ['Asthma', 'diabetic'] } as HouseholdProfile);

    expect(component.diner.health_condition).toBe('diabetic');
    expect(component.diner.health_conditions).toBe('Asthma');
  });

  it('saves the picker inside health_conditions, with no separate health_condition field', () => {
    component.startProfile({ id: 3, family_id: 7, name: 'Lola', health_conditions: ['Asthma', 'diabetic'] } as HouseholdProfile);
    component.diner.health_condition = 'low_sugar';

    component.saveDiner();

    const payload = api.updateHouseholdProfile.calls.mostRecent().args[2] as Record<string, unknown>;
    expect(payload['health_conditions']).toEqual(['Asthma', 'low_sugar']);
    expect('health_condition' in payload).toBeFalse();
    expect(Object.keys(payload['visible_to_family'] as object)).not.toContain('health_condition');
  });

  it('choosing None removes the low-sugar entry', () => {
    component.startProfile({ id: 3, family_id: 7, name: 'Lola', health_conditions: ['low_sugar'] } as HouseholdProfile);
    component.diner.health_condition = 'none';

    component.saveDiner();

    expect((api.updateHouseholdProfile.calls.mostRecent().args[2] as Record<string, unknown>)['health_conditions']).toEqual([]);
  });

  it('leaves the selected household and resets the active household context', () => {
    const memberApi = jasmine.createSpyObj<ApiService>('ApiService', ['leaveFamily', 'families', 'householdProfiles']);
    memberApi.leaveFamily.and.returnValue(of({ message: 'You left the household. Shared pantry and shopping-list data remain with the household.' }));
    memberApi.families.and.returnValue(of([]));
    memberApi.householdProfiles.and.returnValue(of({ household_profiles: [] }));
    const context = jasmine.createSpyObj<HouseholdContextService>('HouseholdContextService', ['select', 'invalidateFamilies', 'refresh']);
    context.refresh.and.returnValue(of({ userId: 2, families: [], activeFamily: null }));
    const page = new FamilyPage(memberApi, context, { user: { id: 2 } } as AuthService);
    page.selected = { id: 9, name: 'Santos', owner_id: 1 } as Family;
    spyOn(window, 'confirm').and.returnValue(true);

    page.leaveHousehold();

    expect(memberApi.leaveFamily).toHaveBeenCalledWith(9);
    expect(context.select).toHaveBeenCalledWith(2, null);
    expect(context.invalidateFamilies).toHaveBeenCalled();
    expect(page.selected).toBeUndefined();
    expect(page.message).toContain('Shared pantry and shopping-list data remain');
  });
});
