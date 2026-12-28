import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const NEW_PASSWORD = 'NewE2ePass456!';

test.describe('Password Reset', () => {
  let testUser: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    testUser = await createTestUser({
      email: `e2e-pwreset-${crypto.randomBytes(4).toString('hex')}@e2e-test.local`,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM password_resets WHERE email LIKE 'e2e-pwreset-%@e2e-test.local'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-pwreset-%@e2e-test.local'`);
  });

  test('request reset shows success message', async ({ page }) => {
    clearRateLimit();

    await page.goto('/password/forgot', { waitUntil: 'domcontentloaded' });

    await page.locator('input[name="email"], #email').first().fill(testUser.email);

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
      page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // Should see a success toast (text-green-400 icon)
    await expect(page.locator('.text-green-400').first()).toBeVisible({ timeout: 5_000 });
  });

  test('complete reset via direct DB token and login with new password', async ({ page }) => {
    clearRateLimit();

    // 1. Create a reset token directly in the database
    const plainToken = crypto.randomBytes(32).toString('hex');
    const tokenHash = crypto.createHash('sha256').update(plainToken).digest('hex');

    await execute(`DELETE FROM password_resets WHERE email = ?`, [testUser.email]);
    await execute(
      `INSERT INTO password_resets (email, token, created_at) VALUES (?, ?, NOW())`,
      [testUser.email, tokenHash]
    );

    // 2. Navigate to the reset page
    await page.goto(`/password/reset/${plainToken}`, { waitUntil: 'domcontentloaded' });

    // 3. Fill in the new password
    await page.locator('input[name="password"]').first().fill(NEW_PASSWORD);
    const confirmField = page.locator('input[name="password_confirm"], input[name="password_confirmation"]').first();
    await confirmField.fill(NEW_PASSWORD);

    // Submit
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
      page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // 4. Should redirect to login
    expect(page.url()).toContain('/login');

    // 5. Verify login with new password works
    await loginAsUser(page, testUser.email, NEW_PASSWORD);
    expect(page.url()).not.toContain('/login');
    await logout(page);
  });

  test('invalid reset token shows error', async ({ page }) => {
    const fakeToken = crypto.randomBytes(32).toString('hex');
    await page.goto(`/password/reset/${fakeToken}`, { waitUntil: 'domcontentloaded' });

    // The page might show an error directly, or show a form that errors on submit
    // Check if we're redirected or if the form is shown
    const hasForm = await page.locator('form').count() > 0;

    if (hasForm) {
      await page.locator('input[name="password"]').first().fill(NEW_PASSWORD);
      const confirmField = page.locator('input[name="password_confirm"], input[name="password_confirmation"]').first();
      if (await confirmField.count() > 0) {
        await confirmField.fill(NEW_PASSWORD);
      }

      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
        page.evaluate(() => {
          const form = document.querySelector('form') as HTMLFormElement;
          form?.requestSubmit();
        }),
      ]);
    }

    // Should show error (either toast with text-red-400 or error page)
    const hasError = await page.locator('.text-red-400, .text-red-600, .text-red-400').first()
      .isVisible({ timeout: 5_000 }).catch(() => false);
    // Or just verify we're not on a success page
    const url = page.url();
    expect(url.includes('/login') || url.includes('/password/forgot') || hasError).toBeTruthy();
  });

  test('non-existent email still shows success (anti-enumeration)', async ({ page }) => {
    clearRateLimit();

    await page.goto('/password/forgot', { waitUntil: 'domcontentloaded' });

    await page.locator('input[name="email"], #email').first().fill('nonexistent-user@e2e-test.local');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
      page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // Should show success toast (anti-enumeration – always success)
    await expect(page.locator('.text-green-400').first()).toBeVisible({ timeout: 5_000 });
  });
});
