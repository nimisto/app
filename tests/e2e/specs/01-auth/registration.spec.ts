import { test, expect } from '@playwright/test';
import { registerUser } from '../../helpers/auth';
import { getUserByEmail, execute } from '../../helpers/db';
import crypto from 'crypto';
import { execSync } from 'child_process';

const BASE_EMAIL = '@e2e-test.local';
const TEST_PASSWORD = 'E2eTestPass123!';

function uniqueEmail(prefix = 'reg'): string {
  const uid = crypto.randomBytes(4).toString('hex');
  return `e2e-${prefix}-${uid}${BASE_EMAIL}`;
}

function clearRateLimit() {
  try {
    execSync('docker exec nimisto_php php bin/console cache:pool:clear cache.rate_limiter --no-ansi 2>/dev/null', { timeout: 10_000 });
  } catch {}
}

/**
 * Submit form bypassing HTML5 validation and wait for server response.
 */
async function submitFormBypassValidation(page: any) {
  await page.evaluate(() => {
    document.querySelectorAll('[required]').forEach((el: Element) => el.removeAttribute('required'));
    document.querySelectorAll('[minlength]').forEach((el: Element) => el.removeAttribute('minlength'));
    document.querySelectorAll('input[type="email"]').forEach((el: Element) => el.setAttribute('type', 'text'));
  });

  await Promise.all([
    page.waitForResponse((resp: any) => resp.url().includes('/register') && resp.request().method() === 'POST'),
    page.locator('button[type="submit"]').click({ noWaitAfter: true }),
  ]);
  // Wait for redirect response to load
  await page.waitForLoadState('domcontentloaded');
}

test.describe('Registration', () => {
  test.beforeEach(() => {
    clearRateLimit();
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-reg-%@e2e-test.local'`);
  });

  test('successful registration redirects to /register/success', async ({ page }) => {
    const email = uniqueEmail();

    await registerUser(page, {
      name: 'Test User',
      email,
      password: TEST_PASSWORD,
    });

    expect(page.url()).toContain('/register/success');

    const user = await getUserByEmail(email);
    expect(user).not.toBeNull();
    expect(user.status).toBe('pending');
  });

  test('validation: empty fields show errors', async ({ page }) => {
    await page.goto('/register');

    await submitFormBypassValidation(page);

    await expect(page.locator('p.text-red-600').first()).toBeVisible({ timeout: 5_000 });
  });

  test('validation: invalid email format', async ({ page }) => {
    await page.goto('/register');

    await page.locator('#name').fill('Test User');
    await page.locator('#email').fill('not-an-email');
    await page.locator('#password').fill(TEST_PASSWORD);
    await page.locator('#password_confirm').fill(TEST_PASSWORD);

    await submitFormBypassValidation(page);

    await expect(page.locator('p.text-red-600').first()).toBeVisible({ timeout: 5_000 });
  });

  test('validation: weak password (too short)', async ({ page }) => {
    await page.goto('/register');

    await page.locator('#name').fill('Test User');
    await page.locator('#email').fill(uniqueEmail());
    await page.locator('#password').fill('abc');
    await page.locator('#password_confirm').fill('abc');

    await submitFormBypassValidation(page);

    await expect(page.locator('p.text-red-600').first()).toBeVisible({ timeout: 5_000 });
  });

  test('validation: password mismatch', async ({ page }) => {
    await page.goto('/register');

    await page.locator('#name').fill('Test User');
    await page.locator('#email').fill(uniqueEmail());
    await page.locator('#password').fill(TEST_PASSWORD);
    await page.locator('#password_confirm').fill('DifferentPass123!');

    // The page itself refuses to submit, so there is no server response to wait for.
    await page.locator('button[type="submit"]').click({ noWaitAfter: true });

    await expect(page.getByText('Passwords do not match')).toBeVisible({ timeout: 5_000 });
    expect(page.url()).toContain('/register');
  });

  test('duplicate email still redirects to success (anti-enumeration)', async ({ page }) => {
    clearRateLimit();
    const email = uniqueEmail();

    // Register the first time
    await registerUser(page, {
      name: 'First User',
      email,
      password: TEST_PASSWORD,
    });
    expect(page.url()).toContain('/register/success');

    // Register again with the same email
    clearRateLimit();
    await registerUser(page, {
      name: 'Duplicate User',
      email,
      password: TEST_PASSWORD,
    });
    expect(page.url()).toContain('/register/success');
  });
});
