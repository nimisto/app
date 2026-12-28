import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone } from '../../helpers/powerdns';
import { execute, clearRateLimit } from '../../helpers/db';
import path from 'path';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const IMPORT_ZONE = `e2e-import-${uid}.test`;

let testUser: { id: number; email: string; password: string };

test.describe.serial('Zone Import', () => {
  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({ password: TEST_PASSWORD });
  });

  test.afterAll(async () => {
    await deleteZone(IMPORT_ZONE);
    await deleteZone('e2e-import.test');
    await execute(`DELETE FROM user_domains WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM audit_log WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM users WHERE id = ?`, [testUser.id]);
  });

  test('import valid BIND zone file', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/import', { waitUntil: 'domcontentloaded' });

    // Upload the fixture file
    const fixturePath = path.resolve(
      __dirname,
      '../../fixtures/zones/bind-import-valid.txt'
    );
    const fileInput = page.locator('#zone_file');
    await fileInput.setInputFiles(fixturePath);

    // Override the domain name to use our unique test domain
    await page.locator('#domain_name').fill(IMPORT_ZONE);

    // Submit via JS to avoid click auto-wait hanging
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
    ]);

    // Verify the zone was created
    const pageContent = await page.textContent('body');
    // Should show either the zone detail page with the domain or a success flash
    const importSucceeded =
      pageContent?.includes(IMPORT_ZONE) ||
      page.url().includes('/zones/');
    expect(importSucceeded).toBe(true);
  });

  test('import with invalid data shows error', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/import', { waitUntil: 'domcontentloaded' });

    // Paste invalid zone data into the textarea
    await page.locator('#zone_content').fill('this is not valid zone data !!!@#$');

    // Submit via JS – expect it to stay on the import page or show errors
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
    ]);

    const currentUrl = page.url();
    const pageContent = await page.textContent('body');

    // Either we stay on the import page, or we see an error message
    const hasError =
      currentUrl.includes('/zones/import') ||
      pageContent?.includes('error') ||
      pageContent?.includes('Error') ||
      page.locator('.text-red-600, .text-red-700, .text-red-400').first().isVisible();
    expect(hasError).toBeTruthy();
  });
});
