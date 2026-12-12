import { expect, test } from '@playwright/test';

test.describe('authentication', () => {
  test('invalid login fails and a unique account can be registered', async ({ page, request }) => {
    await page.goto('/auth');

    await page.getByLabel('Email address').fill('missing-' + Date.now() + '@example.test');
    await page.getByRole('textbox', { name: 'Password', exact: true }).fill('WrongPassword123!');
    await page.getByRole('button', { name: 'Sign in', exact: true }).last().click();
    await expect(page.getByRole('alert')).toContainText(/Invalid credentials|could not/i);

    await page.getByRole('button', { name: 'Create account', exact: true }).click();
    const suffix = Date.now();
    await page.getByLabel('Your name').fill('QA User');
    await page.getByLabel('Email address').fill(`qa-${suffix}@example.test`);
    await page.getByRole('textbox', { name: 'Password', exact: true }).fill('QaPassword123!');
    await page.getByLabel('Confirm password').fill('QaPassword123!');
    await page.getByRole('button', { name: 'Create account', exact: true }).last().click();

    await expect(page).toHaveURL(/\/(onboarding|tabs\/dashboard)/);
  });

  test('protected route redirects an unauthenticated visitor', async ({ page }) => {
    await page.goto('/tabs/dashboard');
    await expect(page).toHaveURL(/\/auth$/);
  });
});
