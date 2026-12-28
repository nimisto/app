import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone, digServer } from '../../helpers/powerdns';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE = `e2e-alias-${uid}.test`;
const TARGET = `e2e-target-${uid}.test`;

let testUser: { id: number; email: string; password: string };

/**
 * ALIAS and DNAME through a zone file: the import validates each record, and the name server
 * answers for both types.
 */
test.describe.serial('ALIAS and DNAME', () => {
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

  test('the import refuses a private address and names it', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones/import', { waitUntil: 'domcontentloaded' });
    await page.locator('[name="domain_name"]').fill(ZONE);
    await page.locator('[name="zone_content"]').evaluate((el: HTMLTextAreaElement, value) => { el.value = value; }, [
      'www IN A 203.0.113.5',
      'intra IN A 10.0.0.1',
      `apex IN ALIAS ${TARGET}.`,
      'old IN DNAME example.net.',
      'k1._domainkey IN CNAME k1._domainkey.mail.example.net.',
      'sub IN DS 12345 13 2 3807CEFA84E58BAD3692F1E1B00E71D4 F5B1ADC48B9252E9F2E8B4EED05E7284',
      '@ IN CAA 0 issue "letsencrypt.org; validationmethods=dns-01"',
    ].join('\n'));
    await Promise.all([
      page.waitForURL(/\/zones\/[a-zA-Z0-9]+$/, { timeout: 30_000 }),
      page.locator('form[action*="import"], form:has([name="zone_content"])').first().evaluate((f: HTMLFormElement) => f.requestSubmit()),
    ]);
    await expect(page.locator('body')).toContainText('A intra');

    expect(digServer(`www.${ZONE}`, 'A')).toContain('203.0.113.5');
    expect(digServer(`sub.${ZONE}`, 'DS').toLowerCase()).toContain('3807cefa84e58bad3692f1e1b00e71d4f5b1adc48b9252e9f2e8b4eed05e7284');
    expect(digServer(ZONE, 'CAA')).toContain('validationmethods=dns-01');
    expect(digServer(`intra.${ZONE}`, 'A')).not.toContain('10.0.0.1');
    expect(digServer(`k1._domainkey.${ZONE}`, 'CNAME')).toContain('k1._domainkey.mail.example.net');
  });

  test('DNAME redirects the names below it', () => {
    expect(digServer(`a.old.${ZONE}`, 'A')).toContain('a.example.net');
  });

  test('a zone with an ALIAS cannot be signed', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto('/zones', { waitUntil: 'domcontentloaded' });
    const href = await page.locator('a[href*="/zones/"]').filter({ hasText: ZONE }).first().getAttribute('href');
    await page.goto(`${href}/dnssec`, { waitUntil: 'domcontentloaded' });
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.locator('form[action*="dnssec/enable"]').evaluate((form: HTMLFormElement) => form.requestSubmit()),
    ]);
    await expect(page.locator('body')).toContainText('ALIAS');
    const zone = await queryOne(`SELECT dnssec_enabled FROM user_domains WHERE domain_name = ?`, [ZONE]);
    expect(Number(zone.dnssec_enabled)).toBe(0);
    expect(digServer(ZONE, 'DNSKEY')).not.toContain('257 ');
  });
});
