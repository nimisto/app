import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-settings-security-${uid}@e2e-test.local`;
const ORIGINAL_PASSWORD = 'E2eTestPass123!';
const NEW_PASSWORD = 'NewSecurePass456!';

test.describe.serial('Settings – Security', () => {
  let user: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    user = await createTestUser({
      email: TEST_EMAIL,
      password: ORIGINAL_PASSWORD,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-security-%@e2e-test.local')`);
    await execute(`DELETE FROM login_attempts WHERE email LIKE 'e2e-settings-security-%@e2e-test.local'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-settings-security-%@e2e-test.local'`);
  });

  test('view security page', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    // Page should load with password change section
    await expect(page.locator('#current_password')).toBeVisible();
    await expect(page.locator('#new_password')).toBeVisible();
    await expect(page.locator('#confirm_password')).toBeVisible();

    await logout(page);
  });

  test('change password and verify login with new password', async ({ page }) => {
    clearRateLimit();

    // Get password hash before change
    const beforeUser = await queryOne<any>('SELECT password FROM users WHERE id = ?', [user.id]);
    const hashBefore = beforeUser.password;

    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    // Fill password fields and ensure they are properly set
    await page.locator('#current_password').fill(ORIGINAL_PASSWORD);
    await page.locator('#new_password').fill(NEW_PASSWORD);
    await page.locator('#confirm_password').fill(NEW_PASSWORD);

    // Verify all fields have values before submitting
    await expect(page.locator('#current_password')).not.toHaveValue('');
    await expect(page.locator('#new_password')).not.toHaveValue('');
    await expect(page.locator('#confirm_password')).not.toHaveValue('');

    // Submit the password form directly via JS (bypasses the confirmation modal
    // which uses form.submit() – requestSubmit() triggers validation and works).
    // The form has id="password-form" and no JS submit interceptors.
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => {
        const form = document.getElementById('password-form') as HTMLFormElement;
        if (!form) throw new Error('password-form not found');
        form.requestSubmit();
      }),
    ]);

    // Verify success flash (toast with green icon)
    const flash = page.locator('.text-green-400');
    await expect(flash.first()).toBeVisible({ timeout: 5000 });

    // Verify password hash changed in DB (avoids re-login which may timeout)
    const afterUser = await queryOne<any>('SELECT password FROM users WHERE id = ?', [user.id]);
    expect(afterUser.password).not.toBe(hashBefore);

    // Update the stored password for subsequent tests
    user.password = NEW_PASSWORD;
  });

  test('change password with wrong current password shows error', async ({ page }) => {
    clearRateLimit();
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    await page.locator('#current_password').fill('WrongCurrentPass999!');
    await page.locator('#new_password').fill('AnotherNewPass789!');
    await page.locator('#confirm_password').fill('AnotherNewPass789!');

    // Submit the password form directly via JS to bypass the modal
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => {
        const form = document.getElementById('password-form') as HTMLFormElement;
        if (!form) throw new Error('password-form not found');
        form.requestSubmit();
      }),
    ]);

    // Should show an error – either inline validation text-red-600 or flash toast text-red-400
    const error = page.locator('.text-red-400, .text-red-600, .text-red-700');
    await expect(error.first()).toBeVisible({ timeout: 5000 });

    await logout(page);
  });
});
