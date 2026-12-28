import { chromium, type FullConfig } from '@playwright/test';
import { cleanupTestData, closePool, query, execute } from './helpers/db';
import { cleanupTestZones, serversReachable } from './helpers/powerdns';
import { execSync } from 'child_process';
import path from 'path';
import https from 'https';

const AUTH_DIR = path.resolve(__dirname, '.auth');
const BASE_URL = 'https://nimisto.local';

async function checkAppAccessible(): Promise<boolean> {
  return new Promise((resolve) => {
    const req = https.get(
      `${BASE_URL}/login`,
      { rejectUnauthorized: false, timeout: 30_000 },
      (res) => resolve(res.statusCode === 200)
    );
    req.on('error', () => resolve(false));
    req.on('timeout', () => { req.destroy(); resolve(false); });
  });
}

async function globalSetup(config: FullConfig) {
  console.log('[E2E Setup] Starting...');

  // 1. Clean up leftover test data from previous runs
  console.log('[E2E Setup] Cleaning up previous test data...');
  await cleanupTestData();
  await cleanupTestZones();

  // 2. Clear rate limiter cache (includes login throttling)
  console.log('[E2E Setup] Clearing rate limiter and login throttling caches...');
  try {
    execSync('docker exec nimisto_php php bin/console cache:pool:clear cache.rate_limiter --no-ansi 2>/dev/null', { timeout: 10_000 });
    // Also clear the main cache which stores login throttling
    execSync('docker exec nimisto_php php bin/console cache:pool:clear cache.app --no-ansi 2>/dev/null', { timeout: 10_000 });
  } catch {}

  // 3. Disable unreachable NS servers for E2E tests
  // External NS servers (not on Docker network) will hang zone creation requests
  console.log('[E2E Setup] Disabling unreachable NS servers...');
  try {
    const servers = await query<any>(
      `SELECT ngs.ns_group_id, ngs.ns_server_id, ns.hostname, ns.api_url
       FROM ns_group_servers ngs
       JOIN ns_servers ns ON ngs.ns_server_id = ns.id`
    );

    for (const srv of servers) {
      // Keep servers accessible via Docker network
      if (srv.api_url.includes('powerdns:') || srv.api_url.includes('127.0.0.1') || srv.api_url.includes('localhost')) {
        continue;
      }
      console.log(`[E2E Setup] Removing unreachable NS: ${srv.hostname} (${srv.api_url})`);
      await execute('DELETE FROM ns_group_servers WHERE ns_group_id = ? AND ns_server_id = ?',
        [srv.ns_group_id, srv.ns_server_id]);
    }
  } catch (e) {
    console.warn('[E2E Setup] WARNING: Could not check NS servers:', e);
  }

  // 4. Warm up app and verify accessibility
  console.log('[E2E Setup] Warming up app...');
  // First request after cache operations may be slow – retry
  let isAccessible = false;
  for (let i = 0; i < 3; i++) {
    isAccessible = await checkAppAccessible();
    if (isAccessible) break;
    console.log(`[E2E Setup] App not accessible, retrying (${i + 1}/3)...`);
    await new Promise(r => setTimeout(r, 3000));
  }
  if (!isAccessible) {
    throw new Error(`[E2E Setup] FATAL: Cannot reach the app at ${BASE_URL}. Is Docker running?`);
  }
  console.log('[E2E Setup] App is accessible.');

  // 5. Login as admin and save auth state
  console.log('[E2E Setup] Logging in as admin...');
  const browser = await chromium.launch({
    args: [
      '--host-resolver-rules=MAP nimisto.local 127.0.0.12',
      '--ignore-certificate-errors',
    ],
  });
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
  });
  const page = await context.newPage();

  await page.goto(`${BASE_URL}/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('#_email').fill('admin@nimisto.local');
  await page.locator('#_password').fill('DevAdmin1!');
  await page.evaluate(() => {
    (document.querySelector('form') as HTMLFormElement)?.requestSubmit();
  });
  await page.waitForURL(url => !url.pathname.includes('/login'), {
    timeout: 30_000,
    waitUntil: 'domcontentloaded',
  });

  const url = page.url();
  if (url.includes('/login') || url.includes('/2fa')) {
    await browser.close();
    throw new Error('Admin login failed or 2FA is enabled on admin account');
  }

  await context.storageState({ path: path.join(AUTH_DIR, 'admin.json') });
  console.log('[E2E Setup] Admin auth state saved.');

  // 6. Verify PowerDNS (API is internal to the Docker network; reached via the php container)
  const pdnsOk = await serversReachable();
  console.log(`[E2E Setup] PowerDNS ${pdnsOk ? 'OK' : 'NOT accessible'}.`);

  await browser.close();

  // The registration specs need it on; it is off by default. Teardown restores it.
  // Last, because teardown does not run when setup throws.
  process.env.E2E_REGISTRATION_BEFORE = (await query<any>("SELECT value FROM settings WHERE `key` = 'registration.enabled'"))[0]?.value ?? '';
  await execute("INSERT INTO settings (`key`, value) VALUES ('registration.enabled', '1') ON DUPLICATE KEY UPDATE value = '1'");

  await closePool();

  console.log('[E2E Setup] Complete.');
}

export default globalSetup;
