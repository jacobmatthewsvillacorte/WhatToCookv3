import { Component } from '@angular/core';
import { forkJoin, Subscription } from 'rxjs';
import { finalize, switchMap } from 'rxjs/operators';
import { ApiService, ConfirmedPurchase, Family, ShoppingListItem } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { PANTRY_COMMON_UNITS } from '../shared/pantry-units';
import { ExportLine, ExportService } from '../services/export.service';
import { localDateString } from '../shared/dates';
import { PdfDocument, PdfLine, PdfSection } from '../shared/pdf/simple-pdf';
import { apiErrorMessage } from '../shared/errors';
import { ToastController } from '@ionic/angular';

@Component({ selector: 'app-shopping-list', templateUrl: './shopping-list.page.html', styleUrls: ['./shopping-list.page.scss'], standalone: false })
export class ShoppingListPage {
  items: ShoppingListItem[] = [];
  household?: Family;
  name = '';
  quantity = '1';
  unit = '';
  readonly commonUnits: readonly string[] = PANTRY_COMMON_UNITS;
  message = '';
  loading = false;
  loadError = '';
  markingAll = false;
  deletingBought = false;
  confirmDeleteBought = false;
  deletingAll = false;
  confirmMarkAll = false;
  confirmDeleteAll = false;
  purchaseItem?: ShoppingListItem;
  purchase: ConfirmedPurchase = this.emptyPurchase();
  confirmingPurchase = false;
  purchaseError = '';
  private loadSubscription?: Subscription;
  private loadAttempt = 0;
  readonly markAllAlertButtons = [
    { text: 'Cancel', role: 'cancel' },
    { text: 'Mark all bought', role: 'confirm', handler: () => this.markAllBought() },
  ];
  readonly deleteBoughtAlertButtons = [
    { text: 'Cancel', role: 'cancel' },
    { text: 'Delete bought items', role: 'destructive', handler: () => this.deleteBoughtItems() },
  ];
  readonly deleteAllAlertButtons = [
    { text: 'Cancel', role: 'cancel' },
    { text: 'Clear list', role: 'destructive', handler: () => this.deleteAllItems() },
  ];

  constructor(private api: ApiService, private auth: AuthService, private context: HouseholdContextService, private exports: ExportService, private toastController: ToastController) {}

  ionViewWillEnter(): void { this.load(); }
  ionViewWillLeave(): void { this.cancelLoad(); }

  get remainingItems(): ShoppingListItem[] { return this.items.filter(item => !item.is_purchased); }
  get purchasedItems(): ShoppingListItem[] { return this.items.filter(item => item.is_purchased); }

  load(): void {
    const id = this.auth.user?.id;
    if (!id) return;
    this.cancelLoad();
    const attempt = ++this.loadAttempt;
    this.loading = true;
    this.loadError = '';
    this.loadSubscription = this.context.refresh(id).pipe(
      switchMap(context => {
        this.household = context.activeFamily || undefined;
        return this.api.shoppingList();
      }),
      finalize(() => {
        if (this.loadAttempt === attempt) this.loading = false;
      }),
    ).subscribe({
      next: items => {
        if (this.loadAttempt !== attempt) return;
        this.items = this.household
          ? items.filter(item => item.family_id === this.household?.id)
          : items.filter(item => !item.family_id);
      },
      error: error => {
        if (this.loadAttempt !== attempt) return;
        this.loadError = error?.status === 429
          ? 'The service is temporarily busy. Please wait a moment, then try again.'
          : 'Could not load the shopping list. Check your connection and try again.';
      },
    });
  }

  private cancelLoad(): void {
    this.loadSubscription?.unsubscribe();
    this.loadSubscription = undefined;
  }

  /** Blocks a double tap from adding the same item twice. */
  adding = false;

  add(): void {
    if (this.adding) return;
    if (!this.name.trim()) { this.message = 'Enter an ingredient name to add.'; return; }
    if (!Number.isFinite(Number(this.quantity)) || Number(this.quantity) <= 0) { this.message = 'Enter a quantity greater than zero.'; return; }
    this.adding = true;
    this.message = '';
    this.api.addShoppingItem({ ingredient_name: this.name.trim(), quantity: this.quantity || null, unit: this.unit || null, is_purchased: false, family_id: this.household?.id || null }).subscribe({
      next: item => {
        this.adding = false;
        this.name = '';
        this.quantity = '1';
        this.unit = '';
        const existingIndex = this.items.findIndex(current => current.id === item.id);
        if (existingIndex >= 0) this.items = this.items.map((current, index) => index === existingIndex ? item : current);
        else this.items = [...this.items, item];
      },
      error: error => { this.adding = false; this.message = apiErrorMessage(error, 'Could not add the item.'); },
    });
  }

