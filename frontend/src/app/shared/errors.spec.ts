import { apiErrorMessage } from './errors';

describe('apiErrorMessage', () => {
  it('shows the first validation message for 422', () => {
    expect(apiErrorMessage({ status: 422, error: { message: 'Invalid.', errors: { recipe_id: ['Pick a recipe.'] } } }, 'x')).toBe('Pick a recipe.');
  });
  it('shows the API message for other 4xx', () => {
    expect(apiErrorMessage({ status: 403, error: { message: 'Not your household.' } }, 'x')).toBe('Not your household.');
  });
  it('hides server internals on 5xx', () => {
    expect(apiErrorMessage({ status: 500, error: { message: 'SQLSTATE[HY000]: no column carb_side' } }, 'Could not start cooking.')).toBe('Could not start cooking.');
  });
  it('uses the fallback when offline', () => {
    expect(apiErrorMessage({ status: 0, error: null }, 'Offline.')).toBe('Offline.');
  });
});
