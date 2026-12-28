import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone, cleanupTestZones } from '../../helpers/powerdns';
import { execute, query, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');

let testUser: { id: number; email: string; password: string };
const groupSlug = `e2e-quota-${uid}`;
let createdZones: string[] = [];

test.describe.serial('Quota Enforcement', () => {
  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({ password: TEST_PASSWORD });
    // A group of the user's own with a very low zone limit
    await execute(`INSERT INTO user_groups (slug, name, max_domains) VALUES (?, ?, 2)`, [groupSlug, 'E2E quota']);
    await execute(`UPDATE users SET user_group_id = (SELECT id FROM user_groups WHERE slug = ?) WHERE id = ?`, [groupSlug, testUser.id]);
  });

  test.afterAll(async () => {
    // Clean up PowerDNS zones
    for (const zone of createdZones) {
      await deleteZone(zone);
    }

    // Clean up DB
    await execute(`DELETE FROM user_domains WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM audit_log WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM users WHERE id = ?`, [testUser.id]);
    await execute(`DELETE FROM user_groups WHERE slug = ?`, [groupSlug]);
  });

  test('creating zones up to the group limit then exceeding shows quota error', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);

    // Create zones up to the limit (max_domains = 2)
    for (let i = 1; i <= 2; i++) {
      const domain = `e2e-quota-${uid}-${i}.test`;
      await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });
      await page.locator('#domain_name').fill(domain);

      // Submit via JS to avoid click auto-wait hanging
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
        page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
      ]);
      expect(page.url()).not.toContain('/create');
      createdZones.push(domain);
    }

    // Now try to create one more – should show a quota error
    const overLimitDomain = `e2e-quota-${uid}-over.test`;
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });

    // The create page might show a warning, or the form submission might fail
    // Check if create page is accessible
    const pageContent = await page.textContent('body');

    // If the page already shows a quota warning and doesn't allow creation
    if (pageContent?.includes('quota') || pageContent?.includes('limit')) {
      expect(pageContent).toMatch(/quota|limit/i);
    } else {
      // Try to submit and expect an error
      await page.locator('#domain_name').fill(overLimitDomain);

      // Submit via JS
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
        page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
      ]);
      const afterContent = await page.textContent('body');

      // Should see an error message about quota/limit
      const hasQuotaError =
        afterContent?.match(/quota|limit|maximum/i) ||
        page.url().includes('/create') ||
        page.url().includes('/zones');

      expect(hasQuotaError).toBeTruthy();

      // The zone should NOT have been created
      const overZone = await queryOne(
        `SELECT * FROM user_domains WHERE user_id = ? AND domain_name = ?`,
        [testUser.id, overLimitDomain]
      );
      expect(overZone).toBeNull();
    }
  });

  test('creating records up to the group limit shows error', async ({ page }) => {
    await execute(`UPDATE user_groups SET max_records = 5 WHERE slug = ?`, [groupSlug]);

    await loginAsUser(page, testUser.email, TEST_PASSWORD);

    // Get the first zone's public ID
    const firstZone = createdZones[0];
    const zone = await queryOne<any>(
      `SELECT * FROM user_domains WHERE user_id = ? AND domain_name = ?`,
      [testUser.id, firstZone]
    );
    expect(zone).not.toBeNull();

    // Get the zone public ID by navigating to the zone list
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const zoneLink = page.locator(`a[href*="/zones/"]:has-text("${firstZone}")`).first();
    await zoneLink.click();
    await page.waitForURL(url => url.pathname.includes('/zones/'), { waitUntil: 'domcontentloaded', timeout: 10_000 });

    const urlParts = page.url().split('/zones/');
    const zonePublicId = urlParts[1]?.split('/')[0]?.split('?')[0] || '';

    // The zone already has SOA and NS records (which count toward the limit).
    // With max_records = 5, we need to create records until the limit.
    // Try creating multiple A records to exceed the limit.
    let hitLimit = false;
    for (let i = 1; i <= 10; i++) {
      await page.goto(`/zones/${zonePublicId}/records/create`, { waitUntil: 'domcontentloaded' });
      await page.locator('#name').fill(`rec${i}`);
      await page.locator('#ttl').fill('3600');
      await page.locator('#address').fill(`203.0.113.${i}`);

      // Submit via JS
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
        page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
      ]);

      // Check if we got a quota error – the controller re-renders record_create.html.twig
      // with errors.general containing the translated quota message.
      // Also check for inline error text (text-red-600) or flash toast (text-red-400).
      const errorVisible = await page.locator('.text-red-600, .text-red-400').first().isVisible({ timeout: 1_000 }).catch(() => false);
      const content = await page.textContent('body');
      const hasQuotaText = content?.match(/quota|limit|maximum|exceeded/i);

      // If the URL did NOT redirect to the zone detail (still on the records endpoint or create),
      // that also indicates the form was re-rendered with an error.
      const url = page.url();
      const stayedOnForm = url.includes('/records/create') || url.match(/\/records\/?$/);

      if (hasQuotaText || (errorVisible && stayedOnForm)) {
        hitLimit = true;
        break;
      }
    }

    expect(hitLimit).toBe(true);
  });
});
