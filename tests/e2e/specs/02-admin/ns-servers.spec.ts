import { test, expect } from '@playwright/test';
import path from 'path';

test.use({ storageState: path.resolve(__dirname, '../../.auth/admin.json') });

test.describe('Admin: NS Groups & Servers', () => {
  test('should list NS groups', async ({ page }) => {
    await page.goto('/admin/ns-groups');

    const table = page.locator('table');
    await expect(table).toBeVisible();

    // Should have at least one NS group
    const rows = page.locator('tbody tr');
    await expect(rows.first()).toBeVisible();
  });

  test('should list NS servers', async ({ page }) => {
    await page.goto('/admin/ns-servers');

    const table = page.locator('table');
    await expect(table).toBeVisible();

    // Should have at least one NS server
    const rows = page.locator('tbody tr');
    await expect(rows.first()).toBeVisible();
  });

  test('should view NS server details', async ({ page }) => {
    await page.goto('/admin/ns-servers');

    // Click the first server name link
    const firstServerLink = page.locator('tbody tr').first().locator('a').first();
    await firstServerLink.click();

    // Should navigate to edit page
    await page.waitForURL(/\/admin\/ns-servers\/[a-zA-Z0-9]+\/edit/, { waitUntil: 'domcontentloaded' });

    // Form fields should be visible
    const nameField = page.locator('#name');
    await expect(nameField).toBeVisible();
    const nameValue = await nameField.inputValue();
    expect(nameValue).toBeTruthy();

    const hostnameField = page.locator('#hostname');
    await expect(hostnameField).toBeVisible();
    const hostnameValue = await hostnameField.inputValue();
    expect(hostnameValue).toBeTruthy();

    const ipField = page.locator('#ip_address');
    await expect(ipField).toBeVisible();
    const ipValue = await ipField.inputValue();
    expect(ipValue).toBeTruthy();
  });

  test('refuses an API address that would send the key in clear', async ({ page }) => {
    await page.goto('/admin/ns-servers/create');
    const pin = Buffer.alloc(32, 1).toString('base64');

    await page.fill('#name', 'E2E plain HTTP');
    await page.fill('#hostname', 'ns-plain.e2e-test.example');
    await page.fill('#ip_address', '203.0.113.10');
    await page.fill('#api_url', 'http://8.8.8.8:8081');
    await page.fill('#api_tls_pin', pin);
    await page.fill('#api_key', 'e2e-api-key-of-no-server');
    await page.locator('#api_url').evaluate((el: HTMLInputElement) => el.form!.requestSubmit());

    // Both fields explain themselves, and the pin is still there to correct.
    await expect(page.locator('#api_url ~ p.text-red-600')).toBeVisible();
    await expect(page.locator('#api_tls_pin ~ p.text-red-600')).toBeVisible();
    await expect(page.locator('#api_tls_pin')).toHaveValue(pin);
  });
});
