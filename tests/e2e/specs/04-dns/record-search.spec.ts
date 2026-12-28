import { test, expect } from '@playwright/test';
import { loginAsUser } from '../../helpers/auth';
import { createTestUser } from '../../helpers/fixtures';
import { deleteZone } from '../../helpers/powerdns';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const PASSWORD = 'E2eTestPass123!';
const uid = crypto.randomBytes(4).toString('hex');
const ZONE = `e2e-search-${uid}.test`;

test.describe('Record search on the zone page', () => {
  let user: { id: number; email: string };

  test.beforeAll(async () => {
    await clearRateLimit();
    user = await createTestUser({ email: `e2e-search-${uid}@e2e-test.local`, password: PASSWORD });
  });

  test.afterAll(async () => {
    await deleteZone(ZONE);
    await execute(`DELETE FROM user_domains WHERE user_id = ?`, [user.id]);
    await execute(`DELETE FROM audit_log WHERE user_id = ?`, [user.id]);
    await execute(`DELETE FROM users WHERE id = ?`, [user.id]);
  });

  test('filters by name and content, and "select all" takes the visible records only', async ({ page }) => {
    await loginAsUser(page, user.email, PASSWORD);
    await page.goto('/zones/import');
    const hosts = Array.from({ length: 12 }, (_, i) => `host-${i} IN A 203.0.113.${i + 1}`);
    await page.fill('#zone_content', ['$TTL 3600', ...hosts].join('\n'));
    await page.fill('#domain_name', ZONE);
    await Promise.all([
      page.waitForURL(/\/zones\/[a-zA-Z0-9]+$/, { timeout: 30_000 }),
      page.locator('#zone_content').evaluate((el: HTMLTextAreaElement) => el.form!.requestSubmit()),
    ]);

    // Every token id stays in the session: one per record would overflow it on a large zone.
    await expect(page.locator('form input[name="_token"][value]').and(page.locator('[x-data*="target"] input'))).toHaveCount(1);

    const rows = page.locator('tr[data-type]:visible');
    const search = page.locator('input[type="search"]');

    await search.fill('HOST-1');
    await expect(rows).toHaveCount(3);
    await page.locator('thead input[type="checkbox"]').click();
    await expect(page.locator('button:visible', { hasText: 'Delete selected (3)' })).toBeVisible();

    // Another filter drops the selection: a hidden record is never deleted.
    await search.fill('203.0.113.7');
    await expect(rows).toHaveCount(1);
    await expect(page.locator('button:visible', { hasText: 'Delete selected' })).toHaveCount(0);

    await search.fill('no such record');
    await expect(rows).toHaveCount(0);

    await page.setViewportSize({ width: 390, height: 800 });
    await search.fill('host-5');
    await expect(rows.getByText('203.0.113.6').locator('visible=true')).toHaveCount(1);
  });
});
