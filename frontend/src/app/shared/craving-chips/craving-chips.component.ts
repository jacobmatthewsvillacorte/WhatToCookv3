import { CommonModule } from '@angular/common';
import { ChangeDetectionStrategy, Component, EventEmitter, Input, Output } from '@angular/core';
import { IonicModule } from '@ionic/angular';
import { Craving, CRAVINGS } from '../meal-insights';

/**
 * "What are you craving?" chip row (single choice, keyboard operable, horizontally scrollable).
 * <app-craving-chips [value]="craving" [counts]="counts" (valueChange)="setCraving($event)"></app-craving-chips>
 */
@Component({
  selector: 'app-craving-chips',
  standalone: true,
  imports: [CommonModule, IonicModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="cravings" role="group" [attr.aria-label]="label">
      <button type="button" *ngFor="let option of options" class="craving" [class.is-active]="option.key === value"
              [attr.aria-pressed]="option.key === value" (click)="valueChange.emit(option.key)">
        <ion-icon [name]="option.icon" aria-hidden="true"></ion-icon>{{ option.key === 'for_you' ? allLabel : option.label }}
        <span class="count" *ngIf="counts?.[option.key] !== undefined && option.key !== 'for_you' && option.key !== 'healthiest'">{{ counts?.[option.key] }}<span class="wtc-visually-hidden"> recipe{{ counts?.[option.key] === 1 ? '' : 's' }}</span></span>
      </button>
    </div>`,
  styles: [`
    /* min-width: 0 stops the scrolling row from widening a parent grid column (page overflow on phones). */
    :host { display: block; min-width: 0; margin-inline: calc(var(--wtc-page-gutter) * -1); }
    .cravings { display: flex; gap: var(--wtc-space-2); overflow-x: auto; padding: var(--wtc-space-1) var(--wtc-page-gutter) var(--wtc-space-2); scrollbar-width: none; scroll-padding-inline: var(--wtc-page-gutter); }
    .cravings::-webkit-scrollbar { display: none; }
    /* Tablet and wider: wrap instead of cutting a chip off at the content edge. */
    @media (min-width: 760px) { :host { margin-inline: 0; } .cravings { flex-wrap: wrap; overflow: visible; padding-inline: 0; } }
    .craving { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 6px; min-height: 44px; padding: 0 var(--wtc-space-4); border: 1px solid var(--wtc-color-border); border-radius: var(--wtc-radius-pill); background: var(--wtc-color-surface); color: var(--wtc-color-text); font: inherit; font-size: var(--wtc-font-size-sm); font-weight: 600; cursor: pointer; transition: background-color .15s ease, border-color .15s ease; }
    .craving ion-icon { font-size: 1.05rem; color: var(--wtc-color-primary); }
    .craving:focus-visible { outline: none; box-shadow: var(--wtc-focus-ring); }
    .craving.is-active { background: var(--wtc-color-primary); border-color: var(--wtc-color-primary); color: var(--ion-color-primary-contrast); }
    .craving.is-active ion-icon { color: inherit; }
    .count { min-width: 20px; padding: 0 6px; border-radius: var(--wtc-radius-pill); background: var(--wtc-color-neutral-soft); color: var(--wtc-color-text); font-size: var(--wtc-font-size-xs); text-align: center; }
    /* Inverted on the active chip (primary on its contrast colour) so the number stays ≥ 4.5:1 in both themes. */
    .is-active .count { background: var(--ion-color-primary-contrast); color: var(--wtc-color-primary-strong); }
    @media (prefers-reduced-motion: reduce) { .craving { transition: none; } }
  `],
})
export class CravingChipsComponent {
  @Input() value: Craving = 'for_you';
  @Input() counts?: Partial<Record<Craving, number>>;
  @Input() label = 'What are you craving?';
  /** Name of the "no craving" chip: Home ranks it ("For you"); Recipes lists everything A–Z. */
  @Input() allLabel = 'For you';
  @Output() valueChange = new EventEmitter<Craving>();
  readonly options = CRAVINGS;
}
