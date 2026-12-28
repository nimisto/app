import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone } from '../../helpers/powerdns';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE = `e2e-export-${uid}.test`;

let testUser: { id: number; email: string; password: string };
let zonePublicId: string;

test.describe.serial('Zone Export', () => {
  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({ password: TEST_PASSWORD });
  });

  test.afterAll(async () => {
    await deleteZone(ZONE);
    await execute(`DELETE FROM user_domains WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM audit_log WHERE user_id = ?`, [testUser.id]);
    await execute(`DELETE FROM users WHERE id = ?`, [testUser.id]);
  });

  test('create zone for export tests', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/create', { waitUntil: 'domcontentloaded' });
    await page.locator('#domain_name').fill(ZONE);

    // Submit via JS to avoid click auto-wait hanging
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
    ]);

    // Zone creation redirects to /zones list. Find the zone and get its publicId.
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const zoneLink = page.locator(`a[href*="/zones/"]`).filter({ hasText: ZONE }).first();
    await expect(zoneLink).toBeVisible({ timeout: 5_000 });
    const href = await zoneLink.getAttribute('href');
    zonePublicId = href?.split('/zones/')[1]?.split('/')[0]?.split('?')[0] || '';
    expect(zonePublicId).toBeTruthy();
  });

  test('export zone in BIND format contains zone data', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);

    // Navigate to a page first so we can make same-origin fetch requests
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });

    // Fetch the export using page.evaluate to make an authenticated fetch request
    const result = await page.evaluate(async (pubId: string) => {
      const res = await fetch(`/zones/${pubId}/export`, {
        credentials: 'same-origin',
      });
      const text = await res.text();
      const contentType = res.headers.get('content-type') || '';
      const disposition = res.headers.get('content-disposition') || '';
      return { status: res.status, text, contentType, disposition };
    }, zonePublicId);

    expect(result.status).toBe(200);
    expect(result.contentType).toContain('text/plain');

    // BIND export should contain the zone domain name and SOA record
    expect(result.text).toContain(ZONE);
    expect(result.text).toContain('SOA');

    // Should also have Content-Disposition header with the filename
    expect(result.disposition).toContain(`${ZONE}.zone`);
  });
});
