import { ComponentFixture, TestBed } from '@angular/core/testing';
import { SubstituteOption } from '../../services/api.models';
import { SwapIdeasComponent } from './swap-ideas.component';

const option = (extra: Partial<SubstituteOption> = {}): SubstituteOption => ({ name: 'tamari', amount: 0.5, unit: 'cup', note: 'Same amount.', in_pantry: false, approximate: true, ...extra });

describe('SwapIdeasComponent', () => {
  let fixture: ComponentFixture<SwapIdeasComponent>;
  const el = () => fixture.nativeElement as HTMLElement;
  const show = (options: SubstituteOption[]) => { fixture.componentInstance.options = options; fixture.detectChanges(); };
  const toggle = () => el().querySelector<HTMLButtonElement>('.swap-toggle')!;

  beforeEach(async () => {
    await TestBed.configureTestingModule({ imports: [SwapIdeasComponent] }).compileComponents();
    fixture = TestBed.createComponent(SwapIdeasComponent);
  });

  it('shows nothing when there are no swaps', () => {
    show([]);
    expect(toggle()).toBeNull();
  });

  it('starts closed, then opens and closes from the button, telling screen readers which', () => {
    show([option(), option({ name: 'coconut aminos' })]);

    expect(toggle().textContent).toContain('Swap ideas (2)');
    expect(toggle().getAttribute('aria-expanded')).toBe('false');
    expect(el().querySelector('.swap-panel')).toBeNull();

    toggle().click();
    fixture.detectChanges();
    expect(toggle().getAttribute('aria-expanded')).toBe('true');
    expect(el().querySelector('#' + toggle().getAttribute('aria-controls'))).not.toBeNull();
    expect(el().textContent).toContain('coconut aminos');

    toggle().click();
    fixture.detectChanges();
    expect(el().querySelector('.swap-panel')).toBeNull();
  });

  it('writes the approximate amount as a fraction, and says nothing when there is no simple ratio', () => {
    expect(fixture.componentInstance.amount(option())).toBe('1/2 cup');
    expect(fixture.componentInstance.amount(option({ amount: 1.5, unit: null }))).toBe('1 1/2');
    expect(fixture.componentInstance.amount(option({ amount: null }))).toBe('');
    expect(fixture.componentInstance.amount(option({ amount: 0 }))).toBe('');
  });

  it('marks swaps already in the pantry with words, not colour alone, and always warns that amounts are approximate', () => {
    show([option({ in_pantry: true }), option({ name: 'lemon', in_pantry: false })]);
    toggle().click();
    fixture.detectChanges();

    const rows = Array.from(el().querySelectorAll('li'));
    expect(rows[0].textContent).toContain('In your pantry');
    expect(rows[1].textContent).not.toContain('In your pantry');
    expect(rows[0].textContent).toContain('about 1/2 cup');
    expect(el().textContent).toContain('Amounts are approximate');
  });

  it('offers "Use this instead" only where choosing does something, and reports the choice', () => {
    show([option({ name: 'tamari' }), option({ name: 'coconut aminos' })]);
    toggle().click();
    fixture.detectChanges();
    expect(el().querySelector('.swap-use')).toBeNull();               // read-only by default

    fixture.componentInstance.selectable = true;
    const picked: Array<SubstituteOption | null> = [];
    fixture.componentInstance.choose.subscribe(value => picked.push(value));
    fixture.detectChanges();
    el().querySelectorAll<HTMLButtonElement>('.swap-use')[1].click();
    expect(picked.map(value => value?.name)).toEqual(['coconut aminos']);

    fixture.componentInstance.chosen = 'coconut aminos';
    fixture.detectChanges();
    expect(el().textContent).toContain('Using this swap');
    Array.from(el().querySelectorAll<HTMLButtonElement>('.swap-use')).find(button => button.textContent!.includes('original'))!.click();
    expect(picked[1]).toBeNull();
  });

  it('gives each instance its own panel id', () => {
    const other = TestBed.createComponent(SwapIdeasComponent);
    expect(other.componentInstance.panelId).not.toBe(fixture.componentInstance.panelId);
  });
});
