import { Component } from '@angular/core';
import { Router } from '@angular/router';
import { ApiService } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { apiErrorMessage } from '../shared/errors';

@Component({ selector: 'app-onboarding', templateUrl: './onboarding.page.html', styleUrls: ['./onboarding.page.scss'], standalone: false })
export class OnboardingPage {
  mode: 'create' | 'join' = 'create';
  householdName = '';
  joinCode = '';
  allergies = '';
  dietaryRestrictions = '';
  submitting = false;
  error = '';
  profileSaveFailed = false;
  constructor(private api: ApiService, private router: Router, private auth: AuthService, private householdContext: HouseholdContextService) {}
  createFamily(): void {
    if (this.profileSaveFailed) { this.completeSetup(); return; }
    if (!this.householdName.trim()) { this.error = 'Give your household a name first.'; return; }
    this.submitting = true; this.error = '';
    this.api.createFamily(this.householdName.trim()).subscribe({ next: family => { this.householdContext.select(this.auth.user?.id, family); this.completeSetup(); }, error: () => { this.error = 'Could not create your family account. Please try again.'; this.submitting = false; } });
  }
  joinFamily(): void {
    if (this.profileSaveFailed) { this.completeSetup(); return; }
    const code = this.joinCode.trim().toUpperCase();
    if (!/^[A-Z0-9]{8}$/.test(code)) { this.error = 'Enter the 8-character household invite code.'; return; }
    this.submitting = true; this.error = '';
    this.api.joinFamily(code).subscribe({ next: ({ family }) => { this.householdContext.select(this.auth.user?.id, family); this.completeSetup(); }, error: error => { this.error = apiErrorMessage(error, 'Could not join this household. Check the invite code.'); this.submitting = false; } });
  }
  chooseMode(mode: 'create' | 'join'): void { this.mode = mode; this.error = ''; }
  continueSolo(): void { this.completeSetup(); }
  retryProfileSave(): void { if (this.profileSaveFailed && !this.submitting) this.completeSetup(); }
  private completeSetup(): void {
    const split = (value: string) => value.split(',').map(item => item.trim()).filter(Boolean);
    this.submitting = true;
    this.error = '';
    this.api.updateProfile({ allergies: split(this.allergies), dietary_restrictions: split(this.dietaryRestrictions) }).subscribe({
      next: () => {
        this.profileSaveFailed = false;
        this.submitting = false;
        this.router.navigateByUrl('/tabs/dashboard', { replaceUrl: true });
      },
      error: error => {
        this.error = apiErrorMessage(error, 'Could not save your preferences. Please try again.');
        this.profileSaveFailed = true;
        this.submitting = false;
      },
    });
  }
}
