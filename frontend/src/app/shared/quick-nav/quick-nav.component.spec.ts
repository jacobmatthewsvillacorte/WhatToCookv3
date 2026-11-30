import { Router } from '@angular/router';
import { QuickNavComponent } from './quick-nav.component';

describe('QuickNavComponent', () => {
  let router: jasmine.SpyObj<Router>;
  let component: QuickNavComponent;
  const key = (name: string) => { const event = { key: name, preventDefault: jasmine.createSpy('preventDefault') }; return event as unknown as KeyboardEvent & { preventDefault: jasmine.Spy }; };

  beforeEach(() => {
    router = jasmine.createSpyObj<Router>('Router', ['navigateByUrl']);
    component = new QuickNavComponent(router);
  });

  it('opens with every page listed and nothing typed', () => {
    component.query = 'old';
    component.open();

    expect(component.isOpen).toBeTrue();
    expect(component.query).toBe('');
    expect(component.results.length).toBeGreaterThanOrEqual(8);
    expect(component.active).toBe(0);
  });

  it('narrows the list as you type and highlights the best match', () => {
    component.open();
    component.onQuery('shop');

    expect(component.results.map(r => r.id)).toEqual(['shopping-list']);
    expect(component.statusText).toBe('1 page found.');
    expect(component.active).toBe(0);
  });

  it('says so when nothing matches', () => {
    component.open();
    component.onQuery('unicorn');

    expect(component.results).toEqual([]);
    expect(component.statusText).toBe('No pages found.');
  });

  it('moves the highlight with the arrow keys, wrapping around, and opens it with Enter', () => {
    component.open();
    const total = component.results.length;
    component.onKey(key('ArrowUp'));
    expect(component.active).toBe(total - 1);                // wraps to the last page
    component.onKey(key('ArrowDown'));
    expect(component.active).toBe(0);
    component.onKey(key('ArrowDown'));
    expect(component.active).toBe(1);

    component.onKey(key('Enter'));
    expect(component.isOpen).toBeFalse();                         // the sheet starts closing first...
    expect(router.navigateByUrl).not.toHaveBeenCalled();          // ...and the page does not change until it has closed
    component.close();                                            // the sheet reports it is closed

    expect(router.navigateByUrl).toHaveBeenCalledOnceWith(component.results[1].path);
  });

  it('goes to the tapped page and closes', () => {
    component.open();
    const pantry = component.results.find(r => r.id === 'pantry')!;

    component.go(pantry);
    expect(component.isOpen).toBeFalse();
    expect(router.navigateByUrl).not.toHaveBeenCalled();
    component.close();

    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/tabs/pantry');
    component.close();                                            // closing again must not navigate again
    expect(router.navigateByUrl).toHaveBeenCalledTimes(1);
  });

  it('still goes to the page if the "closed" signal never arrives', () => {
    jasmine.clock().install();
    component.open();
    component.go(component.results.find(r => r.id === 'favorites')!);

    jasmine.clock().tick(900);

    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/favorites');
    jasmine.clock().uninstall();
  });

  it('closing with the Close button goes nowhere', () => {
    component.open();
    component.close();

    expect(router.navigateByUrl).not.toHaveBeenCalled();
    expect(component.isOpen).toBeFalse();
  });

  it('forgets a page that was picked but not yet opened when the sheet is opened again', () => {
    component.open();
    component.go(component.results[0]);
    component.open();
    component.close();

    expect(router.navigateByUrl).not.toHaveBeenCalled();
  });

  it('does nothing on Enter when there are no results', () => {
    component.open();
    component.onQuery('unicorn');

    component.onKey(key('Enter'));

    expect(router.navigateByUrl).not.toHaveBeenCalled();
  });
});
