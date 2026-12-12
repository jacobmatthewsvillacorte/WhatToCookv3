import { expect, test } from '@playwright/test';

test('pantry add flow writes and read-backs a unique item', async ({ page, request }) => {
  test.setTimeout(60_000);
  const suffix = Date.now();
  const email = `pantry-${suffix}@example.test`;
  const password = 'QaPassword123!';
  const itemName = 'rice';

  const registration = await request.post('http://127.0.0.1:8001/api/register', {
    data: { name: 'Pantry QA', email, password, password_confirmation: password },
  });
  expect(registration.ok()).toBeTruthy();
  const auth = await registration.json();

  await page.addInitScript(({ token, user }) => {
    localStorage.setItem('whattocook_token', token);
    localStorage.setItem('whattocook_user', JSON.stringify(user));
  }, { token: auth.token, user: auth.user });

  await page.goto('/tabs/pantry');
  await expect(page.getByRole('heading', { name: 'Pantry', exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Add ingredient' }).click();
  await page.getByLabel('Ingredient name').fill(itemName);
  await page.getByLabel('Quantity').fill('2');
  await page.locator('.form-row ion-select').evaluate((element: HTMLElement) => {
    (element as HTMLElement & { value: string }).value = 'kg';
    element.dispatchEvent(new CustomEvent('ionChange', { bubbles: true, detail: { value: 'kg' } }));
  });
  await page.getByRole('button', { name: 'Review & add' }).click();
  await expect(page.getByText('Confirm pantry details')).toBeVisible();
  await page.getByRole('button', { name: 'Confirm & add' }).click();
  await expect(page.getByRole('heading', { name: itemName })).toBeVisible();

  const pantry = await request.get('http://127.0.0.1:8001/api/pantry', {
    headers: { Authorization: `Bearer ${auth.token}` },
  });
  expect(pantry.ok()).toBeTruthy();
  const payload = await pantry.json();
  const saved = payload.find((item: { name: string }) => item.name.toLowerCase() === itemName.toLowerCase());
  expect(saved).toBeTruthy();

  await request.delete(`http://127.0.0.1:8001/api/pantry/${saved.id}`, {
    headers: { Authorization: `Bearer ${auth.token}` },
  });
});
