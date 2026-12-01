import { CommonModule } from '@angular/common';
import { Component, ElementRef, OnDestroy, ViewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { IonicModule } from '@ionic/angular';
import { DESTINATIONS, Destination, filterDestinations } from './quick-nav';

/**
 * "Go to a page": one search box that jumps to Home, Pantry, Recipes, the meal planner, the shopping list,
 * Favorites, Profile or Settings. A button that looks like a search field opens a full-height sheet with a
 * focused search input and the matching pages; tapping one (or pressing Enter on the highlighted one) goes there.
 * Built as a combobox + listbox so screen readers announce the options and the highlighted one.
 */
@Component({
  selector: 'app-quick-nav',
  standalone: true,
  imports: [CommonModule, FormsModule, IonicModule],
  template: `
    <button type="button" class="quick-nav-trigger" (click)="open()" aria-haspopup="dialog">
      <ion-icon name="search-outline" aria-hidden="true"></ion-icon>
      <span>Go to a page… <small>Pantry, Shopping list, Settings</small></span>
    </button>

    <ion-modal [isOpen]="isOpen" (didPresent)="focusInput()" (didDismiss)="close()" aria-labelledby="quick-nav-title">
      <ng-template>
        <ion-content class="quick-nav-content">
          <div class="quick-nav-sheet">
            <div class="quick-nav-head">
              <h2 id="quick-nav-title">Go to a page</h2>
              <ion-button fill="clear" size="small" (click)="close()">Close</ion-button>
            </div>
            <input #search type="search" class="quick-nav-input" role="combobox" aria-label="Search pages" aria-autocomplete="list"
                   [attr.aria-expanded]="results.length > 0" aria-controls="quick-nav-list" [attr.aria-activedescendant]="results.length ? 'quick-nav-option-' + results[active].id : null"
                   placeholder="Type a page, like shop or pantry" autocomplete="off" autocapitalize="none" spellcheck="false"
                   [ngModel]="query" (ngModelChange)="onQuery($event)" (keydown)="onKey($event)">
            <p class="quick-nav-status" role="status" aria-live="polite">{{ statusText }}</p>

            <ul id="quick-nav-list" class="quick-nav-list" role="listbox" aria-label="Pages" *ngIf="results.length">
              <li *ngFor="let destination of results; let index = index" role="option" [id]="'quick-nav-option-' + destination.id" [attr.aria-selected]="index === active" [class.is-active]="index === active" (click)="go(destination)" (mousemove)="active = index">
                <ion-icon [name]="destination.icon" aria-hidden="true"></ion-icon>
                <span><strong>{{ destination.title }}</strong><small>{{ destination.description }}</small></span>
                <ion-icon name="chevron-forward" class="chevron" aria-hidden="true"></ion-icon>
              </li>
            </ul>
            <p class="quick-nav-empty" *ngIf="!results.length">No page matches “{{ query }}”. Try Pantry, Recipes, Shopping list, Profile or Settings.</p>
          </div>
        </ion-content>
      </ng-template>
    </ion-modal>
  `,
  styles: [`
    .quick-nav-trigger { display: flex; align-items: center; gap: var(--wtc-space-3); width: 100%; min-height: 2.75rem; padding: 0 var(--wtc-space-4); border: 1px solid var(--wtc-color-border-strong); border-radius: var(--wtc-radius-md); background: var(--wtc-color-surface); color: var(--wtc-color-text-muted); font: inherit; font-size: var(--wtc-font-size-base); text-align: left; cursor: pointer; }
    .quick-nav-trigger:focus-visible { outline: 2px solid transparent; box-shadow: var(--wtc-focus-ring); }
    .quick-nav-trigger small { display: none; margin-left: var(--wtc-space-1); font-size: var(--wtc-font-size-sm); }
    @media (min-width: 420px) { .quick-nav-trigger small { display: inline; } }
    .quick-nav-sheet { display: grid; gap: var(--wtc-space-3); padding: var(--wtc-space-4); }
    .quick-nav-head { display: flex; align-items: center; justify-content: space-between; }
    .quick-nav-head h2 { margin: 0; font-size: var(--wtc-font-size-xl); }
    .quick-nav-input { width: 100%; min-height: 2.75rem; padding: 0 var(--wtc-space-4); border: 1px solid var(--wtc-color-border-strong); border-radius: var(--wtc-radius-md); background: var(--wtc-color-surface); color: var(--wtc-color-text); font: inherit; font-size: var(--wtc-font-size-base); box-sizing: border-box; }
    .quick-nav-input:focus { outline: 2px solid transparent; box-shadow: var(--wtc-focus-ring); border-color: var(--wtc-color-primary); }
    .quick-nav-status, .quick-nav-empty { margin: 0; color: var(--wtc-color-text-muted); font-size: var(--wtc-font-size-sm); }
    .quick-nav-list { list-style: none; margin: 0; padding: 0; border-radius: var(--wtc-radius-lg); background: var(--wtc-color-surface); overflow: hidden; }
    .quick-nav-list li { color: var(--wtc-color-text); display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: var(--wtc-space-3); min-height: 3.5rem; padding: var(--wtc-space-2) var(--wtc-space-4); border-bottom: 1px solid var(--wtc-color-border); cursor: pointer; }
    .quick-nav-list li:last-child { border-bottom: 0; }
    .quick-nav-list li.is-active { background: var(--wtc-color-primary-soft); }
    .quick-nav-list ion-icon { font-size: 1.375rem; color: var(--wtc-color-text); }
    .quick-nav-list .chevron { font-size: 1rem; color: var(--wtc-color-text-muted); }
    .quick-nav-list strong { display: block; font-weight: 600; }
    .quick-nav-list small { color: var(--wtc-color-text-muted); font-size: var(--wtc-font-size-sm); }
  `],
})
export class QuickNavComponent implements OnDestroy {
  ngOnDestroy(): void { clearTimeout(this.fallbackTimer); }

  isOpen = false;
  query = '';
  results: Destination[] = DESTINATIONS;
  /** Index of the highlighted result (the one Enter will open). */
  active = 0;
  @ViewChild('search') private searchInput?: ElementRef<HTMLInputElement>;

  constructor(private router: Router) {}

  get statusText(): string {
    if (!this.results.length) return 'No pages found.';
    return this.query.trim() ? `${this.results.length} ${this.results.length === 1 ? 'page' : 'pages'} found.` : '';
  }

  /** Where to go once the sheet has finished closing (see go()). */
  private pendingPath?: string;
  private fallbackTimer?: ReturnType<typeof setTimeout>;

  open(): void { this.query = ''; this.results = filterDestinations(''); this.active = 0; this.pendingPath = undefined; this.isOpen = true; }

  /** Called when the sheet has fully closed (Close button, swipe down, or after picking a page). */
  close(): void {
    this.isOpen = false;
    this.navigatePending();
  }
  /** The sheet is on screen: put the cursor in the search box. */
  focusInput(): void { this.searchInput?.nativeElement.focus(); }

  onQuery(value: string): void {
    this.query = value ?? '';
    this.results = filterDestinations(this.query);
    this.active = 0;
  }

  /** Arrow keys move the highlight, Enter opens it, Escape closes (the modal also closes on Escape by itself). */
  onKey(event: KeyboardEvent): void {
    if (!this.results.length) return;
    if (event.key === 'ArrowDown') { event.preventDefault(); this.active = (this.active + 1) % this.results.length; }
    else if (event.key === 'ArrowUp') { event.preventDefault(); this.active = (this.active - 1 + this.results.length) % this.results.length; }
    else if (event.key === 'Enter' && !event.isComposing) { event.preventDefault(); this.go(this.results[this.active]); }
  }

  /**
   * Picking a page first lets the sheet close, and only then changes page. The sheet lives inside the current page;
   * changing page at the same moment hides that page, and a hidden page cannot finish the sheet's closing animation,
   * which left the sheet stuck on screen while the address bar had already changed.
   */
  go(destination: Destination): void {
    this.pendingPath = destination.path;
    this.isOpen = false;
    // Safety net: if the "closed" signal never arrives, still go there rather than leaving the person stuck.
    clearTimeout(this.fallbackTimer);
    this.fallbackTimer = setTimeout(() => this.navigatePending(), 800);
  }

  private navigatePending(): void {
    clearTimeout(this.fallbackTimer);
    const path = this.pendingPath;
    this.pendingPath = undefined;
    if (path) this.router.navigateByUrl(path);
  }
}
