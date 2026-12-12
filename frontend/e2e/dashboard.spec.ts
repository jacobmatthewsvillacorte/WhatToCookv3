import { expect, test } from '@playwright/test';

test('dashboard renders a seeded session and refreshes its overview', async ({ page, request }) => {
  const suffix = Date.now();
  const password = 'QaPassword123!';
  const registration = await request.post('http://127.0.0.1:8001/api/register', {
    data: {
      name: 'Dashboard QA',
      email: `dashboard-${suffix}@example.test`,
      password,
      password_confirmation: password,
    },
  });
  expect(registration.ok()).toBeTruthy();
  const auth = await registration.json();

  await page.addInitScript(({ token, user }) => {
    localStorage.setItem('whattocook_token', token);
    localStorage.setItem('whattocook_user', JSON.stringify(user));
  }, { token: auth.token, user: auth.user });

  await page.goto('/tabs/dashboard');
  await expect(page.getByRole('heading', { name: /What’s happening in your kitchen today/i })).toBeVisible();
  await expect(page.getByRole('link', { name: /Personal pantry/ })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Refresh dashboard' })).toBeVisible();
  await page.getByRole('button', { name: 'Refresh dashboard' }).click();
  await expect(page.getByRole('heading', { name: /Recommended for your household/i })).toBeVisible();
});
