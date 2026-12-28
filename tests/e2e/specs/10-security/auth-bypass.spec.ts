import { test, expect } from '@playwright/test';
import { loginAsUser, loginAsAdmin, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';
import { hashApiKey } from '../../helpers/secrets';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('Authentication Bypass', () => {
  let regularUser: { id: number; email: string; password: string };
  let suspendedUser: { id: number; email: string; password: string };
  let cancelledUser: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();

    regularUser = await createTestUser({
      email: `e2e-authbypass-regular-${uid}@e2e-test.local`,
      status: 'active',
      role: 'user',
    });

    suspendedUser = await createTestUser({
      email: `e2e-authbypass-suspended-${uid}@e2e-test.local`,
      status: 'suspended',
    });

    cancelledUser = await createTestUser({
      email: `e2e-authbypass-cancelled-${uid}@e2e-test.local`,
      status: 'cancelled',
    });
  });

  test.afterAll(async () => {
    await cleanupApiKeys(regularUser.id);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-authbypass-%@e2e-test.local'`);
  });

  // --- Unauthenticated access to protected pages ---

  test('unauthenticated access to /dashboard redirects to /login', async ({ page }) => {
    await page.goto('/dashboard', { waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');
  });

  test('unauthenticated access to /zones redirects to /login', async ({ page }) => {
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');
  });

  test('unauthenticated access to /settings/profile redirects to /login', async ({ page }) => {
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');
  });

  test('unauthenticated access to /admin/users redirects to /login', async ({ page }) => {
    await page.goto('/admin/users', { waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');
  });

  // --- Admin panel access as regular user ---

  test('regular user accessing /admin/users gets 403', async ({ page }) => {
    await loginAsUser(page, regularUser.email, regularUser.password);

    const response = await page.goto('/admin/users', { waitUntil: 'domcontentloaded' });
    expect(response?.status()).toBe(403);

    await logout(page);
  });

  test('regular user accessing /admin/settings gets 403', async ({ page }) => {
    await loginAsUser(page, regularUser.email, regularUser.password);

    const response = await page.goto('/admin/settings', { waitUntil: 'domcontentloaded' });
    expect(response?.status()).toBe(403);

    await logout(page);
  });

  // --- Login with suspended/cancelled accounts ---

  test('suspended user cannot log in', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });
    await page.locator('#_email').fill(suspendedUser.email);
    await page.locator('#_password').fill(suspendedUser.password);
    await page.evaluate(() => {
      (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
    });

    // Should stay on login page with error
    await page.waitForURL('**/login**', { timeout: 10_000 });
    const errorDiv = page.locator('.bg-red-50, .text-red-700');
    await expect(errorDiv.first()).toBeVisible();
  });

  test('cancelled user cannot log in', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });
    await page.locator('#_email').fill(cancelledUser.email);
    await page.locator('#_password').fill(cancelledUser.password);
    await page.evaluate(() => {
      (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
    });

    await page.waitForURL('**/login**', { timeout: 10_000 });
    const errorDiv = page.locator('.bg-red-50, .text-red-700');
    await expect(errorDiv.first()).toBeVisible();
  });

  // --- Session fixation ---

  test('session ID changes after login (no session fixation)', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    // Get session cookie before login
    const cookiesBefore = await page.context().cookies();
    const sessionBefore = cookiesBefore.find(c => c.name === 'PHPSESSID' || c.name === 'NIMISTO_SESSID');
    const sessionIdBefore = sessionBefore?.value;

    // Login
    await page.locator('#_email').fill(regularUser.email);
    await page.locator('#_password').fill(regularUser.password);
    await page.evaluate(() => {
      (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
    });
    await page.waitForURL(url => !url.pathname.includes('/login'), {
      timeout: 15_000,
      waitUntil: 'domcontentloaded',
    });

    // Get session cookie after login
    const cookiesAfter = await page.context().cookies();
    const sessionAfter = cookiesAfter.find(c => c.name === 'PHPSESSID' || c.name === 'NIMISTO_SESSID');
    const sessionIdAfter = sessionAfter?.value;

    // Session ID must change after authentication
    if (sessionIdBefore && sessionIdAfter) {
      expect(sessionIdAfter).not.toBe(sessionIdBefore);
    }

    await logout(page);
  });

  // --- API without authentication ---

  test('API request without Authorization header returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  test('API request with invalid Bearer token returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: { 'Authorization': 'Bearer nim_invalid_key_12345' },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  test('API request with expired key returns 401', async ({ request }) => {
    // Create an API key with past expiration
    const plaintext = `nim_e2e_expired_${crypto.randomBytes(16).toString('hex')}`;
    const hash = hashApiKey(plaintext);

    await execute(
      `INSERT INTO api_keys (user_id, name, key_hash, key_prefix, permissions, expires_at, created_at)
       VALUES (?, 'E2E Expired Key', ?, ?, '["zones.read"]', DATE_SUB(NOW(), INTERVAL 1 DAY), NOW())`,
      [regularUser.id, hash, plaintext.substring(0, 8)]
    );

    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: { 'Authorization': `Bearer ${plaintext}` },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);

    // Cleanup
    await execute(`DELETE FROM api_keys WHERE name = 'E2E Expired Key' AND user_id = ?`, [regularUser.id]);
  });

  test('API request with revoked (deleted) key returns 401', async ({ request }) => {
    // Create an API key, then delete it
    const plaintext = `nim_e2e_revoked_${crypto.randomBytes(16).toString('hex')}`;
    const hash = hashApiKey(plaintext);

    await execute(
      `INSERT INTO api_keys (user_id, name, key_hash, key_prefix, permissions, created_at)
       VALUES (?, 'E2E Revoked Key', ?, ?, '["zones.read"]', NOW())`,
      [regularUser.id, hash, plaintext.substring(0, 8)]
    );

    // Delete the key (simulating revocation)
    await execute(`DELETE FROM api_keys WHERE name = 'E2E Revoked Key' AND user_id = ?`, [regularUser.id]);

    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: { 'Authorization': `Bearer ${plaintext}` },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  test('API request for suspended user returns 401', async ({ request }) => {
    const apiKey = await createApiKey(suspendedUser.id, { name: 'E2E Suspended User Key' });

    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: { 'Authorization': `Bearer ${apiKey}` },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);

    await cleanupApiKeys(suspendedUser.id);
  });
});
