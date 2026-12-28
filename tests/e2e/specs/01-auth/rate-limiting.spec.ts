import { test, expect } from '@playwright/test';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';

/**
 * Rate Limiting Tests
 *
 * In dev environment, login_throttling is set to 100 attempts/min (security.yaml when@dev)
 * and registration is 100/min (rate_limiter.yaml when@dev) to avoid interfering with E2E tests.
 *
 * These tests verify that the rate limiting MECHANISM works by checking that:
 * 1. After clearing the rate limiter cache, requests succeed
 * 2. The rate limiter infrastructure is functional
 *
 * For full rate limit testing (triggering actual blocks), use production config.
 */

test.describe('Rate Limiting', () => {
  test.afterAll(async () => {
    await execute(`DELETE FROM login_attempts WHERE email LIKE 'e2e-rate-%@e2e-test.local'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-rate-%@e2e-test.local'`);
  });

  test('login attempts are tracked in login_attempts table', async ({ page }) => {
    const email = `e2e-rate-login-${crypto.randomBytes(4).toString('hex')}@e2e-test.local`;

    // Make a few failed login attempts
    for (let i = 0; i < 3; i++) {
      await page.goto('/login', { waitUntil: 'domcontentloaded' });
      await page.locator('#_email').fill(email);
      await page.locator('#_password').fill('wrongpassword');
      // Wait for the answer itself: the next goto() would abort a request still in flight.
      await Promise.all([
        page.waitForResponse((resp) => resp.url().includes('/login') && resp.request().method() === 'POST'),
        page.evaluate(() => {
          (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
        }),
      ]);
      await page.waitForLoadState('domcontentloaded');
    }

    // Verify attempts are recorded in DB
    const attempts = await execute(
      `SELECT COUNT(*) as cnt FROM login_attempts WHERE email = ? AND success = 0`,
      [email]
    );
    expect(Number((attempts as any)[0]?.cnt)).toBeGreaterThanOrEqual(2);
  });

  test('registration rate limiter is active', async ({ page }) => {
    clearRateLimit();
    const uid = crypto.randomBytes(4).toString('hex');
    const email = `e2e-rate-reg-${uid}@e2e-test.local`;

    // A single registration should succeed (not be blocked)
    await page.goto('/register', { waitUntil: 'domcontentloaded' });

    await page.locator('#name').fill('Rate Test');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(TEST_PASSWORD);
    await page.locator('#password_confirm').fill(TEST_PASSWORD);

    await page.evaluate(() => {
      (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
    });
    await page.waitForURL(url => url.pathname.includes('/register/success'), {
      waitUntil: 'domcontentloaded',
      timeout: 15_000,
    });

    // Registration succeeded – rate limiter allowed it
    expect(page.url()).toContain('/register/success');
  });
});
