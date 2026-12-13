import { of, throwError } from 'rxjs';
import { ApiService, ShoppingListItem } from '../services/api.service';
import { AuthService } from '../services/auth.service';
import { HouseholdContextService } from '../services/household-context.service';
import { ExportService } from '../services/export.service';
import { ShoppingListPage } from './shopping-list.page';
import { Subject } from 'rxjs';
import { ToastController } from '@ionic/angular';

describe('ShoppingListPage', () => {
  let api: jasmine.SpyObj<ApiService>;
  let component: ShoppingListPage;
  let toastController: jasmine.SpyObj<ToastController>;

  const createToastController = (): jasmine.SpyObj<ToastController> => {
    const toast = jasmine.createSpyObj<ToastController>('ToastController', ['create']);
    toast.create.and.resolveTo({ present: () => Promise.resolve() } as never);
    return toast;
  };

  const item = (id: number, purchased: boolean): ShoppingListItem => ({
    id, ingredient_name: `Item ${id}`, quantity: '6.6', unit: 'tbsp',
    purchase_quantity: '100', purchase_unit: 'ml', purchase_note: 'Approximate', is_purchased: purchased,
  });

  beforeEach(() => {
    api = jasmine.createSpyObj<ApiService>('ApiService', ['deletePurchasedShoppingItems']);
    toastController = createToastController();
    component = new ShoppingListPage(
      api,
      { user: { id: 1 } } as AuthService,
      {} as HouseholdContextService,
      {} as ExportService,
      toastController,
    );
  });

  it('exposes practical purchase suggestions while retaining the recipe amount', () => {
    component.items = [item(1, false)];
    expect(component.items[0].purchase_quantity).toBe('100');
    expect(component.items[0].purchase_unit).toBe('ml');
    expect(component.items[0].quantity).toBe('6.6');
    component.beginPurchase(component.items[0]);
    expect(component.purchase.quantity).toBe('100');
    expect(component.purchase.unit).toBe('ml');
  });

  it('opens Amount to confirm with a positive default and requires a dropdown unit', () => {
    const noAmount = { ...item(3, false), quantity: null, unit: null, purchase_quantity: null, purchase_unit: null };
    component.beginPurchase(noAmount);

    expect(component.purchase.quantity).toBe('1');
    expect(component.purchase.unit).toBe('');
    expect(component.purchaseValidationReason).toBe('Choose a unit from the list.');
    component.confirmPurchase();
    expect(component.purchaseError).toBe('Choose a unit from the list.');
    expect(component.purchaseItem?.id).toBe(3);
  });

  it('keeps an unsupported old purchase unit unselected for explicit confirmation', () => {
    component.beginPurchase({ ...item(4, false), quantity: null, purchase_quantity: '1', purchase_unit: 'thumbs' });
    expect(component.purchase.unit).toBe('');
  });

  it('marks a confirmed item bought and shows a visible success toast', () => {
    const confirmApi = jasmine.createSpyObj<ApiService>('ApiService', ['confirmShoppingPurchase']);
    const page = new ShoppingListPage(confirmApi, { user: { id: 1 } } as AuthService, {} as HouseholdContextService, {} as ExportService, toastController);
    const bought = { ...item(5, true), ingredient_name: 'ginger' };
    confirmApi.confirmShoppingPurchase.and.returnValue(of({
      shopping_item: bought,
      pantry_item: { id: 12, name: 'ginger' },
      message: 'Confirmed.',
    }) as never);
    page.items = [item(5, false)];
    page.beginPurchase(page.items[0]);
    page.purchase = { ...page.purchase, name: 'ginger', quantity: '1', unit: 'pcs' };

    page.confirmPurchase();

    expect(page.items[0].is_purchased).toBeTrue();
    expect(page.purchaseItem).toBeUndefined();
    expect(toastController.create).toHaveBeenCalledWith(jasmine.objectContaining({
      message: 'Added 1 pcs ginger to your pantry.',
      position: 'top',
    }));
  });

  it('keeps purchase validation errors inside the open confirmation', () => {
    const confirmApi = jasmine.createSpyObj<ApiService>('ApiService', ['confirmShoppingPurchase']);
    confirmApi.confirmShoppingPurchase.and.returnValue(throwError(() => ({
      status: 422,
      error: { errors: { unit: ['Choose a supported unit.'] } },
    })));
    const page = new ShoppingListPage(confirmApi, { user: { id: 1 } } as AuthService, {} as HouseholdContextService, {} as ExportService, toastController);
    page.items = [item(6, false)];
    page.beginPurchase(page.items[0]);
    page.purchase.unit = 'pcs';

    page.confirmPurchase();

    expect(page.purchaseError).toBe('Choose a supported unit.');
    expect(page.purchaseItem?.id).toBe(6);
  });

  it('looks at the list again when "mark all bought" fails part way, because some may have gone through', () => {
    api.updateShoppingItem = jasmine.createSpy('updateShoppingItem').and.callFake((id: number) => id === 2 ? throwError(() => new Error('offline')) : of(item(id, true)));
    const load = spyOn(component, 'load');
    component.items = [item(1, false), item(2, false)];

    component.markAllBought();

    expect(component.markingAll).toBeFalse();
    expect(component.message).toContain('refreshed');
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('does not request bulk deletion when there are no purchased items', () => {
    component.items = [item(1, false)];
    component.deleteBoughtItems();
    expect(api.deletePurchasedShoppingItems).not.toHaveBeenCalled();
  });

  it('waits for confirmation and keeps unpurchased items after successful deletion', () => {
    component.items = [item(1, true), item(2, false)];
    component.confirmDeleteBought = true;
    api.deletePurchasedShoppingItems.and.returnValue(of({ deleted: 1, message: 'Deleted 1 bought item.' }));

    component.deleteBoughtItems();

    expect(component.confirmDeleteBought).toBeFalse();
    expect(api.deletePurchasedShoppingItems).toHaveBeenCalledTimes(1);
    expect(component.items.map(current => current.id)).toEqual([2]);
    expect(component.message).toBe('Deleted 1 bought item.');
  });

  it('preserves both items and reports a failed bulk deletion', () => {
    component.items = [item(1, true), item(2, false)];
    api.deletePurchasedShoppingItems.and.returnValue(throwError(() => ({ error: { message: 'Denied.' } })));

    component.deleteBoughtItems();

    expect(component.items.map(current => current.id)).toEqual([1, 2]);
    expect(component.message).toBe('Denied.');
    expect(component.deletingBought).toBeFalse();
  });

  it('deletes bought items only in the household list being viewed', () => {
    component.items = [item(1, true)];
    component.household = { id: 7, name: 'Santos', owner_id: 1 };
    api.deletePurchasedShoppingItems.and.returnValue(of({ deleted: 1, message: 'Deleted 1 bought item.' }));

    component.deleteBoughtItems();

    expect(api.deletePurchasedShoppingItems).toHaveBeenCalledWith(7);
  });


  it('adds an item once even when Add is tapped twice, and explains an empty name', () => {
    const pending = new Subject<ShoppingListItem>();
    const add = jasmine.createSpy('addShoppingItem').and.returnValue(pending);
    (api as unknown as { addShoppingItem: jasmine.Spy }).addShoppingItem = add;

    component.name = '';
    component.add();
    expect(component.message).toBe('Enter an ingredient name to add.');

    component.name = 'rice';
    component.quantity = '2';
    component.unit = 'pcs';
    component.add();
    component.add();
    expect(add).toHaveBeenCalledTimes(1);
    expect(add).toHaveBeenCalledWith(jasmine.objectContaining({
      ingredient_name: 'rice',
      quantity: '2',
      unit: 'pcs',
    }));
  });

  it('shows the saved item and resets the quantity after adding it', () => {
    const saved = { ...item(7, false), ingredient_name: 'Rice', quantity: '2', unit: 'pieces' };
    api.addShoppingItem = jasmine.createSpy('addShoppingItem').and.returnValue(of(saved));
    component.name = 'Rice';
    component.quantity = '2';
    component.unit = 'pcs';

    component.add();

    expect(api.addShoppingItem).toHaveBeenCalledWith(jasmine.objectContaining({ quantity: '2', unit: 'pcs' }));
    expect(component.items).toEqual([saved]);
    expect(component.quantity).toBe('1');
    expect(component.unit).toBe('');
  });


  describe('editing an item', () => {
    const build = () => {
      const editApi = jasmine.createSpyObj<ApiService>('ApiService', ['updateShoppingItem']);
      const page = new ShoppingListPage(editApi, { user: { id: 1 } } as AuthService, {} as HouseholdContextService, {} as ExportService, toastController);
      page.items = [item(1, false), item(2, false)];
      return { editApi, page };
    };

    it('opens with the current name, amount and unit', () => {
      const { page } = build();
      page.beginEdit(page.items[0]);

      expect(page.editItem?.id).toBe(1);
      expect(page.edit).toEqual({ name: 'Item 1', quantity: '6.6', unit: 'tbsp' });
    });

    it('saves the changes, updates just that row and closes', () => {
      const { editApi, page } = build();
      editApi.updateShoppingItem.and.returnValue(of({ ...item(1, false), ingredient_name: 'Brown rice', quantity: '3', unit: 'kg', purchase_quantity: '3000', purchase_unit: 'g' }));
      page.beginEdit(page.items[0]);
      page.edit = { name: ' Brown rice ', quantity: '3', unit: 'kg' };

      page.saveEdit();

      expect(editApi.updateShoppingItem).toHaveBeenCalledWith(1, { ingredient_name: 'Brown rice', quantity: '3', unit: 'kg' });
      expect(page.items[0].ingredient_name).toBe('Brown rice');
      expect(page.items[0].purchase_quantity).toBe('3000');     // the "Buy:" line refreshes too
      expect(page.items[1].ingredient_name).toBe('Item 2');     // the other row is untouched
      expect(page.editItem).toBeUndefined();
      expect(page.message).toBe('Brown rice updated.');
    });

    it('sends an empty amount as "not sure" instead of a blank string', () => {
      const { editApi, page } = build();
      editApi.updateShoppingItem.and.returnValue(of(item(1, false)));
      page.beginEdit(page.items[0]);
      page.edit = { name: 'Rice', quantity: '  ', unit: '' };

      page.saveEdit();

      expect(editApi.updateShoppingItem).toHaveBeenCalledWith(1, { ingredient_name: 'Rice', quantity: null, unit: null });
    });

    it('asks for a name and a sensible amount before sending anything', () => {
      const { editApi, page } = build();
      page.beginEdit(page.items[0]);

      page.edit = { name: '   ', quantity: '1', unit: 'kg' };
      page.saveEdit();
      expect(page.editError).toBe('Enter an ingredient name.');

      page.edit = { name: 'Rice', quantity: '-2', unit: 'kg' };
      page.saveEdit();
      expect(page.editError).toContain('more than zero');
      page.edit = { name: 'Rice', quantity: '0', unit: 'kg' };
      page.saveEdit();
      expect(page.editError).toContain('more than zero');

      expect(editApi.updateShoppingItem).not.toHaveBeenCalled();
      expect(page.editItem).toBeDefined();                      // the sheet stays open
    });

    it('keeps the sheet open with a clear error when saving fails, and cannot be double-saved', () => {
      const { editApi, page } = build();
      const pending = new Subject<ShoppingListItem>();
      editApi.updateShoppingItem.and.returnValue(pending);
      page.beginEdit(page.items[0]);

      page.saveEdit();
      page.saveEdit();
      expect(editApi.updateShoppingItem).toHaveBeenCalledTimes(1);
      expect(page.savingEdit).toBeTrue();
      page.cancelEdit();                                        // cannot be closed mid-save
      expect(page.editItem).toBeDefined();

      pending.error({ status: 500 });
      expect(page.savingEdit).toBeFalse();
      expect(page.editError).toContain('Could not save the changes');
      expect(page.editItem).toBeDefined();
      expect(page.items[0].ingredient_name).toBe('Item 1');     // nothing changed locally
    });

    it('closes the Buy review when editing starts (one sheet at a time)', () => {
      const { page } = build();
      page.beginPurchase(page.items[0]);
      page.beginEdit(page.items[1]);

      expect(page.purchaseItem).toBeUndefined();
      expect(page.editItem?.id).toBe(2);
    });
  });

  describe('PDF export', () => {
    const build = () => {
      const exportsSpy = jasmine.createSpyObj<ExportService>('ExportService', ['downloadPdf', 'downloadText', 'downloadImage']);
      const page = new ShoppingListPage({} as ApiService, { user: { id: 1 } } as AuthService, {} as HouseholdContextService, exportsSpy, toastController);
      return { exportsSpy, page };
    };

    it('saves a real PDF file named with today\'s date (no print window)', () => {
      const { exportsSpy, page } = build();
      page.items = [item(1, false)];

      page.export('pdf');

      expect(exportsSpy.downloadPdf).toHaveBeenCalledTimes(1);
      expect(exportsSpy.downloadPdf.calls.mostRecent().args[0]).toMatch(/^whattocook-shopping-list-\d{4}-\d{2}-\d{2}\.pdf$/);
    });

    it('puts what is left to buy first, with the amount to buy, and keeps bought items separate and ticked', () => {
      const { page } = build();
      page.items = [item(1, false), { ...item(2, true), ingredient_name: 'Rice' }, { ...item(3, false), quantity: null, purchase_quantity: null, unit: null, purchase_unit: null, ingredient_name: 'Salt' }];

      const document = page.pdfDocument('Personal shopping list');

      expect(document.title).toBe('Personal shopping list');
      expect(document.subtitle).toContain('2 items to buy');
      expect(document.sections.map(section => section.heading)).toEqual(['To buy', 'Already bought']);
      expect(document.sections[0].lines[0]).toEqual({ text: '100 ml Item 1', note: 'Recipe needs 6.6 tbsp', checked: false });
      expect(document.sections[0].lines[1]).toEqual({ text: 'Salt', note: 'Amount to confirm', checked: false });
      expect(document.sections[1].lines.every(line => line.checked)).toBeTrue();
    });

    it('leaves out the "To buy" heading when everything is already bought', () => {
      const { page } = build();
      page.items = [item(1, true)];

      expect(page.pdfDocument('List').sections.map(section => section.heading)).toEqual(['Already bought']);
    });

    it('leaves out the "Already bought" part when nothing is bought', () => {
      const { page } = build();
      page.items = [item(1, false)];

      expect(page.pdfDocument('List').sections.map(section => section.heading)).toEqual(['To buy']);
      expect(page.pdfDocument('List').subtitle).toContain('1 item to buy');
    });
  });
});
