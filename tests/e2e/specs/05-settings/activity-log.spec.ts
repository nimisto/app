import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute , clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-settings-activity-${uid}@e2e-test.local`;

test.describe.serial('Settings – Activity Log', () => {
  let user: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    user = await createTestUser({
      email: TEST_EMAIL,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-activity-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-settings-activity-%@e2e-test.local'`);
  });

  test('view activity log page', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/activity', { waitUntil: 'domcontentloaded' });

    await expect(page).toHaveURL(/\/settings\/activity/);
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toMatch(/activity|log|history/i);

    await logout(page);
  });

  test('login action appears in activity log', async ({ page }) => {
    // Login generates an audit log entry
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/activity', { waitUntil: 'domcontentloaded' });

    // The activity log should contain a login entry
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toMatch(/login|sign.?in|auth/i);

    await logout(page);
  });
});
