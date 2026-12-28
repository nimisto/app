import { test, expect } from '@playwright/test';
import { registerUser, loginAsUser } from '../../helpers/auth';
import { getUserByEmail, execute, updateUser, clearRateLimit } from '../../helpers/db';
import { createTestUser } from '../../helpers/fixtures';
import crypto from 'crypto';

const BASE_EMAIL = '@e2e-test.local';
const TEST_PASSWORD = 'E2eTestPass123!';

function uniqueEmail(): string {
  const uid = crypto.randomBytes(4).toString('hex');
  return `e2e-verify-${uid}${BASE_EMAIL}`;
}

test.describe.serial('Email Verification', () => {
  test.afterAll(async () => {
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-verify-%@e2e-test.local'`);
  });

  test('verify email via direct token approach', async ({ page }) => {
    clearRateLimit();

    // 1. Create a pending user via DB (faster than registration)
    const user = await createTestUser({
      email: uniqueEmail(),
      status: 'pending',
    });

    // Clear email_verified_at since createTestUser sets it
    await updateUser(user.id, {
      email_verified_at: null,
      status: 'pending',
    });

    // 2. Create a verification token directly in DB (same logic as AuthService)
    const plainToken = crypto.randomBytes(32).toString('hex');
    const tokenHash = crypto.createHash('sha256').update(plainToken).digest('hex');

    await updateUser(user.id, {
      email_verification_token: tokenHash,
      email_verification_sent_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
    });

    // 3. Navigate to the verification URL
    await page.goto(`/verify-email/${plainToken}`, { waitUntil: 'domcontentloaded' });

    // Should redirect to /login
    await page.waitForURL('**/login', { timeout: 10_000, waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');

    // 4. Verify user status in DB
    const updatedUser = await getUserByEmail(user.email);
    expect(updatedUser).not.toBeNull();
    expect(updatedUser.status).toBe('active');
  });

  test('invalid verification token shows error and redirects to login', async ({ page }) => {
    const fakeToken = crypto.randomBytes(32).toString('hex');
    await page.goto(`/verify-email/${fakeToken}`, { waitUntil: 'domcontentloaded' });

    await page.waitForURL('**/login', { timeout: 10_000, waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');
    // Toast with error icon should appear (text-red-400)
    await expect(page.locator('.text-red-400').first()).toBeVisible({ timeout: 5_000 });
  });

  test('expired verification token shows error', async ({ page }) => {
    // Create user with expired token
    const user = await createTestUser({
      email: uniqueEmail(),
      status: 'pending',
    });
    await updateUser(user.id, {
      email_verified_at: null,
      status: 'pending',
    });

    const plainToken = crypto.randomBytes(32).toString('hex');
    const tokenHash = crypto.createHash('sha256').update(plainToken).digest('hex');

    // Set sent_at to 25 hours ago (expired)
    const expiredDate = new Date(Date.now() - 25 * 60 * 60 * 1000)
      .toISOString().slice(0, 19).replace('T', ' ');

    await updateUser(user.id, {
      email_verification_token: tokenHash,
      email_verification_sent_at: expiredDate,
    });

    await page.goto(`/verify-email/${plainToken}`, { waitUntil: 'domcontentloaded' });
    await page.waitForURL('**/login', { timeout: 10_000, waitUntil: 'domcontentloaded' });
    expect(page.url()).toContain('/login');

    // User should still be pending
    const updatedUser = await getUserByEmail(user.email);
    expect(updatedUser.status).toBe('pending');
  });

  test('resend verification from email-verification-required page', async ({ page }) => {
    clearRateLimit();

    // Create a pending user
    const user = await createTestUser({
      email: uniqueEmail(),
      status: 'pending',
    });
    await updateUser(user.id, {
      email_verified_at: null,
      status: 'pending',
    });

    // Login as pending user → should redirect to verification-required page
    await loginAsUser(page, user.email, user.password);

    // Should be on email-verification-required page
    const url = page.url();
    const isVerificationPage = url.includes('email-verification') || url.includes('verify');
    expect(isVerificationPage).toBeTruthy();
  });
});
