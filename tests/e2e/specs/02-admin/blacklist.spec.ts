import { test, expect } from '@playwright/test';
import { execute, queryOne } from '../../helpers/db';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe.serial('Admin: Blacklist', () => {
  const testDomain = 'e2e-blocked.test';

  test.afterAll(async () => {
    // Cleanup
    await execute('DELETE FROM dns_blacklist WHERE domain_pattern LIKE ?', [`%${testDomain}%`]);
  });

  test('should list blacklist entries', async ({ page }) => {
    await page.goto('/admin/blacklist');

    // Page should load successfully - either showing the table or the empty state
    const pageTitle = page.locator('h1, h2, h3');
    await expect(pageTitle.first()).toBeVisible();
  });

  test('should add domain to blacklist', async ({ page }) => {
    await page.goto('/admin/blacklist');

    // Click the Add button – it uses command="show-modal" to open a <dialog>
    const addButton = page.locator('button[commandfor="add-blacklist-dialog"], [command="show-modal"][commandfor="add-blacklist-dialog"]').first();
    if (await addButton.count() === 0) {
      // Empty state – the action button might be different
      const emptyAction = page.locator('[commandfor="add-blacklist-dialog"]').first();
      await emptyAction.click();
    } else {
      await addButton.click();
    }

    // Wait for the <dialog> to be visible
    const dialog = page.locator('dialog#add-blacklist-dialog');
    await expect(dialog).toBeVisible({ timeout: 5000 });

    // Fill patterns textarea
    await dialog.locator('#patterns').fill(testDomain);

    // Fill reason
    await dialog.locator('#reason').fill('E2E test entry');

    // Submit
    await dialog.locator('button[type="submit"]').click();

    // Should redirect with success
    await page.waitForURL(/\/admin\/blacklist/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify the entry appears in the table
    await expect(page.locator('tbody tr').filter({ hasText: testDomain }).first()).toBeVisible();
  });

  test('should remove domain from blacklist', async ({ page }) => {
    await page.goto('/admin/blacklist');

    // Find the row with our test domain
    const domainRow = page.locator('tbody tr').filter({ hasText: testDomain });
    await expect(domainRow).toBeVisible();

    // Click the delete button in that row (it dispatches open-modal event)
    const deleteButton = domainRow.locator('button.text-red-600');
    await deleteButton.click();

    // Wait for confirm dialog and click the visible Delete button
    await page.waitForTimeout(500); // Wait for Alpine transition
    const allSubmitBtns = page.locator('.fixed.inset-0.z-50 button[type="submit"]');
    const count = await allSubmitBtns.count();
    for (let i = 0; i < count; i++) {
      if (await allSubmitBtns.nth(i).isVisible()) {
        await allSubmitBtns.nth(i).click();
        break;
      }
    }

    // Should show success
    await page.waitForURL(/\/admin\/blacklist/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify domain is no longer in the table
    await expect(page.locator('tbody tr').filter({ hasText: testDomain })).toHaveCount(0);
  });
});
