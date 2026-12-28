import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute , clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-settings-notif-${uid}@e2e-test.local`;

test.describe('Settings – Notifications', () => {
  let user: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    user = await createTestUser({
      email: TEST_EMAIL,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-notif-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-settings-notif-%@e2e-test.local'`);
  });

  test('view notification preferences page', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/notifications', { waitUntil: 'domcontentloaded' });

    await expect(page).toHaveURL(/\/settings\/notifications/);

    // Page should show notification preference controls (checkboxes, toggles, etc.)
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toMatch(/notification|email|alert|preference/i);

    await logout(page);
  });
});
