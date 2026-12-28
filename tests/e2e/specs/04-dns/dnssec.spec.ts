import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone, digServer } from '../../helpers/powerdns';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';
import { execFileSync } from 'child_process';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE = `e2e-dnssec-${uid}.test`;

let testUser: { id: number; email: string; password: string };
let zonePublicId: string;

test.describe.serial('DNSSEC', () => {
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

  test('create zone for DNSSEC tests', async ({ page }) => {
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

  test('enable DNSSEC – DS records displayed', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}/dnssec`, { waitUntil: 'domcontentloaded' });

    // DNSSEC should be disabled initially
    const disabledBadge = page.locator('span').filter({ hasText: /disabled/i });
    if (await disabledBadge.isVisible({ timeout: 3_000 }).catch(() => false)) {
      // Click the enable button via form.requestSubmit()
      const enableForm = page.locator('form[action*="dnssec/enable"]');
      await expect(enableForm).toBeVisible();
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
        enableForm.evaluate((form: HTMLFormElement) => form.requestSubmit()),
      ]);
    }

    // Verify DNSSEC is now enabled
    const enabledBadge = page.locator('span').filter({ hasText: /enabled/i });
    await expect(enabledBadge.first()).toBeVisible();

    // DS records should be displayed
    const dsSection = page.locator('h2').filter({ hasText: /DS/i });
    await expect(dsSection.first()).toBeVisible({ timeout: 5_000 });

    // DS record content should be visible
    const dsCode = page.locator('code');
    await expect(dsCode.first()).toBeVisible();
  });

  test('view DNSSEC key details', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}/dnssec`, { waitUntil: 'domcontentloaded' });

    // Should see key rotation section
    const keyRotationSection = page.locator('h2').filter({ hasText: /key/i });
    await expect(keyRotationSection.first()).toBeVisible();

    // Should see KSK and/or ZSK mentions
    const pageContent = await page.textContent('body');
    const hasKeyInfo = pageContent?.includes('KSK') || pageContent?.includes('ZSK') || pageContent?.includes('key');
    expect(hasKeyInfo).toBe(true);
  });

  test('rotating the KSK keeps both keys signing until the registrar is confirmed', async ({ page }) => {
    const post = async (action: string) => {
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
        page.locator(`form[action*="${action}"]`).evaluate((form: HTMLFormElement) => form.requestSubmit()),
      ]);
    };
    const kskCount = () => (digServer(ZONE, 'DNSKEY', true).match(/DNSKEY\t257 /g) || []).length;
    // One signature over the key set for each key that signs it.
    const signatures = () => (digServer(ZONE, 'DNSKEY', true).match(/RRSIG\tDNSKEY /g) || []).length;

    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}/dnssec`, { waitUntil: 'domcontentloaded' });
    const oldTag = await page.locator('code').first().textContent();
    expect(kskCount()).toBe(1);
    const before = signatures();

    await post('dnssec/rotate/ksk');
    expect(kskCount()).toBe(2);
    expect(signatures()).toBe(before + 1);
    // The page shows the DS record of the new key and offers no second rotation.
    expect(await page.locator('code').first().textContent()).not.toBe(oldTag);
    await expect(page.locator('form[action*="dnssec/rotate/ksk"]')).toHaveCount(0);

    await post('dnssec/ksk-complete');
    await expect(page.locator('form[action*="dnssec/ksk-complete"]')).toHaveCount(0);
    await expect(page.locator('form[action*="dnssec/rotate/ksk"]')).toHaveCount(0);
    expect(kskCount()).toBe(2);
    const rows = await queryOne(
      `SELECT COUNT(*) AS n FROM dnssec_retired_keys WHERE pdns_zone_name = ? AND key_type = 'ksk'`, [`${ZONE}.`]);
    expect(Number(rows.n)).toBe(1);

    // After the grace period the cleanup leaves the new key alone in charge.
    await execute(`UPDATE dnssec_retired_keys SET retired_at = NOW() - INTERVAL 8 DAY WHERE pdns_zone_name = ?`, [`${ZONE}.`]);
    execFileSync('docker', ['exec', '-w', '/var/www/html/nimisto', '-u', 'www-data', 'nimisto_php', 'php', 'bin/console', 'app:dns:cleanup-dnssec-keys']);
    expect(kskCount()).toBe(1);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('form[action*="dnssec/rotate/ksk"]')).toHaveCount(1);
  });

  test('disable DNSSEC – keys removed', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}/dnssec`, { waitUntil: 'domcontentloaded' });

    // Click the disable button via form.requestSubmit()
    const disableForm = page.locator('form[action*="dnssec/disable"]');
    await expect(disableForm).toBeVisible();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      disableForm.evaluate((form: HTMLFormElement) => form.requestSubmit()),
    ]);

    // Verify DNSSEC is now disabled
    const disabledBadge = page.locator('span').filter({ hasText: /disabled/i });
    await expect(disabledBadge.first()).toBeVisible();

    // DS records section should NOT be visible
    const dsCode = page.locator('code');
    const dsVisible = await dsCode.first().isVisible({ timeout: 2_000 }).catch(() => false);
    expect(dsVisible).toBe(false);
  });
});
