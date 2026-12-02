import { CommonModule } from '@angular/common';
import { Component, EventEmitter, Input, Output } from '@angular/core';
import { IonicModule } from '@ionic/angular';
import { SubstituteOption } from '../../services/api.models';
import { formatQuantity } from '../quantity';

let nextId = 0;

/**
 * "Swap ideas" for an ingredient you are missing: a small disclosure under the ingredient that opens a list of
 * substitutes. Each shows an approximate amount, a one-line tip, and "In your pantry" when you already have it
 * (those come first). The server has already removed swaps a diner avoids, so everything shown is safe to suggest.
 */
@Component({
  selector: 'app-swap-ideas',
  standalone: true,
  imports: [CommonModule, IonicModule],
  template: `
    <ng-container *ngIf="options.length">
      <button type="button" class="swap-toggle" (click)="open = !open" [attr.aria-expanded]="open" [attr.aria-controls]="panelId">
        <ion-icon name="swap-horizontal-outline" aria-hidden="true"></ion-icon>
        <span>Swap ideas ({{ options.length }})</span>
        <ion-icon [name]="open ? 'chevron-up-outline' : 'chevron-down-outline'" aria-hidden="true"></ion-icon>
      </button>
      <div class="swap-panel" [id]="panelId" *ngIf="open">
        <ul>
          <li *ngFor="let option of options">
            <div class="swap-head">
              <strong>{{ option.name }}</strong>
              <span class="swap-amount" *ngIf="amount(option) as text">about {{ text }}</span>
              <span class="wtc-status-chip wtc-status-chip--success swap-chip" *ngIf="option.in_pantry"><ion-icon name="checkmark-circle-outline" aria-hidden="true"></ion-icon>In your pantry</span>
            </div>
            <p>{{ option.note }}</p>
            <button *ngIf="selectable && chosen !== option.name" type="button" class="swap-use" (click)="choose.emit(option)" [attr.aria-label]="'Use ' + option.name + ' instead of the original'">Use this instead</button>
            <span *ngIf="selectable && chosen === option.name" class="swap-using"><ion-icon name="checkmark-circle" aria-hidden="true"></ion-icon>Using this swap
              <button type="button" class="swap-use" (click)="choose.emit(null)">Use the original</button></span>
          </li>
        </ul>
        <p class="swap-foot">Amounts are approximate. Taste and adjust.</p>
      </div>
    </ng-container>
  `,
  styles: [`
    :host { display: block; white-space: normal; }
    .swap-toggle { display: inline-flex; align-items: center; gap: var(--wtc-space-1, 4px); min-height: 44px; padding: 0 var(--wtc-space-1, 4px); margin: 0; border: 0; background: none; color: var(--ion-color-primary); font: inherit; font-weight: 600; cursor: pointer; }
    .swap-toggle:focus-visible { outline: 2px solid var(--ion-color-primary); outline-offset: -2px; border-radius: 6px; }
    .swap-panel { padding: var(--wtc-space-2, 8px) var(--wtc-space-3, 12px); border-radius: 12px; background: var(--ion-color-step-50, rgba(127, 127, 127, 0.1)); }
    ul { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--wtc-space-3, 12px); }
    .swap-panel, .swap-panel p, .swap-panel strong { color: var(--ion-text-color, #1d1d1f); }
    .swap-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--wtc-space-1, 4px) var(--wtc-space-2, 8px); }
    .swap-panel .swap-amount { color: var(--ion-color-step-550, #5a5a5a); }
    .swap-chip { height: auto; min-height: 1.5rem; padding: 0.125rem var(--wtc-space-2, 8px); line-height: 1.3; }
    p { margin: var(--wtc-space-1, 4px) 0 0; white-space: normal; line-height: 1.4; font-size: 0.95em; }
    .swap-use { min-height: 44px; margin: 0 var(--wtc-space-2, 8px) 0 0; padding: 0; border: 0; background: none; color: var(--ion-color-primary); font: inherit; font-weight: 600; text-decoration: underline; cursor: pointer; }
    .swap-use:focus-visible { outline: 2px solid var(--ion-color-primary); outline-offset: -2px; border-radius: 6px; }
    .swap-using { display: flex; flex-wrap: wrap; align-items: center; gap: var(--wtc-space-1, 4px) var(--wtc-space-2, 8px); font-weight: 600; color: var(--ion-text-color, #1d1d1f); }
    .swap-panel .swap-foot { font-size: 0.85em; color: var(--ion-color-step-550, #5a5a5a); margin-top: var(--wtc-space-3, 12px); }
  `],
})
export class SwapIdeasComponent {
  @Input() options: SubstituteOption[] = [];
  /** Show "Use this instead" buttons (only where choosing a swap does something, such as the shopping checklist). */
  @Input() selectable = false;
  /** The name of the swap currently chosen for this ingredient, if any. */
  @Input() chosen: string | null = null;
  /** The swap the cook picked, or null for "use the original". */
  @Output() choose = new EventEmitter<SubstituteOption | null>();
  open = false;
  readonly panelId = `swap-panel-${nextId++}`;

  /** "1/2 cup" from the approximate amount; empty when there is no simple ratio (the tip explains it). */
  amount(option: SubstituteOption): string {
    if (option.amount === null || option.amount === undefined || option.amount <= 0) return '';
    const amount = formatQuantity(option.amount);
    if (amount === '0') return ''; // too small to say
    return `${amount}${option.unit ? ' ' + option.unit : ''}`;
  }
}
