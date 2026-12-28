import { test, expect } from '@playwright/test';
import { execute, queryOne } from '../../helpers/db';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe.serial('Admin: User Groups', () => {
  const groupName = 'E2E Test Group';
  const groupSlug = 'e2e-test-group';

  test.afterAll(async () => {
    // Cleanup
    await execute('DELETE FROM user_groups WHERE slug = ?', [groupSlug]);
  });

  test('should list existing groups', async ({ page }) => {
    await page.goto('/admin/user-groups');

    const table = page.locator('table');
    await expect(table).toBeVisible();

    // The group new users join is always there; its name is up to the installation
    const group = await queryOne('SELECT name FROM user_groups WHERE is_default = 1');
    await expect(page.locator('tbody tr').filter({ hasText: group.name }).first()).toBeVisible();
  });

  test('should create a new user group', async ({ page }) => {
    await page.goto('/admin/user-groups/create');

    // Fill form
    await page.locator('#name').fill(groupName);
    await page.locator('#slug').fill(groupSlug);

    // Submit (Save & Close)
    await page.evaluate(() => {
      const actionInput = document.querySelector('input[name="action"]') as HTMLInputElement;
      if (actionInput) actionInput.value = 'save_and_close';
      (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
    });

    // Should redirect with success
    await page.waitForURL(/\/admin\/user-groups/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify in database
    const group = await queryOne('SELECT * FROM user_groups WHERE slug = ?', [groupSlug]);
    expect(group).not.toBeNull();
    expect(group.name).toBe(groupName);
  });

  test('should edit and then delete the group', async ({ page }) => {
    // Edit the group
    await page.goto(`/admin/user-groups/${groupSlug}/edit`);

    const nameField = page.locator('#name');
    await nameField.clear();
    await nameField.fill('E2E Test Group Updated');

    // Submit (Save & Close)
    await page.evaluate(() => {
      const actionInput = document.querySelector('input[name="action"]') as HTMLInputElement;
      if (actionInput) actionInput.value = 'save_and_close';
      (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
    });

    await page.waitForURL(/\/admin\/user-groups/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify update in database
    let group = await queryOne('SELECT * FROM user_groups WHERE slug = ?', [groupSlug]);
    expect(group.name).toBe('E2E Test Group Updated');

    // Now delete it from the list page
    await page.goto('/admin/user-groups');

    // Find the row with our group slug
    const groupRow = page.locator('tbody tr').filter({ hasText: groupSlug });
    await expect(groupRow).toBeVisible();

    // Click the actions button in the group row
    await groupRow.locator('button').first().click();

    // Click Delete from the dropdown scoped to this row's cell
    const actionCell = groupRow.locator('td').last();
    const deleteBtn = actionCell.locator('button').filter({ hasText: /delete/i });
    await deleteBtn.click();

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

    // Should redirect with success
    await page.waitForURL(/\/admin\/user-groups/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify deletion
    group = await queryOne('SELECT * FROM user_groups WHERE slug = ?', [groupSlug]);
    expect(group).toBeNull();
  });
});
