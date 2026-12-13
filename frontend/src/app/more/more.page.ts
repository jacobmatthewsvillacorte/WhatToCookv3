import { Component } from '@angular/core';
import { AuthService } from '../services/auth.service';
import { ApiService, FamilyInvitation } from '../services/api.service';
import { HouseholdContextService } from '../services/household-context.service';
import { apiErrorMessage } from '../shared/errors';

@Component({ selector: 'app-more', templateUrl: './more.page.html', styleUrls: ['./more.page.scss'], standalone: false })
export class MorePage {
  invitations: FamilyInvitation[] = [];
  message = '';
  loading = false;
  invitationsError = '';
  readonly accepting = new Set<number>();
  readonly declining = new Set<number>();

  constructor(public auth: AuthService, private api: ApiService, private householdContext: HouseholdContextService) {}

  ionViewWillEnter(): void {
    this.loadInvitations();
  }

  loadInvitations(): void {
    this.loading = true;
    this.invitationsError = '';
    this.api.invitations().subscribe({
      next: response => {
        this.invitations = response.invitations;
        this.loading = false;
      },
      error: () => {
        this.invitationsError = 'Could not load household invitations.';
        this.loading = false;
      },
    });
  }

  accept(invitation: FamilyInvitation): void {
    if (this.accepting.has(invitation.id) || this.declining.has(invitation.id)) return;
    this.accepting.add(invitation.id);
    this.api.acceptInvitation(invitation.id).subscribe({
      next: ({ family }) => {
        this.accepting.delete(invitation.id);
        this.householdContext.select(this.auth.user?.id, family);
        this.householdContext.refresh(this.auth.user?.id).subscribe({ error: () => undefined });
        this.invitations = this.invitations.filter(item => item.id !== invitation.id);
        this.message = `You joined ${family.name}. Your household pantry is ready.`;
      },
      error: error => { this.accepting.delete(invitation.id); this.message = apiErrorMessage(error, 'Could not accept this invitation.'); },
    });
  }

  decline(invitation: FamilyInvitation): void {
    if (this.accepting.has(invitation.id) || this.declining.has(invitation.id)) return;
    this.declining.add(invitation.id);
    this.api.declineInvitation(invitation.id).subscribe({
      next: response => {
        this.declining.delete(invitation.id);
        this.invitations = this.invitations.filter(item => item.id !== invitation.id);
        this.message = response.message;
      },
      error: error => {
        this.declining.delete(invitation.id);
        this.message = apiErrorMessage(error, 'Could not decline this invitation.');
      },
    });
  }
}