  toggle(item: ShoppingListItem): void {
    this.api.updateShoppingItem(item.id, { is_purchased: !item.is_purchased }).subscribe({
      next: updated => item.is_purchased = updated.is_purchased,
      // Replace the row so its checkbox re-renders to the saved state instead of staying ticked.
      error: () => { this.items = this.items.map(current => current.id === item.id ? { ...item } : current); this.message = 'Could not update the item.'; },
    });
  }

  // ---- Edit an item (name, amount, unit) in a bottom sheet ----
  editItem?: ShoppingListItem;
  edit = { name: '', quantity: '', unit: '' };
  savingEdit = false;
  editError = '';

  beginEdit(item: ShoppingListItem): void {
    this.purchaseItem = undefined;
    this.editItem = item;
    this.edit = { name: item.ingredient_name, quantity: item.quantity ?? '', unit: this.pantryUnit(item.unit) };
    this.editError = '';
  }

  cancelEdit(): void {
    if (this.savingEdit) return;
    this.editItem = undefined;
    this.editError = '';
  }

  saveEdit(): void {
    const item = this.editItem;
    if (!item || this.savingEdit) return;
    const name = this.edit.name.trim(), quantity = this.edit.quantity.trim(), unit = this.edit.unit.trim();
    if (!name) { this.editError = 'Enter an ingredient name.'; return; }
    if (quantity !== '' && (!Number.isFinite(Number(quantity)) || Number(quantity) <= 0)) { this.editError = 'The amount must be more than zero, or leave it empty.'; return; }
    this.savingEdit = true;
    this.editError = '';
    this.api.updateShoppingItem(item.id, { ingredient_name: name, quantity: quantity || null, unit: unit || null }).subscribe({
      next: updated => {
        this.savingEdit = false;
        this.items = this.items.map(current => current.id === item.id ? { ...current, ...updated } : current);
        this.message = `${updated.ingredient_name} updated.`;
        this.editItem = undefined;
      },
      error: error => { this.savingEdit = false; this.editError = apiErrorMessage(error, 'Could not save the changes. Please try again.'); },
    });
  }

  beginPurchase(item: ShoppingListItem): void {
    this.editItem = undefined;
    this.purchaseItem = item;
    this.purchase = {
      ...this.emptyPurchase(),
      name: item.ingredient_name,
      quantity: item.purchase_quantity || item.quantity || '1',
      unit: this.pantryUnit(item.purchase_unit || item.unit),
    };
    this.purchaseError = '';
  }

  confirmPurchase(): void {
    if (!this.purchaseItem || this.confirmingPurchase) return;
    const reason = this.purchaseValidationReason;
    if (reason) {
      this.purchaseError = reason;
      return;
    }
    this.purchaseError = '';
    this.confirmingPurchase = true;
    this.api.confirmShoppingPurchase(this.purchaseItem.id, this.purchase).subscribe({
      next: result => {
        this.items = this.items.map(item => item.id === result.shopping_item.id ? result.shopping_item : item);
        const quantity = `${this.purchase.quantity} ${this.purchase.unit}`.trim();
        void this.showPurchaseToast(`Added ${quantity} ${result.pantry_item.name} to your pantry.`);
        this.purchaseItem = undefined;
        this.confirmingPurchase = false;
      },
      error: error => {
        this.confirmingPurchase = false;
        this.purchaseError = apiErrorMessage(error, 'Could not confirm this purchase.');
      },
    });
  }

  get purchaseValidationReason(): string {
    const quantity = Number(this.purchase.quantity);
    if (!Number.isFinite(quantity) || quantity <= 0) return 'Enter a quantity greater than zero.';
    if (!this.pantryUnit(this.purchase.unit)) return 'Choose a unit from the list.';
    return '';
  }

  adjustQuantity(change: number): void { this.quantity = this.steppedQuantity(this.quantity, change); }
  adjustEditQuantity(change: number): void { this.edit.quantity = this.steppedQuantity(this.edit.quantity, change); }
  adjustPurchaseQuantity(change: number): void { this.purchase.quantity = this.steppedQuantity(this.purchase.quantity, change); }

  cancelPurchase(): void {
    if (this.confirmingPurchase) return;
    this.purchaseItem = undefined;
    this.purchaseError = '';
  }

  markAllBought(): void {
    const remaining = this.remainingItems;
    this.confirmMarkAll = false;
    if (!remaining.length) return;
    this.markingAll = true;
    forkJoin(remaining.map(item => this.api.updateShoppingItem(item.id, { is_purchased: true }))).subscribe({
      next: () => { this.markingAll = false; this.items = this.items.map(item => ({ ...item, is_purchased: item.is_purchased || remaining.some(selected => selected.id === item.id) })); },
      // Some of the requests may already have gone through, so look at the list again instead of guessing.
      error: () => { this.markingAll = false; this.message = 'Could not mark all items as bought. Some may have been marked, so the list was refreshed.'; this.load(); },
    });
  }

