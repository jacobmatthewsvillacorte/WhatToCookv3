import { Component } from '@angular/core';
import { forkJoin, Subscription } from 'rxjs';
import { finalize, switchMap } from 'rxjs/operators';
import { ApiService, ConfirmedPurchase, Family, ShoppingListItem } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { ExportLine, ExportService } from '../services/export.service';
import { COMMON_UNITS } from '../shared/common-units';

@Component({ selector: 'app-shopping-list', templateUrl: './shopping-list.page.html', styleUrls: ['./shopping-list.page.scss'], standalone: false })
export class ShoppingListPage {
  items: ShoppingListItem[] = [];
  household?: Family;
  name = '';
  quantity = '1';
  unit = '';
  savingItem = false;
  readonly commonUnits = COMMON_UNITS;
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
  purchaseMessage = '';
  confirmingPurchase = false;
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
    { text: 'Delete items', role: 'destructive', handler: () => this.deleteAllItems() },
  ];

  constructor(private api: ApiService, private auth: AuthService, private context: HouseholdContextService, private exports: ExportService) {}

  ionViewWillEnter(): void { this.load(); }
  ionViewWillLeave(): void { this.cancelLoad(); }

  get remainingItems(): ShoppingListItem[] { return this.items.filter(item => !item.is_purchased); }
  get purchasedItems(): ShoppingListItem[] { return this.items.filter(item => item.is_purchased); }
  adjustQuantity(change: number): void { this.quantity = String(Math.max(1, Number(this.quantity || 0) + change)); }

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

  add(): void {
    if (!this.name.trim() || !Number.isFinite(Number(this.quantity)) || Number(this.quantity) <= 0 || !this.unit) {
      this.message = 'Enter an ingredient, a positive quantity, and a unit.';
      return;
    }
    if (this.savingItem) return;
    this.savingItem = true;
    this.message = '';
    this.api.addShoppingItem({ ingredient_name: this.name.trim(), quantity: this.quantity, unit: this.unit, is_purchased: false, family_id: this.household?.id || null }).subscribe({
      next: item => {
        this.name = '';
        this.quantity = '1';
        this.unit = '';
        this.savingItem = false;
        this.message = 'Item added to your shopping list.';
        const existingIndex = this.items.findIndex(current => current.id === item.id);
        if (existingIndex >= 0) this.items = this.items.map((current, index) => index === existingIndex ? item : current);
        else this.items = [...this.items, item];
      },
      error: error => { this.savingItem = false; this.message = error?.error?.message || 'Could not add the item.'; },
    });
  }

  toggle(item: ShoppingListItem): void {
    this.api.updateShoppingItem(item.id, { is_purchased: !item.is_purchased }).subscribe({
      next: updated => item.is_purchased = updated.is_purchased,
      error: () => this.message = 'Could not update the item.',
    });
  }

  beginPurchase(item: ShoppingListItem): void {
    this.purchaseItem = item;
    this.purchase = { ...this.emptyPurchase(), name: item.ingredient_name, quantity: item.purchase_quantity || item.quantity || '', unit: item.purchase_unit || item.unit || '' };
    this.purchaseMessage = '';
  }

  confirmPurchase(): void {
    if (!this.purchaseItem || !this.purchase.quantity || !this.purchase.unit.trim()) {
      this.purchaseMessage = 'Confirm a positive quantity and unit before adding stock.';
      return;
    }
    this.purchaseMessage = '';
    this.confirmingPurchase = true;
    this.api.confirmShoppingPurchase(this.purchaseItem.id, this.purchase).subscribe({
      next: result => {
        this.items = this.items.map(item => item.id === result.shopping_item.id ? result.shopping_item : item);
        this.message = result.message;
        this.purchaseItem = undefined;
        this.confirmingPurchase = false;
      },
      error: error => {
        this.confirmingPurchase = false;
        const validationErrors: Record<string, string[]> | undefined = error?.error?.errors;
        const validationMessage = validationErrors
          ? Object.keys(validationErrors).map(key => validationErrors[key][0]).find(message => !!message)
          : undefined;
        this.purchaseMessage = validationMessage || error?.error?.message || 'Could not confirm this purchase.';
      },
    });
  }

  cancelPurchase(): void { this.purchaseItem = undefined; this.purchaseMessage = ''; }
  onPurchaseDidDismiss(): void { this.cancelPurchase(); }

  markAllBought(): void {
    const remaining = this.remainingItems;
    this.confirmMarkAll = false;
    if (!remaining.length) return;
    this.markingAll = true;
    forkJoin(remaining.map(item => this.api.updateShoppingItem(item.id, { is_purchased: true }))).subscribe({
      next: () => { this.markingAll = false; this.items = this.items.map(item => ({ ...item, is_purchased: item.is_purchased || remaining.some(selected => selected.id === item.id) })); },
      error: () => { this.markingAll = false; this.message = 'Could not mark all items as bought. Please try again.'; },
    });
  }

  deleteBoughtItems(): void {
    this.confirmDeleteBought = false;
    if (!this.purchasedItems.length || this.deletingBought) return;
    this.deletingBought = true;
    this.api.deletePurchasedShoppingItems().subscribe({
      next: result => {
        this.deletingBought = false;
        this.items = this.items.filter(item => !item.is_purchased);
        this.message = result.message;
      },
      error: error => {
        this.deletingBought = false;
        this.message = error?.error?.message || 'Could not delete bought items. Please try again.';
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
        this.message = error?.error?.message || 'Could not delete shopping list items.';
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
    if (kind === 'text') this.exports.downloadText('whattocook-shopping-list.txt', lines);
    if (kind === 'image') this.exports.downloadImage('whattocook-shopping-list.svg', title, lines);
    if (kind === 'pdf') this.exports.print(title, lines);
  }

  private emptyPurchase(): ConfirmedPurchase { return { confirmed: true, quantity: '', unit: '', purchase_date: new Date().toISOString().slice(0, 10), expiry_date: null, purchase_source: 'unknown', storage_type: 'unknown' }; }
}
