import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { zoneExists, recordExists, deleteZone } from '../../helpers/powerdns';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const TEST_PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE = `e2e-records-${uid}.test`;

let testUser: { id: number; email: string; password: string };
let zonePublicId: string;

/**
 * Helper to select a record type from the Alpine.js custom dropdown.
 * The type selector uses a hidden input and a custom dropdown button.
 */
async function selectRecordType(page: any, type: string) {
  // Use Alpine.js to programmatically set the type value via the hidden input's
  // parent customSelect component, which avoids fragile dropdown click sequences.
  await page.evaluate((t: string) => {
    // Set the hidden input value
    const hiddenInput = document.querySelector('input[type="hidden"][name="type"]') as HTMLInputElement;
    if (hiddenInput) {
      hiddenInput.value = t;
      hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
    }
    // Update the Alpine.js customSelect component value via the parent x-data scope
    const selectRoot = hiddenInput?.closest('[x-data*="customSelect"]') as any;
    if (selectRoot && selectRoot._x_dataStack) {
      selectRoot._x_dataStack[0].value = t;
    }
    // Update the recordEditor's type to trigger x-show for the correct fields
    const editorRoot = document.querySelector('[x-data*="recordEditor"]') as any;
    if (editorRoot && editorRoot._x_dataStack) {
      editorRoot._x_dataStack[0].type = t;
    }
  }, type);

  // Wait for Alpine.js to propagate the type change and show/hide fields
  await page.waitForTimeout(500);
}

/**
 * Helper to select a CAA tag from its custom dropdown.
 */
async function selectCaaTag(page: any, tag: string) {
  // Use Alpine.js to programmatically set the CAA tag value
  await page.evaluate((t: string) => {
    const hiddenInput = document.querySelector('input[type="hidden"][name="tag"]') as HTMLInputElement;
    if (hiddenInput) {
      hiddenInput.value = t;
      hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
    }
    const selectRoot = hiddenInput?.closest('[x-data*="customSelect"]') as any;
    if (selectRoot && selectRoot._x_dataStack) {
      selectRoot._x_dataStack[0].value = t;
    }
  }, tag);
  await page.waitForTimeout(300);
}

/**
 * Submit the record creation form via JS and wait for navigation.
 */
async function submitRecordForm(page: any) {
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
    page.evaluate(() => { (document.querySelector('form') as HTMLFormElement)?.requestSubmit(); }),
  ]);
}

/**
 * Navigate to record create page and wait for Alpine.js to initialize.
 */
async function gotoRecordCreate(page: any) {
  if (!zonePublicId) {
    return;
  }
  await loginAsUser(page, testUser.email, TEST_PASSWORD);
  await page.goto(`/zones/${zonePublicId}/records/create`, { waitUntil: 'domcontentloaded', timeout: 30_000 });
  // Wait for Alpine.js recordEditor to fully initialize
  await expect(page.locator('form')).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('#name')).toBeVisible({ timeout: 15_000 });
}

