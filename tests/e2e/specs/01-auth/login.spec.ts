import { test, expect } from '@playwright/test';
import { loginAsAdmin, loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute , clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';

test.describe('Login', () => {
  let activeUser: { id: number; email: string; password: string };
  let pendingUser: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    activeUser = await createTestUser({
      email: `e2e-login-active-${crypto.randomBytes(4).toString('hex')}@e2e-test.local`,
      status: 'active',
    });

    pendingUser = await createTestUser({
      email: `e2e-login-pending-${crypto.randomBytes(4).toString('hex')}@e2e-test.local`,
      status: 'pending',
    });
    // Clear email_verified_at for pending user
    await execute('UPDATE users SET email_verified_at = NULL WHERE id = ?', [pendingUser.id]);
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-login-%@e2e-test.local'`);
  });

  test('successful admin login redirects to dashboard', async ({ page }) => {
    await loginAsAdmin(page);
    expect(page.url()).toContain('/dashboard');
    await logout(page);
  });

  test('successful user login redirects away from login', async ({ page }) => {
    await loginAsUser(page, activeUser.email, activeUser.password);
    // User may be redirected to dashboard, billing, or subscription page depending on status
    expect(page.url()).not.toContain('/login');
    await logout(page);
  });

  test('invalid credentials show error message', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#_email').fill('nobody@e2e-test.local');
    await page.locator('#_password').fill('wrongpassword');
    await page.locator('button[type="submit"]').click();

    // Should stay on login page with an error
    await page.waitForURL('**/login', { timeout: 10_000 });
    // Login page uses inline error (bg-red-50), not toast
    const errorDiv = page.locator('.bg-red-50, .text-red-700');
    await expect(errorDiv.first()).toBeVisible();
  });

  test('pending (unverified) user is redirected to verification required page', async ({ page }) => {
    await page.goto('/login');
    await page.locator('#_email').fill(pendingUser.email);
    await page.locator('#_password').fill(pendingUser.password);
    await page.locator('button[type="submit"]').click();

    // Should redirect to email verification required page
    await page.waitForURL(url => {
      const path = url.pathname;
      return path.includes('email-verification') || path.includes('verify') || path.includes('pending');
    }, { timeout: 10_000 });
  });

  test('logout redirects to login page', async ({ page }) => {
    await loginAsUser(page, activeUser.email, activeUser.password);
    await logout(page);
    expect(page.url()).toContain('/login');
  });

  test('protected page redirect: after login returns to original page', async ({ page }) => {
    // Try accessing a protected settings page directly
    await page.goto('/settings/profile');

    // Should be redirected to login
    await page.waitForURL('**/login**', { timeout: 10_000 });

    // Now log in
    await page.locator('#_email').fill(activeUser.email);
    await page.locator('#_password').fill(activeUser.password);
    await page.locator('button[type="submit"]').click();

    // Should redirect back to the originally requested page
    await page.waitForURL(url => !url.pathname.includes('/login'), { timeout: 10_000 });
    expect(page.url()).toContain('/settings/profile');

    await logout(page);
  });
});
