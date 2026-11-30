import { setFlashMessage, takeFlashMessage } from './flash-message';

describe('flash message', () => {
  it('is delivered once, then gone', () => {
    setFlashMessage('Meal cooked.');
    expect(takeFlashMessage()).toBe('Meal cooked.');
    expect(takeFlashMessage()).toBe('');
  });
});
