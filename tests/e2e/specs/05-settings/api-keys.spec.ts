import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { execute , clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-settings-apikeys-${uid}@e2e-test.local`;

test.describe.serial('Settings – API Keys', () => {
  let user: { id: number; email: string; password: string };
  const keyName = `E2E Test Key ${uid}`;

  test.beforeAll(async () => {
    clearRateLimit();
    user = await createTestUser({
      email: TEST_EMAIL,
      status: 'active',
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-apikeys-%@e2e-test.local')`);
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-settings-apikeys-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-settings-apikeys-%@e2e-test.local'`);
  });

  test('view API keys page (empty initially)', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });

    // Page should load successfully
    await expect(page).toHaveURL(/\/settings\/api-keys/);

    // Should show empty state or the key list area
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toMatch(/API|key/i);

    await logout(page);
  });

  test('the dialog closes by Cancel, Escape and a click beside it, not by a text selection', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/api-keys');
    const open = page.locator('button[commandfor="create-api-key-dialog"]').first();
    const dialog = page.locator('#create-api-key-dialog');

    await open.click();
    await expect(dialog).toBeVisible();
    await dialog.locator('button[command="close"]').click();
    await expect(dialog).toBeHidden();

    await open.click();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();

    // A selection that starts in the field and ends outside keeps the form.
    await open.click();
    await dialog.locator('#name').fill('kept');
    const box = (await dialog.locator('#name').boundingBox())!;
    await page.mouse.move(box.x + 20, box.y + box.height / 2);
    await page.mouse.down();
    await page.mouse.move(5, box.y);
    await page.mouse.up();
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#name')).toHaveValue('kept');

    await page.mouse.click(5, 300);
    await expect(dialog).toBeHidden();

    await logout(page);
  });

  test('create new API key – key displayed once', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });

    await page.locator('button[commandfor="create-api-key-dialog"]').first().click();
    const dialog = page.locator('#create-api-key-dialog');
    await expect(dialog).toBeVisible();

    // Fill in key name inside the dialog form
    const nameInput = dialog.locator('input[name="name"]');
    await nameInput.fill(keyName);

    // Check at least one permission checkbox
    const firstPerm = dialog.locator('input[type="checkbox"][name="permissions[]"]').first();
    if (await firstPerm.isVisible({ timeout: 2_000 }).catch(() => false)) {
      await firstPerm.check();
    }

    // Submit the form inside the dialog – navigates to create endpoint and redirects back
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      dialog.locator('form').evaluate((form: HTMLFormElement) => form.requestSubmit()),
    ]);

    // After creation, the key reveal modal shows the key in a <code> element
    const keyDisplay = page.locator('code');
    await expect(keyDisplay.first()).toBeVisible({ timeout: 5000 });

    await logout(page);
  });

  test('list API keys – new key appears', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });

    // The newly created key name should appear in the list
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).toContain(keyName);

    await logout(page);
  });

  test('revoke API key – removed from list', async ({ page }) => {
    await loginAsUser(page, user.email, user.password);
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });

    // Find the revoke button for the test key in its table row.
    // The revoke button dispatches open-modal event for the confirm_dialog.
    const keyRow = page.locator('tr').filter({ hasText: keyName });
    const revokeBtn = keyRow.locator('button').filter({ hasText: /revoke/i });
    await revokeBtn.first().click();

    // Wait for the confirm_dialog modal to appear (no text input needed – confirm_text not set).
    // The modal has a form with a submit button.
    const confirmSubmit = page.locator('.fixed form button[type="submit"]');
    await expect(confirmSubmit.first()).toBeVisible({ timeout: 5_000 });

    // Submit the revoke form inside the modal
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => {
        // Find the visible confirm dialog form (action contains /api-keys/)
        const forms = document.querySelectorAll('.fixed form[action*="/api-keys/"]');
        const form = forms[forms.length - 1] as HTMLFormElement;
        form?.requestSubmit();
      }),
    ]);

    // Verify the key is no longer in the list
    await page.goto('/settings/api-keys', { waitUntil: 'domcontentloaded' });
    const pageContent = await page.locator('body').textContent();
    expect(pageContent).not.toContain(keyName);

    await logout(page);
  });
});
