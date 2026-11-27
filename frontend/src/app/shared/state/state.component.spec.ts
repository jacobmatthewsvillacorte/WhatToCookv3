import { ComponentFixture, fakeAsync, TestBed, tick } from '@angular/core/testing';
import { IonicModule } from '@ionic/angular';
import { StateComponent } from './state.component';

describe('StateComponent loading', () => {
  let fixture: ComponentFixture<StateComponent>;

  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [StateComponent, IonicModule.forRoot()] });
    fixture = TestBed.createComponent(StateComponent);
  });

  it('shows nothing for a fast load, then a skeleton with a screen-reader label', fakeAsync(() => {
    fixture.componentRef.setInput('kind', 'loading');
    fixture.componentRef.setInput('skeleton', 'list');
    fixture.componentRef.setInput('heading', 'Loading your pantry');
    fixture.detectChanges();

    const skeleton = fixture.nativeElement.querySelector('.skeleton') as HTMLElement;
    expect(skeleton.classList.contains('is-visible')).toBeFalse();
    expect(skeleton.getAttribute('role')).toBe('status');
    // The live region starts empty so the label is announced when it appears.
    expect(skeleton.textContent).not.toContain('Loading your pantry');

    tick(300);
    fixture.detectChanges();
    expect(skeleton.classList.contains('is-visible')).toBeTrue();
    expect(skeleton.textContent).toContain('Loading your pantry');
    expect(fixture.nativeElement.querySelectorAll('.sk-row').length).toBe(5);
  }));

  it('shows errors immediately', () => {
    fixture.componentRef.setInput('kind', 'error');
    fixture.componentRef.setInput('heading', 'Pantry is unavailable');
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('[role="alert"]')?.textContent).toContain('Pantry is unavailable');
  });
});
