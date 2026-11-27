import { CommonModule } from '@angular/common';
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnChanges, OnDestroy, OnInit, Output, SimpleChanges } from '@angular/core';
import { IonicModule } from '@ionic/angular';

export type SkeletonShape = 'list' | 'cards' | 'stack' | 'plan' | 'detail';

/**
 * The one loading / error / empty block used by every page.
 *
 *   <app-state *ngIf="loading" kind="loading" skeleton="list" heading="Loading your pantry"></app-state>
 *   <app-state *ngIf="error" kind="error" heading="Pantry is unavailable"
 *              [message]="error" actionLabel="Try again" (action)="load()"></app-state>
 *
 * Loading follows NN/g's guidance: nothing for the first {@link delayMs} ms (fast loads must not
 * flash), then a skeleton shaped like the page for full-page content (`skeleton`), or a small
 * spinner for a single component. The heading stays available to screen readers.
 * Project extra buttons (for example a "Browse recipes" link) as content.
 * See docs/21-ui-design-system.md.
 */
@Component({
  selector: 'app-state',
  standalone: true,
  imports: [CommonModule, IonicModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ng-container *ngIf="kind === 'loading' && skeleton; else block">
      <!-- The live region starts empty; its text appears with the skeleton, so screen readers announce it. -->
      <div class="skeleton" [attr.data-shape]="skeleton" role="status" aria-live="polite" [class.is-visible]="visible">
        <span class="wtc-visually-hidden">{{ visible ? (spinnerLabel || heading || 'Loading') : '' }}</span>
        <ng-container [ngSwitch]="skeleton">
          <ng-container *ngSwitchCase="'cards'">
            <div class="sk sk-hero"></div><div class="sk sk-line w60"></div><div class="sk sk-line w40"></div>
            <div class="sk-row" *ngFor="let r of rows(3)"><div class="sk sk-thumb"></div><div class="sk-col"><div class="sk sk-line w70"></div><div class="sk sk-line w40"></div></div></div>
          </ng-container>
          <ng-container *ngSwitchCase="'stack'">
            <div class="sk-card" *ngFor="let r of rows(2)"><div class="sk sk-hero"></div><div class="sk sk-line w60"></div><div class="sk sk-line w40"></div></div>
          </ng-container>
          <ng-container *ngSwitchCase="'plan'">
            <div class="sk sk-line w50 center"></div>
            <div class="sk-days"><div class="sk sk-day" *ngFor="let d of rows(7)"></div></div>
            <div class="sk sk-block"></div>
          </ng-container>
          <ng-container *ngSwitchCase="'detail'">
            <div class="sk sk-hero"></div><div class="sk sk-line w70"></div><div class="sk sk-line w90"></div><div class="sk sk-line w50"></div><div class="sk sk-block"></div>
          </ng-container>
          <ng-container *ngSwitchDefault>
            <div class="sk-row card" *ngFor="let r of rows(5)"><div class="sk sk-avatar"></div><div class="sk-col"><div class="sk sk-line w50"></div><div class="sk sk-line w30"></div></div></div>
          </ng-container>
        </ng-container>
      </div>
    </ng-container>
    <ng-template #block>
      <section
        *ngIf="kind !== 'loading' || visible"
        class="wtc-state"
        [class.wtc-state--loading]="kind === 'loading'"
        [class.wtc-state--error]="kind === 'error'"
        [class.wtc-state--empty]="kind === 'empty'"
        [class.wtc-state--compact]="compact"
        [attr.role]="kind === 'error' ? 'alert' : 'status'"
        [attr.aria-live]="kind === 'loading' ? 'polite' : null"
      >
        <ion-spinner *ngIf="kind === 'loading'; else icon" [attr.aria-label]="spinnerLabel || heading"></ion-spinner>
        <ng-template #icon>
          <ion-icon *ngIf="iconName || kind === 'error'" class="wtc-state__icon" [name]="iconName || 'alert-circle-outline'" aria-hidden="true"></ion-icon>
        </ng-template>
        <h2 *ngIf="heading">{{ heading }}</h2>
        <p *ngIf="message">{{ message }}</p>
        <ion-button *ngIf="actionLabel" fill="outline" (click)="action.emit()">{{ actionLabel }}</ion-button>
        <ng-content></ng-content>
      </section>
    </ng-template>
  `,
  styles: [`
    .skeleton { display: grid; gap: var(--wtc-space-3); opacity: 0; transition: opacity .2s ease; }
    .skeleton.is-visible { opacity: 1; }
    .sk { border-radius: var(--wtc-radius-md); background: linear-gradient(90deg, var(--wtc-color-skeleton) 25%, var(--wtc-color-skeleton-highlight) 50%, var(--wtc-color-skeleton) 75%); background-size: 200% 100%; animation: sk-shimmer 1.4s ease-in-out infinite; }
    .sk-card { display: grid; gap: var(--wtc-space-2); padding-bottom: var(--wtc-space-3); }
    .sk-hero { height: 11rem; border-radius: var(--wtc-radius-xl); }
    .sk-block { height: 12rem; border-radius: var(--wtc-radius-lg); }
    .sk-line { height: .85rem; }
    .w30 { width: 30%; } .w40 { width: 40%; } .w50 { width: 50%; } .w60 { width: 60%; } .w70 { width: 70%; } .w90 { width: 90%; }
    .center { justify-self: center; }
    .sk-row { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: var(--wtc-space-3); }
    .sk-row.card { padding: var(--wtc-space-4); border: 1px solid var(--wtc-color-border); border-radius: var(--wtc-radius-lg); background: var(--wtc-color-surface); }
    .sk-col { display: grid; gap: var(--wtc-space-2); }
    .sk-thumb { width: 4.5rem; height: 4.5rem; }
    .sk-avatar { width: 2.75rem; height: 2.75rem; border-radius: var(--wtc-radius-md); }
    .sk-days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: var(--wtc-space-2); }
    .sk-day { height: 4.5rem; }
    @keyframes sk-shimmer { from { background-position: 100% 0; } to { background-position: -100% 0; } }
    @media (prefers-reduced-motion: reduce) { .sk { animation: none; } .skeleton { transition: none; } }
  `],
})
export class StateComponent implements OnInit, OnChanges, OnDestroy {
  @Input() kind: 'loading' | 'error' | 'empty' = 'empty';
  @Input() heading = '';
  @Input() message?: string | null;
  /** Ionicon name; defaults to an alert icon for errors and none otherwise. */
  @Input() iconName?: string;
  @Input() spinnerLabel?: string;
  @Input() actionLabel?: string;
  @Input() compact = false;
  /** Full-page loads: placeholder shapes of the page instead of a spinner card. */
  @Input() skeleton?: SkeletonShape;
  /** Loading shows nothing until this many ms have passed, so quick loads don't flash. */
  @Input() delayMs = 300;
  @Output() action = new EventEmitter<void>();

  /** Loading content becomes visible after the delay; error/empty are always visible. */
  visible = false;
  private timer?: ReturnType<typeof setTimeout>;

  constructor(private changes: ChangeDetectorRef) {}

  ngOnInit(): void { this.applyKind(); }

  /** Also handles an instance that switches into or out of loading after it was created. */
  ngOnChanges(changes: SimpleChanges): void {
    if (changes['kind'] && !changes['kind'].firstChange) this.applyKind();
  }

  ngOnDestroy(): void { if (this.timer) clearTimeout(this.timer); }

  private applyKind(): void {
    if (this.timer) { clearTimeout(this.timer); this.timer = undefined; }
    if (this.kind !== 'loading' || this.delayMs <= 0) { this.visible = true; return; }
    this.visible = false;
    this.timer = setTimeout(() => { this.visible = true; this.changes.markForCheck(); }, this.delayMs);
  }

  rows(count: number): number[] { return Array.from({ length: count }, (_, index) => index); }
}
