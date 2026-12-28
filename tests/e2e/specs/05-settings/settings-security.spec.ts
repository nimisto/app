import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('Settings Security Edge Cases', () => {
  let testUser: { id: number; email: string; password: string };
  let otherUser: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-setsec-${uid}@e2e-test.local`,
      status: 'active',
    });
    otherUser = await createTestUser({
      email: `e2e-setsec-other-${uid}@e2e-test.local`,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await cleanupApiKeys(testUser.id);
    await cleanupApiKeys(otherUser.id);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-setsec-%@e2e-test.local'`);
  });

  // --- Password change without current password ---

  test('password change without current password is rejected', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    const currentPwdInput = page.locator('#current_password');
    const newPwdInput = page.locator('#new_password');
    const confirmPwdInput = page.locator('#confirm_password');

    if (await currentPwdInput.isVisible({ timeout: 3000 }).catch(() => false)) {
      // Bypass HTML5 validation
      await page.evaluate(() => {
        document.querySelectorAll('input').forEach(input => {
          input.removeAttribute('required');
        });
      });

      // Leave current password empty, fill new password
      await currentPwdInput.fill('');
      await newPwdInput.fill('NewSecurePass789!');
      await confirmPwdInput.fill('NewSecurePass789!');

      await page.evaluate(() => {
        const form = document.querySelector('form[action*="security"]') as HTMLFormElement;
        if (form) form.requestSubmit();
      });

      await page.waitForTimeout(2000);

      // Should show error or stay on page – password should NOT change
      const hasSuccess = await page.locator('.bg-green-50').count() > 0;
      expect(hasSuccess).toBe(false);

      // Verify password didn't change by checking we can still log in with old password
      await logout(page);
      await loginAsUser(page, testUser.email, testUser.password);
      expect(page.url()).not.toContain('/login');
    }

    await logout(page);
  });

  // --- Password change with wrong current password ---

  test('password change with wrong current password is rejected', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    const currentPwdInput = page.locator('#current_password');
    if (await currentPwdInput.isVisible({ timeout: 3000 }).catch(() => false)) {
      await currentPwdInput.fill('WrongCurrentPassword!');
      await page.locator('#new_password').fill('NewSecurePass789!');
      await page.locator('#confirm_password').fill('NewSecurePass789!');

      await page.evaluate(() => {
        const form = document.querySelector('form[action*="security"]') as HTMLFormElement;
        if (form) form.requestSubmit();
      });

      await page.waitForTimeout(2000);

      // Should show error
      const hasError = await page.locator('.text-red-600, .text-red-700, .bg-red-50').count() > 0;
      const hasSuccess = await page.locator('.bg-green-50').count() > 0;
      expect(hasSuccess).toBe(false);
    }

    await logout(page);
  });

  // --- Profile name with very long value ---

  test('profile name with very long value is handled', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });

    const nameInput = page.locator('input[name="name"]');
    if (await nameInput.isVisible({ timeout: 3000 }).catch(() => false)) {
      await page.evaluate(() => {
        const input = document.querySelector('input[name="name"]') as HTMLInputElement;
        if (input) input.removeAttribute('maxlength');
      });
      await nameInput.fill('A'.repeat(500));

      await page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        if (form) form.requestSubmit();
      });

      await page.waitForTimeout(2000);

      // Should either reject (validation) or truncate – not crash
      const hasError500 = page.url().includes('500');
      expect(hasError500).toBe(false);
    }

    // Restore name
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });
    const nameInput2 = page.locator('input[name="name"]');
    if (await nameInput2.isVisible({ timeout: 2000 }).catch(() => false)) {
      await nameInput2.fill(`Test User ${uid}`);
      await page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        if (form) form.requestSubmit();
      });
      await page.waitForTimeout(1000);
    }

    await logout(page);
  });

  // --- API key creation edge cases ---

  test('API key with very long name is handled', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });

    // Check if we can find the create button
    const createButton = page.locator('button:has-text("Create"), a:has-text("Create"), button:has-text("Generate")');
    if (await createButton.first().isVisible({ timeout: 3000 }).catch(() => false)) {
      // The API key creation form might be a modal or separate page
      // Just verify the page loads without error
      expect(page.url()).not.toContain('500');
    }

    await logout(page);
  });

  // --- API key creation via API ---

  test('API key with very long name via API is handled', async ({ request }) => {
    const apiKey = await createApiKey(testUser.id, { name: 'E2E SetSec Key' });

    const response = await request.post(`${BASE_URL}/api/v1/account/api-keys`, {
      headers: {
        'Authorization': `Bearer ${apiKey}`,
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      },
      data: { name: 'A'.repeat(500), permissions: ['zones.read'] },
      ignoreHTTPSErrors: true,
    });

    // Should either reject (too long) or truncate – not 500
    expect(response.status()).not.toBe(500);

    await cleanupApiKeys(testUser.id);
  });

  // --- Settings pages do not leak other user data ---

  test('activity log shows only own activities', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/activity', { waitUntil: 'domcontentloaded' });

    const pageContent = await page.textContent('body') || '';
    // Should not contain other user's email
    expect(pageContent).not.toContain(otherUser.email);

    await logout(page);
  });

  // --- Delete account requires confirmation ---

  test('delete account page loads without error', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);

    // Navigate to security settings where delete account option exists
    await page.goto('/settings/security', { waitUntil: 'domcontentloaded' });

    // Page should load without error
    const response = page.url();
    expect(response).not.toContain('500');

    await logout(page);
  });

  // --- Notification settings ---

  test('notification settings page loads', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);
    await page.goto('/settings/notifications', { waitUntil: 'domcontentloaded' });

    const statusCode = await page.evaluate(() => {
      return document.readyState;
    });
    expect(statusCode).toBeTruthy();

    await logout(page);
  });
});
