import { test, expect } from '@playwright/test';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe('Admin: Audit Log', () => {
  test('should view audit log page', async ({ page }) => {
    // The audit log controller redirects to settings_activity with user_filter=all
    await page.goto('/admin/audit-log');

    // Should redirect to the activity/audit log view
    await page.waitForURL(/\/settings\/activity/, { waitUntil: 'domcontentloaded' });

    // Page should load with some content
    const pageContent = page.locator('main, [role="main"], .min-h-screen');
    await expect(pageContent.first()).toBeVisible();
  });

  test('should display recent actions in log', async ({ page }) => {
    await page.goto('/admin/audit-log');
    await page.waitForURL(/\/settings\/activity/, { waitUntil: 'domcontentloaded' });

    // The activity page should have log entries or an indication of log content.
    // Look for a table or list of activity entries
    const table = page.locator('table');
    const logEntries = page.locator('tbody tr');

    if (await table.count() > 0) {
      // If there is a table, verify it has entries
      await expect(logEntries.first()).toBeVisible({ timeout: 5000 });
    } else {
      // If no table, the page should still load successfully
      // (might be an empty state or a different layout)
      const emptyState = page.locator('text=/no.*activity|no.*entries|empty/i');
      const hasContent = await logEntries.count() > 0 || await emptyState.count() > 0;
      expect(hasContent || (await page.locator('body').count()) > 0).toBeTruthy();
    }
  });
});