test.describe.serial('Record CRUD', () => {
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

  test('create zone for record tests', async ({ page }) => {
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

  test('create A record', async ({ page }) => {
    await gotoRecordCreate(page);

    // Type defaults to A, no need to change
    await page.locator('#name').fill('www');
    await page.locator('#ttl').fill('3600');
    await page.locator('#address').fill('203.0.113.1');

    await submitRecordForm(page);

    // Verify record appears in the table
    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('www');
    expect(pageContent).toContain('203.0.113.1');
  });

  test('create AAAA record', async ({ page }) => {
    await gotoRecordCreate(page);

    await selectRecordType(page, 'AAAA');
    await page.locator('#name').fill('ipv6');
    await page.locator('#ttl').fill('3600');
    // The address field is shared between A and AAAA types and should remain visible
    await expect(page.locator('#address')).toBeVisible({ timeout: 5_000 });
    await page.locator('#address').fill('2001:db8::1');

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('ipv6');
    expect(pageContent).toContain('2001:db8::1');
  });

  test('create MX record', async ({ page }) => {
    test.skip(!zonePublicId, 'Zone not created – skipping');
    await gotoRecordCreate(page);

    await selectRecordType(page, 'MX');
    await page.waitForTimeout(500);
    await page.locator('#name').fill('@');
    await page.locator('#ttl').fill('3600');
    // MX and SRV both have #priority – use .first() to target the visible MX one
    await page.locator('#priority').first().fill('25');
    await page.locator('#host').fill(`mail.${ZONE}`);

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('MX');
    expect(pageContent).toContain(`mail.${ZONE}`);
    // The hidden SRV block has a priority of its own, which must not win.
    await expect(page.locator('tr').filter({ hasText: `mail.${ZONE}` }).first()).toContainText('25');
  });

  test('create CNAME record', async ({ page }) => {
    await gotoRecordCreate(page);
    await selectRecordType(page, 'CNAME');
    await page.waitForTimeout(300);
    await page.locator('#name').clear();
    await page.locator('#name').fill('alias');
    await page.locator('#ttl').fill('3600');
    await page.locator('#hostname').fill(`www.${ZONE}`);

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('alias');
    expect(pageContent).toContain('CNAME');
  });

  test('create TXT record', async ({ page }) => {
    await gotoRecordCreate(page);
    await selectRecordType(page, 'TXT');
    await page.locator('#name').fill('@');
    await page.locator('#ttl').fill('3600');
    await page.locator('#value:visible').fill('v=spf1 mx ~all');

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('TXT');
    expect(pageContent).toContain('v=spf1 mx ~all');
  });

  test('create SRV record', async ({ page }) => {
    await gotoRecordCreate(page);
    await selectRecordType(page, 'SRV');
    await page.locator('#name').fill('_sip._tcp');
    await page.locator('#ttl').fill('3600');
    // SRV and MX both have #priority – use .last() for SRV's priority
    await page.locator('#priority').last().fill('10');
    await page.locator('#weight').fill('60');
    await page.locator('#port').fill('5060');
    await page.locator('#target').fill(`sip.${ZONE}`);

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('SRV');
    expect(pageContent).toContain('_sip._tcp');
  });

  test('create CAA record', async ({ page }) => {
    await gotoRecordCreate(page);
    await selectRecordType(page, 'CAA');
    await page.locator('#name').fill('@');
    await page.locator('#ttl').fill('3600');
    await page.locator('#flags').fill('0');
    await selectCaaTag(page, 'issue');
    await page.locator('#value:visible').fill('letsencrypt.org');

    await submitRecordForm(page);

    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('CAA');
    expect(pageContent).toContain('letsencrypt.org');
  });

  test('edit A record – change IP address', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}`, { waitUntil: 'domcontentloaded' });

    // Find the A record row for "www" and open its action menu
    const wwwRow = page.locator('tr').filter({ hasText: 'www' }).filter({ hasText: '203.0.113.1' });
    await expect(wwwRow).toBeVisible();

    // Click the three-dot actions button in that row
    const actionsBtn = wwwRow.locator('button[popovertarget]').first();
    await actionsBtn.click();
    await page.waitForTimeout(300);

    // Click edit – the action menu button dispatches 'open-edit-record' event which opens a modal
    const editButton = page.locator('[popover]:popover-open button').filter({ hasText: /edit/i });
    await editButton.click();

    // Wait for the edit modal to appear – it has #edit_address for A records
    const addressInput = page.locator('#edit_address');
    await expect(addressInput).toBeVisible({ timeout: 5_000 });

    // Clear and fill the new IP
    await addressInput.clear();
    await addressInput.fill('203.0.113.2');

    // The edit modal submits via AJAX (submitForm). On success, it calls window.location.reload().
    // Click submit and wait for the page to reload.
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      page.locator('.fixed button[type="submit"]').last().click(),
    ]);

    // Verify the updated IP on the zone page
    const pageContent = await page.textContent('body');
    expect(pageContent).toContain('203.0.113.2');
  });

  test('delete a record – removed from list', async ({ page }) => {
    await loginAsUser(page, testUser.email, TEST_PASSWORD);
    await page.goto(`/zones/${zonePublicId}`, { waitUntil: 'domcontentloaded' });

    // Delete the CNAME "alias" record
    const aliasRow = page.locator('tr').filter({ hasText: 'alias' }).filter({ hasText: 'CNAME' });
    await expect(aliasRow).toBeVisible();

    // Click actions menu (three-dot button in the row)
    const actionsBtn = aliasRow.locator('button[popovertarget]').first();
    await actionsBtn.click();
    await page.waitForTimeout(300);

    // Click delete – hands the record to the delete confirmation dialog
    const deleteButton = page.locator('[popover]:popover-open button').filter({ hasText: /delete/i });
    await deleteButton.click();

    const confirmButton = page.locator('form[action*="/delete"] button[type="submit"]:visible');
    await expect(confirmButton).toHaveCount(1, { timeout: 5_000 });

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }),
      confirmButton.click({ noWaitAfter: true }),
    ]);

    // Verify the alias CNAME is gone
    await page.goto(`/zones/${zonePublicId}`, { waitUntil: 'domcontentloaded' });
    const rows = page.locator('tr').filter({ hasText: 'alias' }).filter({ hasText: 'CNAME' });
    await expect(rows).toHaveCount(0);
  });

  test('verify records exist in PowerDNS', async () => {
    // Check A record
    const aExists = await recordExists(ZONE, `www.${ZONE}`, 'A', '203.0.113.2');
    expect(aExists).toBe(true);

    // Check AAAA record
    const aaaaExists = await recordExists(ZONE, `ipv6.${ZONE}`, 'AAAA', '2001:db8::1');
    expect(aaaaExists).toBe(true);

    // Check MX record
    const mxExists = await recordExists(ZONE, `${ZONE}`, 'MX');
    expect(mxExists).toBe(true);

    // Check TXT record
    const txtExists = await recordExists(ZONE, `${ZONE}`, 'TXT');
    expect(txtExists).toBe(true);

    // CNAME should be deleted
    const cnameExists = await recordExists(ZONE, `alias.${ZONE}`, 'CNAME');
    expect(cnameExists).toBe(false);
  });
});
