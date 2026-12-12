import { expect, test } from '@playwright/test';

test('selecting a recipe and saving a meal creates a plan entry', async ({ page, request }) => {
  test.setTimeout(60_000);
  const suffix = Date.now();
  const password = 'QaPassword123!';
  const registration = await request.post('http://127.0.0.1:8001/api/register', {
    data: { name: 'Meal Plan QA', email: `meal-plan-${suffix}@example.test`, password, password_confirmation: password },
  });
  expect(registration.ok()).toBeTruthy();
  const auth = await registration.json();
  const headers = { Authorization: `Bearer ${auth.token}` };
  const recipeResponse = await request.post('http://127.0.0.1:8001/api/recipes', {
    headers,
    data: { name: `QA Planned Dish ${suffix}`, instructions: 'Cook.', ingredients: [{ name: 'Rice', quantity: '1', unit: 'cup' }] },
  });
  expect(recipeResponse.ok()).toBeTruthy();
  const recipe = await recipeResponse.json();

  try {
    await page.addInitScript(({ token, user }) => {
      localStorage.setItem('whattocook_token', token);
      localStorage.setItem('whattocook_user', JSON.stringify(user));
    }, { token: auth.token, user: auth.user });
    await page.goto('/tabs/meal-plan');
    await page.getByRole('button', { name: 'Add meal' }).nth(1).click();
    await page.locator('ion-modal ion-select').first().evaluate((element: HTMLElement, recipeId: number) => {
      (element as HTMLElement & { value: number }).value = recipeId;
      element.dispatchEvent(new CustomEvent('ionChange', { bubbles: true, detail: { value: recipeId } }));
    }, recipe.id);
    await expect(page.getByRole('button', { name: 'Save meal' })).toBeEnabled();
    await page.getByRole('button', { name: 'Save meal' }).click();
    await expect(page.getByRole('button', { name: new RegExp(recipe.name) })).toBeVisible();
    await expect(page.getByText('Meal scheduled.', { exact: true })).toBeVisible();

    const plansResponse = await request.get('http://127.0.0.1:8001/api/meal-plans', { headers });
    expect(plansResponse.ok()).toBeTruthy();
    const plans = await plansResponse.json();
    expect(plans.some((plan: { recipe_id: number }) => plan.recipe_id === recipe.id)).toBeTruthy();
  } finally {
    const plansResponse = await request.get('http://127.0.0.1:8001/api/meal-plans', { headers });
    if (plansResponse.ok()) {
      const plans = await plansResponse.json();
      for (const plan of plans.filter((item: { recipe_id: number }) => item.recipe_id === recipe.id)) {
        await request.delete(`http://127.0.0.1:8001/api/meal-plans/${plan.id}`, { headers });
      }
    }
    await request.delete(`http://127.0.0.1:8001/api/recipes/${recipe.id}`, { headers });
  }
});