  deleteBoughtItems(): void {
    this.confirmDeleteBought = false;
    if (!this.purchasedItems.length || this.deletingBought) return;
    this.deletingBought = true;
    this.api.deletePurchasedShoppingItems(this.household?.id).subscribe({
      next: result => {
        this.deletingBought = false;
        this.items = this.items.filter(item => !item.is_purchased);
        this.message = result.message;
      },
      error: error => {
        this.deletingBought = false;
        this.message = apiErrorMessage(error, 'Could not delete bought items. Please try again.');
      },
    });
  }

  deleteAllItems(): void {
    this.confirmDeleteAll = false;
    if (!this.items.length || this.deletingAll) return;
    this.deletingAll = true;
    this.api.clearShoppingList(this.household?.id).subscribe({
      next: result => {
        this.items = [];
        this.purchaseItem = undefined;
        this.message = result.message;
        this.deletingAll = false;
      },
      error: error => {
        this.message = apiErrorMessage(error, 'Could not delete shopping list items.');
        this.deletingAll = false;
      },
    });
  }

  remove(item: ShoppingListItem): void {
    this.api.deleteShoppingItem(item.id).subscribe({
      next: () => this.items = this.items.filter(current => current.id !== item.id),
      error: () => this.message = 'Could not remove the item.',
    });
  }

  export(kind: 'text' | 'image' | 'pdf'): void {
    const title = `${this.household ? this.household.name + ' shared' : 'Personal'} shopping list`;
    const lines: ExportLine[] = this.items.map(item => ({ title: item.ingredient_name, detail: [item.quantity, item.unit].filter(Boolean).join(' '), checked: item.is_purchased }));
    const done = kind === 'text' ? this.exports.downloadText('whattocook-shopping-list.txt', lines)
      : kind === 'image' ? this.exports.downloadImage('whattocook-shopping-list.svg', title, lines)
        : this.exports.downloadPdf(`whattocook-shopping-list-${localDateString()}.pdf`, this.pdfDocument(title));
    Promise.resolve(done).catch(() => { this.message = 'Could not save the file on this device.'; });
  }

  /** What goes into the PDF: what is still to buy (with boxes to tick on paper), then what is already bought. */
  pdfDocument(title: string): PdfDocument {
    const line = (item: ShoppingListItem, checked: boolean): PdfLine => {
      const amount = item.purchase_quantity || item.quantity || '';
      const unit = item.purchase_quantity ? item.purchase_unit || '' : item.unit || '';
      const recipeNeed = item.quantity && item.quantity !== amount ? `Recipe needs ${[item.quantity, item.unit].filter(Boolean).join(' ')}` : undefined;
      return { text: [amount, unit, item.ingredient_name].filter(Boolean).join(' '), note: amount ? recipeNeed : 'Amount to confirm', checked };
    };
    const toBuy = this.items.filter(item => !item.is_purchased), bought = this.items.filter(item => item.is_purchased);
    const sections: PdfSection[] = [];
    // No empty "To buy" heading when everything is already bought.
    if (toBuy.length || !bought.length) sections.push({ heading: 'To buy', lines: toBuy.map(item => line(item, false)) });
    if (bought.length) sections.push({ heading: 'Already bought', lines: bought.map(item => line(item, true)) });
    const made = new Date().toLocaleDateString('en-PH', { day: 'numeric', month: 'long', year: 'numeric' });
    return { title, subtitle: `Made on ${made}  |  ${toBuy.length} ${toBuy.length === 1 ? 'item' : 'items'} to buy`, sections, footer: 'WhatToCook' };
  }

  private emptyPurchase(): ConfirmedPurchase { return { confirmed: true, quantity: '1', unit: '', purchase_date: localDateString(), expiry_date: null, purchase_source: 'unknown', storage_type: 'unknown' }; }

  private pantryUnit(unit?: string | null): string {
    if (!unit) return '';
    return this.commonUnits.find((candidate: string) => candidate.toLowerCase() === unit.toLowerCase()) || '';
  }

  private steppedQuantity(value: string | number | undefined, change: number): string {
    const current = Number(value || 0);
    const next = current + change;
    return String(next > 0 ? Math.round(next * 1000) / 1000 : (current > 0 ? current : 1));
  }

  private async showPurchaseToast(message: string): Promise<void> {
    const toast = await this.toastController.create({
      message,
      duration: 3200,
      position: 'top',
      color: 'success',
      icon: 'checkmark-circle-outline',
    });
    await toast.present();
  }
}
