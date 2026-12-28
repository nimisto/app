import { test, expect } from '@playwright/test';
import { execute, queryOne, getUserByEmail } from '../../helpers/db';
import { createTestUser } from '../../helpers/fixtures';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe.serial('Admin: User Management', () => {
  const testEmail = 'e2e-admin-user@e2e-test.local';
  const testName = 'E2E Admin Created User';
  const testPassword = 'E2eTestPass123!';
  let testUserUuid: string | null = null;

  test.afterAll(async () => {
    // Cleanup
    await execute('DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email = ?)', [testEmail]);
    await execute('DELETE FROM login_attempts WHERE email = ?', [testEmail]);
    await execute('DELETE FROM users WHERE email = ?', [testEmail]);
  });

  test('should list users with admin user visible', async ({ page }) => {
    await page.goto('/admin/users');

    const table = page.locator('table');
    await expect(table).toBeVisible();

    // Admin user should be in the table (use table-specific selector to avoid sidebar/profile matches)
    await expect(page.locator('tbody tr').filter({ hasText: 'admin@nimisto.local' }).first()).toBeVisible();
  });

  test('should create a new user via admin panel', async ({ page }) => {
    await page.goto('/admin/users/create');

    // Fill user form – IDs match the template
    await page.locator('#name').fill(testName);
    await page.locator('#email').fill(testEmail);
    await page.locator('#password').fill(testPassword);

    // Role is a custom Alpine select. The default is "user" which is what we want.
    // The hidden input name="role" has value "user" by default, so no action needed.

    // User group: set directly via JS (Alpine custom select is hard to interact with in Playwright)
    await page.evaluate(async () => {
      // Find the hidden input for user_group_id and set it to the first available group
      const hiddenInput = document.querySelector('input[name="user_group_id"]') as HTMLInputElement;
      if (hiddenInput) {
        // Get the first non-empty option value from the Alpine data
        const button = document.querySelector('#user_group_id');
        if (button) {
          const alpineData = (window as any).Alpine?.closestDataStack?.(button)?.[0];
          if (alpineData?.options?.length > 1) {
            alpineData.select(alpineData.options[1]);
          } else {
            // Fallback: set value directly
            hiddenInput.value = hiddenInput.value || '4';
          }
        }
      }
    });

    // Submit (Save & Close)
    await page.evaluate(() => {
      const actionInput = document.querySelector('input[name="action"]') as HTMLInputElement;
      if (actionInput) actionInput.value = 'save_and_close';
      (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
    });

    // Should redirect with success
    await page.waitForURL(/\/admin\/users/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify user exists in database (wait for transaction commit and session flush)
    await page.waitForTimeout(1000);
    const user = await getUserByEmail(testEmail);
    expect(user).not.toBeNull();
    expect(user.name).toBe(testName);
    expect(user.status).toBe('active');
    testUserUuid = user.uuid;
  });

  test('should edit user details', async ({ page }) => {
    expect(testUserUuid).not.toBeNull();

    await page.goto(`/admin/users/${testUserUuid}/edit`);

    // Change name
    const nameField = page.locator('#name');
    await nameField.clear();
    await nameField.fill('E2E Updated User');

    // Submit
    await page.evaluate(() => {
      const actionInput = document.querySelector('input[name="action"]') as HTMLInputElement;
      if (actionInput) actionInput.value = 'save_and_close';
      (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
    });

    await page.waitForURL(/\/admin\/users/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify in database
    const user = await getUserByEmail(testEmail);
    expect(user.name).toBe('E2E Updated User');
  });

  test('should suspend user', async ({ page }) => {
    expect(testUserUuid).not.toBeNull();

    // Search for the test user to ensure they appear in the list
    await page.goto(`/admin/users?search=${encodeURIComponent(testEmail)}`);

    // Find the row for our test user
    const userRow = page.locator('tbody tr').filter({ hasText: testEmail });
    await expect(userRow).toBeVisible({ timeout: 5000 });

    // Open actions dropdown – click the three-dot button in the last td cell
    const actionCell = userRow.locator('td').last();
    await actionCell.locator('button').first().click();

    // Wait for dropdown and click Suspend
    const suspendBtn = actionCell.locator('[popover] button').filter({ hasText: /suspend/i });
    await expect(suspendBtn).toBeVisible({ timeout: 3000 });
    await suspendBtn.click();

    // Suspend dialog appears - find and click the visible submit button
    await page.waitForTimeout(500);
    const allSubmitBtns = page.locator('.fixed.inset-0.z-50 button[type="submit"]');
    const suspendBtnCount = await allSubmitBtns.count();
    for (let i = 0; i < suspendBtnCount; i++) {
      if (await allSubmitBtns.nth(i).isVisible()) {
        await allSubmitBtns.nth(i).click();
        break;
      }
    }

    // Should show success
    await page.waitForURL(/\/admin\/users/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify in database
    const user = await getUserByEmail(testEmail);
    expect(user.status).toBe('suspended');
  });

  test('should resume suspended user', async ({ page }) => {
    expect(testUserUuid).not.toBeNull();

    // Search for the test user to ensure they appear in the list
    await page.goto(`/admin/users?search=${encodeURIComponent(testEmail)}`);

    // Find the row for our test user
    const userRow = page.locator('tbody tr').filter({ hasText: testEmail });
    await expect(userRow).toBeVisible({ timeout: 5000 });

    // Open actions dropdown – click the three-dot button in the last td cell
    const actionCell2 = userRow.locator('td').last();
    await actionCell2.locator('button').first().click();

    // Wait for the dropdown to become visible and click Resume/Reactivate
    const resumeBtn = actionCell2.locator('[popover] button').filter({ hasText: /resume|reactivate/i });
    await expect(resumeBtn).toBeVisible({ timeout: 3000 });
    await resumeBtn.click();

    // Confirm resume in dialog – find the visible submit button
    await page.waitForTimeout(500);
    const allResumeBtns = page.locator('.fixed.inset-0.z-50 button[type="submit"]');
    const resumeBtnCount = await allResumeBtns.count();
    for (let i = 0; i < resumeBtnCount; i++) {
      if (await allResumeBtns.nth(i).isVisible()) {
        await allResumeBtns.nth(i).click();
        break;
      }
    }

    // Should show success
    await page.waitForURL(/\/admin\/users/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify in database
    const user = await getUserByEmail(testEmail);
    expect(user.status).toBe('active');
  });

  test('should delete user', async ({ page }) => {
    expect(testUserUuid).not.toBeNull();

    // Search for the test user to ensure they appear in the list
    await page.goto(`/admin/users?search=${encodeURIComponent(testEmail)}`);

    // Find the row for our test user
    const userRow = page.locator('tbody tr').filter({ hasText: testEmail });
    await expect(userRow).toBeVisible({ timeout: 5000 });

    // Open actions dropdown – click the three-dot button in the last td cell
    const actionCell3 = userRow.locator('td').last();
    await actionCell3.locator('button').first().click();

    // Wait for dropdown and click Delete
    const deleteBtn = actionCell3.locator('[popover] button').filter({ hasText: /delete/i });
    await expect(deleteBtn).toBeVisible({ timeout: 3000 });
    await deleteBtn.click();

    // Confirm deletion in dialog – type the email to confirm, then click submit
    await page.waitForTimeout(500);
    // Find the visible text input in the confirm dialog and type the email
    const allConfirmInputs = page.locator('.fixed.inset-0.z-50 input[type="text"]');
    const inputCount = await allConfirmInputs.count();
    for (let i = 0; i < inputCount; i++) {
      if (await allConfirmInputs.nth(i).isVisible()) {
        await allConfirmInputs.nth(i).fill(testEmail);
        break;
      }
    }
    // Click the visible submit button
    const allDeleteBtns = page.locator('.fixed.inset-0.z-50 button[type="submit"]');
    const deleteBtnCount = await allDeleteBtns.count();
    for (let i = 0; i < deleteBtnCount; i++) {
      if (await allDeleteBtns.nth(i).isVisible()) {
        await allDeleteBtns.nth(i).click();
        break;
      }
    }

    // Should show success
    await page.waitForURL(/\/admin\/users/, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine to render the toast

    // Verify in database
    await page.waitForTimeout(500);
    const user = await getUserByEmail(testEmail);
    expect(user).toBeNull();
  });
});
