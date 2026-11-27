import { CommonModule } from '@angular/common';
import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { HealthScore } from '../../services/api.models';
import { gradeLabel } from '../meal-insights';

/**
 * Health grade pill: <app-health-badge [health]="item.health"></app-health-badge>
 * The letter is never colour-only: the label is always written next to it.
 */
@Component({
  selector: 'app-health-badge',
  standalone: true,
  imports: [CommonModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <!-- Real text, not aria-label on a span (screen readers ignore that): "Health grade A: Healthier choice". -->
    <span *ngIf="health" class="health-badge" [attr.data-grade]="health.grade">
      <span class="wtc-visually-hidden">Health grade {{ health.grade }}: </span><b aria-hidden="true">{{ health.grade }}</b><span>{{ label }}</span>
    </span>`,
  styles: [`
    :host { display: inline-flex; flex: none; }
    .health-badge { white-space: nowrap; display: inline-flex; align-items: center; gap: var(--wtc-space-2); padding: 3px 10px 3px 3px; border-radius: var(--wtc-radius-pill); font-size: var(--wtc-font-size-xs); font-weight: 650; line-height: 1.2; background: var(--wtc-color-neutral-soft); color: var(--wtc-color-text); }
    /* The letter circle uses the page surface colour, so it stays readable on light and dark grade colours. */
    b { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; font-size: 0.75rem; color: var(--wtc-color-surface); background: var(--wtc-color-text-muted); }
    [data-grade='A'], [data-grade='B'] { background: var(--wtc-color-success-soft); color: var(--wtc-color-success); }
    [data-grade='A'] b, [data-grade='B'] b { background: var(--wtc-color-success); }
    [data-grade='C'] { background: var(--wtc-color-info-soft); color: var(--wtc-color-info); }
    [data-grade='C'] b { background: var(--wtc-color-info); }
    [data-grade='D'], [data-grade='E'] { background: var(--wtc-color-warning-soft); color: var(--wtc-color-warning); }
    [data-grade='D'] b, [data-grade='E'] b { background: var(--wtc-color-warning); }
  `],
})
export class HealthBadgeComponent {
  @Input() health?: HealthScore;
  get label(): string { return this.health ? gradeLabel(this.health.grade) : ''; }
}
