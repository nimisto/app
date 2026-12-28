import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute, getUserByEmail , clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-settings-profile-${uid}@e2e-test.local`;

test.describe.serial('Settings – Profile', () => {
  let user: { id: number; email: string; password: string };

  test.beforeAll(async () => {
    clearRateLimit();
    user = await createTestUser({
      email: TEST_EMAIL,
      name: 'Profile Test User',
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-profile-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-settings-profile-%@e2e-test.local'`);
  });

  test('view profile page with current info', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });

    // Page should load and show the profile form
    await expect(page.locator('#name')).toBeVisible();

    // Email is read-only (displayed as plain text, not an input)
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toContain(user.email);

    // Name field should contain the user's current name
    const nameInput = page.locator('#name');
    await expect(nameInput).toHaveValue('Profile Test User');

    await logout(page);
  });

  test('update name and verify change saved', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });

    const nameInput = page.locator('input[name="name"], #name');
    await nameInput.clear();
    await nameInput.fill('Updated Profile Name');

    // Submit via JS to avoid click auto-wait hanging
    await page.evaluate(() => {
      const form = document.querySelector('form') as HTMLFormElement;
      form?.requestSubmit();
    });
    await page.waitForURL(url => url.pathname.includes('/settings/profile'), {
      waitUntil: 'domcontentloaded',
      timeout: 15_000,
    });

    // Wait for success feedback (flash message)
    const flash = page.locator('.text-green-400, [data-flash="success"], .alert-success');
    await expect(flash.first()).toBeVisible({ timeout: 5000 });

    // Verify in database
    const updated = await getUserByEmail(user.email);
    expect(updated).not.toBeNull();
    expect(updated.name).toBe('Updated Profile Name');

    await logout(page);
  });

  test('change language to Russian and back', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });

    // Set language to Russian via Alpine.js customSelect programmatically.
    // The hidden input name="language" is inside the customSelect component.
    await page.evaluate(() => {
      const hiddenInput = document.querySelector('input[type="hidden"][name="language"]') as HTMLInputElement;
      if (hiddenInput) {
        hiddenInput.value = 'ru';
        const selectRoot = hiddenInput.closest('[x-data*="customSelect"]') as any;
        if (selectRoot && selectRoot._x_dataStack) {
          selectRoot._x_dataStack[0].value = 'ru';
        }
      }
    });
    await page.waitForTimeout(300);

    // Submit the form
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
      page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // Verify UI switched to Russian – look for a Russian-language element on the page
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });
    const bodyText = await page.locator('body').textContent();
    // Russian locale should show some Russian text (e.g. "Профиль", "Сохранить", "Настройки")
    expect(bodyText).toMatch(/Профиль|Сохранить|Настройки|Язык/);

    // Change back to English via Alpine.js
    await page.evaluate(() => {
      const hiddenInput = document.querySelector('input[type="hidden"][name="language"]') as HTMLInputElement;
      if (hiddenInput) {
        hiddenInput.value = 'en';
        const selectRoot = hiddenInput.closest('[x-data*="customSelect"]') as any;
        if (selectRoot && selectRoot._x_dataStack) {
          selectRoot._x_dataStack[0].value = 'en';
        }
      }
    });
    await page.waitForTimeout(300);

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 15_000 }),
      page.evaluate(() => {
        const form = document.querySelector('form') as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // Verify English is back
    await page.goto('/settings/profile', { waitUntil: 'domcontentloaded' });
    const bodyTextEn = await page.locator('body').textContent();
    expect(bodyTextEn).toMatch(/Profile|Save|Settings|Language/);

    await logout(page);
  });
});
