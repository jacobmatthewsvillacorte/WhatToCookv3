import { ComponentFixture, fakeAsync, TestBed, tick } from '@angular/core/testing';
import { HttpClientTestingModule } from '@angular/common/http/testing';
import { FormsModule } from '@angular/forms';
import { RouterTestingModule } from '@angular/router/testing';
import { IonicModule } from '@ionic/angular';


import { PantryPage } from './pantry.page';
import { receiptCandidates } from './pantry.page';
import { UseAmountModalComponent } from './use-amount-modal.component';
import { PantryChangeService } from '../services/pantry-change.service';
import { ApiService, PantryInputCandidate } from '../services/api.service';
import { of, Subject, throwError } from 'rxjs';
import { StateComponent } from '../shared/state/state.component';

describe('PantryPage', () => {
  let component: PantryPage;
  let fixture: ComponentFixture<PantryPage>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      declarations: [PantryPage],
      imports: [StateComponent, IonicModule.forRoot(), FormsModule, HttpClientTestingModule, RouterTestingModule]
    }).compileComponents();

    fixture = TestBed.createComponent(PantryPage);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  it('saves staples: adds new ones, flags existing items and un-flags deselected ones', async () => {
    const api = TestBed.inject(ApiService);
    const add = spyOn(api, 'addPantry').and.returnValue(of({ item: {} as any }));
    const update = spyOn(api, 'updatePantry').and.returnValue(of({ item: {} as any }));
    spyOn(component, 'loadPantryItems');
    component.personalItems = [{ id: 1, name: 'garlic', is_staple: false } as any, { id: 2, name: 'salt', is_staple: true } as any];
    component.viewFamilyId = null;
    const alerts = (component as any).alerts;
    spyOn(alerts, 'create').and.callFake(async (options: any) => ({
      present: () => Promise.resolve(),
      // The user ticks garlic and soy sauce, and unticks salt.
      onDidDismiss: () => { options.buttons[1].handler(['garlic', 'soy sauce']); return Promise.resolve({}); },
    }));

    await component.chooseStaples();

    expect(update).toHaveBeenCalledWith(1, { is_staple: true });   // existing garlic becomes a staple
    expect(update).toHaveBeenCalledWith(2, { is_staple: false });  // salt unticked
    expect(add).toHaveBeenCalledTimes(1);
    expect(add.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({ name: 'soy sauce', unit: 'tbsp', is_staple: true, family_id: null }));
    expect(component.message).toContain('Staples saved');
  });

  it('runs "Remove all" expired items once even if tapped twice', () => {
    const api = TestBed.inject(ApiService);
    const pending = new Subject<unknown>();
    const remove = spyOn(api, 'deletePantry').and.returnValue(pending);
    spyOn(window, 'confirm').and.returnValue(true);
    spyOn(component, 'loadPantryItems');
    const expired = [{ id: 1, name: 'onion', expiry_date: '2000-01-01' }, { id: 2, name: 'cabbage', expiry_date: '2000-01-02' }] as any;

    component.deleteExpiredItems(expired);
    component.deleteExpiredItems(expired);

    expect(remove).toHaveBeenCalledTimes(2); // one DELETE per expired item, once
    expect(component.removingExpired).toBeTrue();
    pending.next({}); pending.complete();
    expect(component.removingExpired).toBeFalse();
  });

  it('closes the sheet like a dialog: Escape, leaving the tab, and the microphone stops', () => {
    component.startAdd();
    expect(component.addPanelOpen).toBeTrue();
    expect(document.body.classList.contains('wtc-sheet-open')).toBeTrue();

    const sheet = document.createElement('section');
    component.onSheetKeydown({ key: 'Escape', preventDefault: () => undefined, currentTarget: sheet } as unknown as KeyboardEvent);
    expect(component.addPanelOpen).toBeFalse();
    expect(document.body.classList.contains('wtc-sheet-open')).toBeFalse();

    // Closing while listening aborts recognition instead of leaving the mic on with no Stop button.
    component.startAdd();
    const recognition = { abort: jasmine.createSpy('abort') };
    (component as any).recognition = recognition;
    component.listening = true;
    component.ionViewWillLeave();
    expect(component.addPanelOpen).toBeFalse();
    expect(component.listening).toBeFalse();
    expect(recognition.abort).toHaveBeenCalled();
  });

  it('re-enables the tab bar after an item is saved from the sheet', () => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'addPantry').and.returnValue(of({} as any));
    spyOn(component, 'loadPantryItems');
    component.startAdd();
    component.form = { ...component.form, name: 'rice', quantity: '1', unit: 'kg' };
    spyOn(component as any, 'isCompletePantryForm').and.returnValue(true);

    component.confirmSavePantryItem();

    expect(component.addPanelOpen).toBeFalse();
    expect(document.body.classList.contains('wtc-sheet-open')).toBeFalse();
  });

  it('keeps Shift+Tab inside the sheet when focus is on its title', () => {
    const sheet = document.createElement('section');
    const title = document.createElement('h2'); title.tabIndex = -1;
    const first = document.createElement('button'); const last = document.createElement('button');
    sheet.append(title, first, last); document.body.appendChild(sheet);
    title.focus();
    const prevented = jasmine.createSpy('preventDefault');

    component.onSheetKeydown({ key: 'Tab', shiftKey: true, preventDefault: prevented, currentTarget: sheet } as unknown as KeyboardEvent);

    expect(prevented).toHaveBeenCalled();
    expect(document.activeElement).toBe(last);
    sheet.remove();
  });

  it('closes the edit sheet after deleting the item being edited (no blank Add form)', () => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'deletePantry').and.returnValue(of({} as any));
    spyOn(window, 'confirm').and.returnValue(true);
    spyOn(component, 'loadPantryItems');
    const item = { id: 7, name: 'Salt' } as any;
    component.personalItems = [item];
    component.edit(item);
    expect(component.addPanelOpen).toBeTrue();

    component.deletePantryItem(item);

    expect(component.addPanelOpen).toBeFalse();
    expect(component.editingId).toBeNull();
    expect(document.body.classList.contains('wtc-sheet-open')).toBeFalse();
  });

  it('does not send a second DELETE while the first is still in flight', () => {
    const api = TestBed.inject(ApiService);
    const pending = new Subject<unknown>();
    const remove = spyOn(api, 'deletePantry').and.returnValue(pending);
    spyOn(window, 'confirm').and.returnValue(true);
    spyOn(component, 'loadPantryItems');
    const item = { id: 94, name: 'Salt' } as any;

    component.deletePantryItem(item);
    component.deletePantryItem(item);   // e.g. list card and edit form, or an impatient double click

    expect(remove).toHaveBeenCalledTimes(1);
    expect(component.isDeleting(94)).toBeTrue();
    pending.next({}); pending.complete();
    expect(component.isDeleting(94)).toBeFalse();
    expect(component.message).toBe('Pantry item deleted.');
  });

  it('treats a 404 on delete as already deleted instead of showing an error', () => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'deletePantry').and.returnValue(throwError(() => ({ status: 404 })));
    spyOn(window, 'confirm').and.returnValue(true);
    const reload = spyOn(component, 'loadPantryItems');

    component.deletePantryItem({ id: 94, name: 'Salt' } as any);

    expect(component.message).toBe('Pantry item deleted.');
    expect(reload).toHaveBeenCalled();
    expect(component.isDeleting(94)).toBeFalse();
  });

  it('still reports real delete failures', () => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'deletePantry').and.returnValue(throwError(() => ({ status: 500 })));
    spyOn(window, 'confirm').and.returnValue(true);

    component.deletePantryItem({ id: 7, name: 'Rice' } as any);

    expect(component.message).toBe('Could not delete the pantry item.');
    expect(component.isDeleting(7)).toBeFalse();
  });

  it('should create', () => {
    expect(component).toBeTruthy();
  });

  it('requires a final review before adding a complete pantry item', () => {
    component.form.name = 'Eggs';
    component.form.quantity = '12';
    component.form.unit = 'pieces';

    component.requestSavePantryItem();

    expect(component.confirmingPantryAdd).toBeTrue();
  });

  it('debounces ingredient validation and only requests the final input', fakeAsync(() => {
    const api = TestBed.inject(ApiService);
    const resolveIngredient = spyOn(api, 'resolveIngredient').and.returnValue(of({ name: 'rice', status: 'accepted' }));

    component.form.name = 'r';
    component.validateManualIngredient();
    tick(100);
    component.form.name = 'rice';
    component.validateManualIngredient();

    tick(299);
    expect(resolveIngredient).not.toHaveBeenCalled();
    tick(1);

    expect(resolveIngredient).toHaveBeenCalledOnceWith('rice');
  }));

  it('cancels stale ingredient requests and ignores responses for previous input', fakeAsync(() => {
    const api = TestBed.inject(ApiService);
    const oldRequest = new Subject<PantryInputCandidate>();
    const currentRequest = new Subject<PantryInputCandidate>();
    spyOn(api, 'resolveIngredient').and.returnValues(oldRequest, currentRequest);

    component.form.name = 'rice';
    component.validateManualIngredient();
    tick(300);
    expect(oldRequest.observed).toBeTrue();

    component.form.name = 'eggs';
    component.validateManualIngredient();
    expect(oldRequest.observed).toBeFalse();
    oldRequest.next({ name: 'rice', status: 'suggested' });
    expect(component.pendingSuggestion).toBeUndefined();

    tick(300);
    currentRequest.next({
      name: 'eggs',
      status: 'suggested',
      suggestion: { id: 1, canonical_name: 'eggs', aliases: [], category: 'food', default_units: ['pieces'] },
    });

    expect(component.pendingSuggestion?.suggestion?.canonical_name).toBe('eggs');
  }));

  it('shows a validation error when the ingredient check fails', fakeAsync(() => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'resolveIngredient').and.returnValue(throwError(() => new Error('offline')));
    component.form.name = 'rice';

    component.validateManualIngredient();
    tick(300);

    expect(component.ingredientValidationError).toContain('Could not check this ingredient');
  }));

  it('filters pantry items by search and category while retaining freshness state', () => {
    const eggs: any = { id: 1, name: 'Eggs', quantity: '1', unit: 'pieces', freshness_status: 'fresh' };
    const rice: any = { id: 2, name: 'Rice', quantity: '2', unit: 'kg', freshness_status: 'fresh' };
    const spinach: any = { id: 3, name: 'Spinach', quantity: '1', unit: 'pack', freshness_status: 'review' };
    component.personalItems = [eggs, rice, spinach];
    component.selectedCategory = 'Protein';

    expect(component.filteredItems(component.personalItems)).toEqual([eggs]);
    expect(component.stockLabel(eggs)).toBe('Low stock');
    expect(component.stockLabel(spinach)).toBe('Expiring soon');

    component.selectedCategory = 'All';
    component.pantrySearch = 'rice';
    expect(component.filteredItems(component.personalItems)).toEqual([rice]);
  });

  it('labels a past expiry as expired and makes it available for disposal', () => {
    const yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);
    const expiry = `${yesterday.getFullYear()}-${String(yesterday.getMonth() + 1).padStart(2, '0')}-${String(yesterday.getDate()).padStart(2, '0')}`;
    const item: any = { id: 1, name: 'Milk', freshness_status: 'fresh', expiry_date: expiry };

    expect(component.isExpired(item)).toBeTrue();
    expect(component.stockLabel(item)).toBe('Expired');
  });

  it('offers still fresh only for unexpired active ingredients, including undated stock', () => {
    const today = new Date();
    const date = (offset: number) => { const value = new Date(today); value.setDate(value.getDate() + offset); return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`; };

    expect(component.canMarkStillFresh({ id: 1, name: 'Eggs', freshness_status: 'fresh', freshness_review_date: date(0) })).toBeTrue();
    expect(component.canMarkStillFresh({ id: 7, name: 'Rice', freshness_status: 'fresh' })).toBeFalse();
    expect(component.canMarkStillFresh({ id: 2, name: 'Milk', freshness_status: 'fresh', expiry_date: date(0) })).toBeTrue();
    expect(component.canMarkStillFresh({ id: 3, name: 'Milk', freshness_status: 'fresh', expiry_date: date(1) })).toBeFalse();
    expect(component.canMarkStillFresh({ id: 4, name: 'Milk', freshness_status: 'fresh', expiry_date: date(2) })).toBeFalse();
    expect(component.canMarkStillFresh({ id: 5, name: 'Milk', freshness_status: 'fresh', expiry_date: date(-1) })).toBeFalse();
    expect(component.canMarkStillFresh({ id: 6, name: 'Milk', freshness_status: 'spoiled', expiry_date: date(1) })).toBeFalse();
  });

  it('shows a confirmed purchase in the correct pantry scope immediately', () => {
    const changes = TestBed.inject(PantryChangeService);
    component.personalItems = [{ id: 1, name: 'Rice', family_id: null }];

    changes.publishAddedItems([{ id: 2, name: 'Chicken' }], 7);
    changes.publishAddedItems([{ id: 3, name: 'Eggs', family_id: null }], 7);

    expect(component.householdItems).toEqual([jasmine.objectContaining({ id: 2, family_id: 7 })]);
    expect(component.personalItems).toEqual([
      jasmine.objectContaining({ id: 1, name: 'Rice' }),
      jasmine.objectContaining({ id: 3, name: 'Eggs', family_id: null }),
    ]);
  });

  it('keeps only the detected items that failed, so a retry cannot duplicate the saved ones', () => {
    const api = TestBed.inject(ApiService);
    spyOn(api, 'addPantry').and.callFake((item: { name: string }) => item.name === 'chair'
      ? throwError(() => ({ error: { message: 'Not a food ingredient.' } }))
      : of({ item: { id: 1, name: item.name } as never }));
    spyOn(component, 'loadPantryItems');
    component.drafts = [
      { selected: true, name: 'rice', quantity: '1', unit: 'kg' } as never,
      { selected: true, name: 'chair', quantity: '1', unit: 'pcs' } as never,
    ];

    component.addParsedItems();

    expect(component.drafts.map(draft => draft.name)).toEqual(['chair']);
    expect(component.message).toContain('1 added');
    expect(component.message).toContain('chair (Not a food ingredient.)');
    expect(component.loadPantryItems).toHaveBeenCalled();
  });

  it('rejects a detected quantity that is not a number', () => {
    const api = TestBed.inject(ApiService);
    const add = spyOn(api, 'addPantry');
    component.drafts = [{ selected: true, name: 'rice', quantity: 'abc', unit: 'kg' } as never];

    component.addParsedItems();

    expect(add).not.toHaveBeenCalled();
    expect(component.message).toContain('positive number');
  });

  it('steps fractional quantities without rounding them up', () => {
    component.form.quantity = '0.5';
    component.adjustQuantity(-1);
    expect(component.form.quantity).toBe('0.5');
    component.adjustQuantity(1);
    expect(component.form.quantity).toBe('1.5');
  });
});

describe('receiptCandidates', () => {
  it('creates editable candidates and excludes totals', () => {
    expect(receiptCandidates('2 Tuna 120.00\nCoconut Milk 45.00\nTOTAL 285.00')).toEqual([
      jasmine.objectContaining({ name: 'Tuna', quantity: '2' }),
      jasmine.objectContaining({ name: 'Coconut Milk', quantity: '1' }),
    ]);
  });
});

describe('UseAmountModalComponent', () => {
  it('locks the pantry unit and previews the remainder', () => {
    const modal = new UseAmountModalComponent(jasmine.createSpyObj('ModalController', ['dismiss']));
    modal.item = { id: 1, name: 'Rice', quantity_value: 3, unit: 'kg' };
    modal.ionViewWillEnter();
    modal.amount = 1.25;

    expect(modal.available).toBe(3);
    expect(modal.remainder).toBe(1.75);
    expect(modal.item.unit).toBe('kg');
  });


});
