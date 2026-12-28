import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { zoneExists, deleteZone, cleanupTestZones } from '../../helpers/powerdns';
import { execute, query, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE1 = `e2e-zone1-${uid}.test`;
const ZONE2 = `e2e-zone2-${uid}.test`;

let testUser: { id: number; email: string; password: string };
let zone1PublicId: string;
let zone2PublicId: string;

test.describe.serial('Zone CRUD', () => {
  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({ password: TEST_PASSWORD });
  });

  test.afterAll(async () => {
    // Clean up PowerDNS zones
    await deleteZone(ZONE1);
    await deleteZone(ZONE2);

    // Clean up DB
    await execute(`DELETE FROM user_domains WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM audit_log WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM users WHERE id = ?`, [testUser.id]);
  });

  test('create a new zone', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });

    await page.locator('#domain_name').fill(ZONE1);

    // Submit and wait for redirect to zone detail page
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
    ]);

    // Zone creation redirects to /zones list. Find the zone link and get its publicId.
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const zoneLink = page.locator(`a[href*="/zones/"]`).filter({ hasText: ZONE1 }).first();
    await expect(zoneLink).toBeVisible({ timeout: 5_000 });
    const href = await zoneLink.getAttribute('href');
    zone1PublicId = href?.split('/zones/')[1]?.split('/')[0]?.split('?')[0] || '';
  });

  test('zone appears in zone list', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });

    const zoneLink = page.locator(`a:has-text("${ZONE1}")`);
    await expect(zoneLink.first()).toBeVisible();
  });

  test('view zone details shows SOA and NS records', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);

    // Navigate to zone via the list
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const zoneLink = page.locator(`a[href*="/zones/"]:has-text("${ZONE1}")`).first();
    await zoneLink.click();
    await page.waitForURL(url => url.pathname.includes('/zones/'), { waitUntil: 'domcontentloaded', timeout: 10_000 });

    // SOA record should be shown in the records table
    const soaRecord = page.locator('td:has-text("SOA")');
    await expect(soaRecord.first()).toBeVisible();

    // NS records should be shown (either in records table or nameservers card)
    const pageContent = await page.textContent('body');
    const hasNS = pageContent?.includes('NS') || false;
    expect(hasNS).toBe(true);
  });

  test('zone exists in PowerDNS', async () => {
    const exists = await zoneExists(ZONE1);
    expect(exists).toBe(true);
  });

  test('search zones by name', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });

    // Use the search input
    const searchInput = page.locator('input[name="search"]');
    await searchInput.fill(ZONE1);
    await searchInput.press('Enter');

    // Wait for the page to reload with search results
    await page.waitForURL(url => url.pathname.includes('/zones') && url.search.includes('search'), { waitUntil: 'domcontentloaded', timeout: 10_000 });

    // The zone should appear in the results
    const zoneLink = page.locator(`a:has-text("${ZONE1}")`);
    await expect(zoneLink.first()).toBeVisible();
  });

  test('create second zone increases zone count', async ({ page }) => {
    // Count zones before
    const zonesBefore = await query(
      `SELECT COUNT(*) as cnt FROM user_domains WHERE user_id = ?`,
      [testUser.id]
    );
    const countBefore = zonesBefore[0].cnt;

    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });

    await page.locator('#domain_name').fill(ZONE2);

    // Submit via JS to avoid click auto-wait hanging on zone creation + redirect
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
    ]);

    // Get publicId from zone list
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const zone2Link = page.locator(`a[href*="/zones/"]`).filter({ hasText: ZONE2 }).first();
    const href2 = await zone2Link.getAttribute('href');
    zone2PublicId = href2?.split('/zones/')[1]?.split('/')[0]?.split('?')[0] || '';

    // Verify count increased
    const zonesAfter = await query(
      `SELECT COUNT(*) as cnt FROM user_domains WHERE user_id = ?`,
      [testUser.id]
    );
    expect(zonesAfter[0].cnt).toBe(countBefore + 1);
  });

  test('delete a zone removes it from list', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);

    // Navigate to zone2 detail page
    await page.goto(`/zones/${zone2PublicId}`, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(1000); // Wait for Alpine.js

    // Submit the delete form directly via POST (bypass the modal UI)
    // The form action is /zones/{publicId}/delete with _token CSRF
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate((pubId) => {
        // Find the delete form – it's inside the confirm_action dialog
        const forms = document.querySelectorAll('form');
        for (const form of forms) {
          if (form.action.includes('/delete') && form.action.includes(pubId)) {
            form.requestSubmit();
            return;
          }
        }
        // Fallback: submit via fetch
        const csrfInput = document.querySelector(`form[action*="${pubId}/delete"] input[name="_token"]`) as HTMLInputElement;
        if (csrfInput) {
          const formData = new FormData();
          formData.set('_token', csrfInput.value);
          fetch(`/zones/${pubId}/delete`, { method: 'POST', body: formData })
            .then(() => window.location.href = '/zones');
        }
      }, zone2PublicId),
    ]);

    // Should be back on zone list, zone2 gone
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const pageContent = await page.textContent('body');
    expect(pageContent).not.toContain(ZONE2);
  });

  test('deleted zone is removed from PowerDNS', async () => {
    // Wait briefly for async cleanup
    await new Promise(resolve => setTimeout(resolve, 2_000));

    const exists = await zoneExists(ZONE2);
    expect(exists).toBe(false);
  });

  test('NS group selector stays visible when the zone type is slave', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });

    const slaveRadio = page.locator('#type_slave');
    test.skip(await slaveRadio.count() === 0, 'plan does not include slave zones');

    const nsGroupControl = page.locator('button#ns_group_id');
    await expect(nsGroupControl).toBeVisible();

    await slaveRadio.check();

    // The regression: the whole NS-group block used to sit inside a master-only
    // Alpine template, so it left the DOM here and nothing was submitted.
    await expect(nsGroupControl).toBeVisible();
    await expect(page.locator('input[name="ns_group_id"]')).toHaveCount(1);
  });
});
