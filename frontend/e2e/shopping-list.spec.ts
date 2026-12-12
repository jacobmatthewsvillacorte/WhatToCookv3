import { expect, test } from '@playwright/test';

test('recipe shortages and manual shopping items persist in the selected household list', async ({ page, request }) => {
  test.setTimeout(60_000);
  const suffix = Date.now();
  const password = 'QaPassword123!';
  const registration = await request.post('http://127.0.0.1:8001/api/register', {
    data: { name: 'Shopping QA', email: `shopping-${suffix}@example.test`, password, password_confirmation: password },
  });
  expect(registration.ok()).toBeTruthy();
  const auth = await registration.json();
  const headers = { Authorization: `Bearer ${auth.token}` };
  const familyResponse = await request.post('http://127.0.0.1:8001/api/families', { headers, data: { name: `Shopping QA ${suffix}` } });
  expect(familyResponse.ok()).toBeTruthy();
  const family = await familyResponse.json();
  const recipeResponse = await request.post('http://127.0.0.1:8001/api/recipes', {
    headers,
    data: { name: `QA Garlic Dish ${suffix}`, instructions: 'Cook the garlic.', ingredients: [{ name: 'Garlic', quantity: '2', unit: 'pieces' }] },
  });
  expect(recipeResponse.ok()).toBeTruthy();
  const recipe = await recipeResponse.json();

  await page.addInitScript(({ token, user, familyId }) => {
    localStorage.setItem('whattocook_token', token);
    localStorage.setItem('whattocook_user', JSON.stringify(user));
    localStorage.setItem(`whattocook_active_family_${user.id}`, String(familyId));
  }, { token: auth.token, user: auth.user, familyId: family.id });

  await page.goto('/tabs/recipes');
  await page.getByLabel('Search a dish or ingredient').fill(recipe.name);
  const recipeCard = page.locator('article').filter({ hasText: recipe.name });
  await expect(recipeCard.getByRole('heading', { name: recipe.name })).toBeVisible();
  await recipeCard.getByRole('button', { name: 'Add to list' }).click();
  await expect(page.getByRole('status')).toContainText('missing ingredients added');
  await page.goto('/shopping-list');
  await expect(page.getByText('Shared with ' + family.name)).toBeVisible();
  await expect(page.getByRole('listitem').filter({ hasText: 'Garlic' })).toBeVisible();

  await page.getByLabel('Ingredient name').fill('Coconut milk');
  await page.locator('.shopping-add-form ion-select').evaluate((element: HTMLElement) => {
    (element as HTMLElement & { value: string }).value = 'cup';
    element.dispatchEvent(new CustomEvent('ionChange', { bubbles: true, detail: { value: 'cup' } }));
  });
  await page.getByRole('button', { name: 'Add item' }).click();
  await expect(page.getByRole('status')).toContainText('Item added to your shopping list.');

  const listResponse = await request.get('http://127.0.0.1:8001/api/shopping-list', { headers });
  expect(listResponse.ok()).toBeTruthy();
  const items = await listResponse.json();
  expect(items.find((item: { ingredient_name: string; family_id: number }) => item.ingredient_name === 'Garlic' && item.family_id === family.id)).toBeTruthy();
  const manualItem = items.find((item: { ingredient_name: string; family_id: number }) => item.ingredient_name === 'coconut milk' && item.family_id === family.id);
  expect(manualItem?.unit).toBe('cup');

  await Promise.all(items.filter((item: { family_id: number }) => item.family_id === family.id).map((item: { id: number }) =>
    request.delete(`http://127.0.0.1:8001/api/shopping-list/${item.id}`, { headers }),
  ));
  await request.delete(`http://127.0.0.1:8001/api/recipes/${recipe.id}`, { headers });
});
