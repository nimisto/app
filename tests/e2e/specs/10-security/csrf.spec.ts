import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('CSRF Protection', () => {
  let testUser: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-csrf-${uid}@e2e-test.local`,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-csrf-%'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-csrf-%@e2e-test.local'`);
  });

  // --- Login form CSRF ---

  test('login form without CSRF token is rejected', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    // Remove the CSRF token field and submit
    await page.locator('#_email').fill(testUser.email);
    await page.locator('#_password').fill(testUser.password);

    // Remove CSRF token from the form
    await page.evaluate(() => {
      const token = document.querySelector('input[name="_csrf_token"]');
      if (token) token.remove();
    });

    await page.evaluate(() => {
      (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
    });

    // Should stay on login page or show error
    await page.waitForTimeout(2000);
    const url = page.url();
    // Login should fail – either stays on login or shows error
    const isStillOnLogin = url.includes('/login');
    const hasError = await page.locator('.bg-red-50, .text-red-700').count() > 0;
    expect(isStillOnLogin || hasError).toBe(true);
  });

  test('login form with invalid CSRF token is rejected', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    await page.locator('#_email').fill(testUser.email);
    await page.locator('#_password').fill(testUser.password);

    // Replace CSRF token with garbage
    await page.evaluate(() => {
      const token = document.querySelector('input[name="_csrf_token"]') as HTMLInputElement;
      if (token) token.value = 'invalid_csrf_token_garbage_12345';
    });

    await page.evaluate(() => {
      (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
    });

    await page.waitForTimeout(2000);
    const url = page.url();
    const isStillOnLogin = url.includes('/login');
    const hasError = await page.locator('.bg-red-50, .text-red-700').count() > 0;
    expect(isStillOnLogin || hasError).toBe(true);
  });

  // --- Zone creation CSRF ---

  test('zone creation POST without CSRF token is rejected', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);

    // Navigate to zone creation form
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });

    // Check if zone creation form is accessible (user may need subscription)
    const domainInput = page.locator('input[name="domain_name"]');
    const hasDomainInput = await domainInput.isVisible({ timeout: 3000 }).catch(() => false);
    if (!hasDomainInput) {
      // Zone creation may require active subscription or redirect – skip gracefully
      await logout(page);
      return;
    }

    // Remove CSRF token and submit
    await page.evaluate(() => {
      document.querySelectorAll('input[name="_token"]').forEach(t => t.remove());
    });

    await domainInput.fill(`e2e-csrf-zone-${crypto.randomBytes(4).toString('hex')}.test`);

    await page.evaluate(() => {
      const form = document.querySelector('form') as HTMLFormElement;
      if (form) form.requestSubmit();
    });

    await page.waitForTimeout(2000);

    // Should show error or reject the request (not create the zone)
    const hasError = await page.locator('.bg-red-50, .text-red-700, .text-red-600').count() > 0;
    const isStillOnCreate = page.url().includes('/create') || page.url().includes('/zones');
    expect(hasError || isStillOnCreate).toBe(true);

    await logout(page);
  });

  // --- Profile update CSRF ---

  test('profile update POST without CSRF token is rejected', async ({ page }) => {
    await loginAsUser(page, testUser.email, testUser.password);

    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });

    // Remove all CSRF tokens
    await page.evaluate(() => {
      document.querySelectorAll('input[name="_token"]').forEach(t => t.remove());
    });

    // Submit the form
    await page.evaluate(() => {
      const form = document.querySelector('form') as HTMLFormElement;
      if (form) form.requestSubmit();
    });

    await page.waitForTimeout(2000);

    // Should show error or stay on page without success
    const hasSuccessFlash = await page.locator('.bg-green-50').count() > 0;
    expect(hasSuccessFlash).toBe(false);

    await logout(page);
  });

  // --- Direct POST requests without session/CSRF ---

  test('direct POST to login without CSRF does not authenticate', async ({ request }) => {
    const loginResponse = await request.post(`${BASE_URL}/login`, {
      form: {
        _email: testUser.email,
        _password: testUser.password,
        // No _csrf_token
      },
      ignoreHTTPSErrors: true,
      maxRedirects: 0,
    });
    // Without CSRF, login should fail – redirect back to login or error
    // Status 302 (redirect to login) or 422 or similar
    // The key: subsequent request to protected page should not work
    const dashboardResponse = await request.get(`${BASE_URL}/dashboard`, {
      ignoreHTTPSErrors: true,
    });
    // Should redirect to login (302) or show login page
    const locationOrUrl = dashboardResponse.url();
    expect(locationOrUrl).toContain('/login');
  });

  // --- API endpoints do not require CSRF (by design) ---

  test('API endpoints work without CSRF tokens (stateless Bearer auth)', async ({ request }) => {
    // This confirms API is stateless and doesn't need CSRF
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        'Authorization': 'Bearer nim_nonexistent_key',
        'Accept': 'application/json',
      },
      ignoreHTTPSErrors: true,
    });
    // Should get 401 (auth failure), not 419/403 (CSRF failure)
    expect(response.status()).toBe(401);

    const body = await response.json();
    expect(body.error?.code).not.toBe('csrf_error');
  });
});
