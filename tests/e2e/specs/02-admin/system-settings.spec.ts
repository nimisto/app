import { test, expect } from '@playwright/test';
import { queryOne } from '../../helpers/db';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe('Admin: System Settings', () => {
  test('should view system settings page', async ({ page }) => {
    // /admin/settings redirects to the General section tab
    await page.goto('/admin/settings');

    // Page should load with the General section form
    const form = page.locator('form');
    await expect(form.first()).toBeVisible();

    // General fields should be visible
    await expect(page.locator('#site_name')).toBeVisible();
    await expect(page.locator('#site_support_email')).toBeVisible();

    // Section tabs should be present
    await expect(page.getByRole('link', { name: 'Accounts' })).toBeVisible();

    // Submit button should exist
    await expect(page.locator('button[type="submit"]').first()).toBeVisible();
  });

  test('should toggle registration.enabled setting', async ({ page }) => {
    // registration.enabled now lives on the Accounts tab
    await page.goto('/admin/settings/accounts');

    // Read current state of the registration.enabled checkbox
    const checkbox = page.locator('#registration_enabled');
    const wasChecked = await checkbox.isChecked();

    // Toggle it
    if (wasChecked) {
      await checkbox.uncheck();
    } else {
      await checkbox.check();
    }

    // Submit the form
    await page.locator('button[type="submit"]').first().click();

    // Should show success
    await expect(page.locator('.text-green-400').first()).toBeVisible({ timeout: 5000 });

    // Verify the setting changed in database
    const setting = await queryOne(
      "SELECT * FROM settings WHERE `key` = 'registration.enabled'",
    );
    const expectedValue = wasChecked ? '0' : '1';
    expect(setting?.value).toBe(expectedValue);

    // Toggle back to original state
    await page.goto('/admin/settings/accounts');
    const restoredCheckbox = page.locator('#registration_enabled');

    if (wasChecked) {
      await restoredCheckbox.check();
    } else {
      await restoredCheckbox.uncheck();
    }

    await page.locator('button[type="submit"]').first().click();
    await expect(page.locator('.text-green-400').first()).toBeVisible({ timeout: 5000 });

    // Verify restoration
    const restored = await queryOne(
      "SELECT * FROM settings WHERE `key` = 'registration.enabled'",
    );
    const originalValue = wasChecked ? '1' : '0';
    expect(restored?.value).toBe(originalValue);
  });
});
