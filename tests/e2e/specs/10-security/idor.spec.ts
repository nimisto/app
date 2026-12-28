import { test, expect } from '@playwright/test';
import { loginAsUser, logout } from '../../helpers/auth';
import { createTestUser, createTestZoneDirect } from '../../helpers/fixtures';
import { createApiClient, createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('IDOR – Insecure Direct Object Reference', () => {
  let userA: { id: number; email: string; password: string };
  let userB: { id: number; email: string; password: string };
  let userAZone: { domain: string };
  let userBZone: { domain: string };
  let userAApiKey: string;
  let userBApiKey: string;
  let userAZoneId: number;
  let userBZoneId: number;
  // The REST API addresses resources only by opaque public id (numeric DB ids are rejected).
  let userBZoneApiId: string;
  let userBKeyApiId: string;

  test.beforeAll(async ({ request }) => {
    clearRateLimit();

    userA = await createTestUser({
      email: `e2e-idor-a-${uid}@e2e-test.local`,
      status: 'active',
    });
    userB = await createTestUser({
      email: `e2e-idor-b-${uid}@e2e-test.local`,
      status: 'active',
    });

    userAZone = await createTestZoneDirect(userA.id, `e2e-idor-a-${uid}.test`);
    userBZone = await createTestZoneDirect(userB.id, `e2e-idor-b-${uid}.test`);

    // Numeric DB ids – still used by the session-based Web UI panel (it addresses zones by numeric id).
    const zoneA = await queryOne<any>(
      `SELECT id FROM user_domains WHERE domain_name = ?`,
      [userAZone.domain]
    );
    const zoneB = await queryOne<any>(
      `SELECT id FROM user_domains WHERE domain_name = ?`,
      [userBZone.domain]
    );
    userAZoneId = zoneA?.id;
    userBZoneId = zoneB?.id;

    userAApiKey = await createApiKey(userA.id, {
      name: 'E2E IDOR Key A',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
    userBApiKey = await createApiKey(userB.id, {
      name: 'E2E IDOR Key B',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });

    // Resolve the opaque public ids the REST API actually uses, by listing User B's own
    // resources with User B's key. The IDOR tests then prove ownership (not id format) is
    // what blocks User A – a valid, real public id that simply isn't theirs.
    const clientB = createApiClient(request, userBApiKey);
    const zonesB = await clientB.get('/api/v1/zones');
    userBZoneApiId = (zonesB?.data ?? []).find((z: any) => z.name === userBZone.domain)?.id;
    const keysB = await clientB.get('/api/v1/account/api-keys');
    userBKeyApiId = (keysB?.data ?? []).find((k: any) => k.name === 'E2E IDOR Key B')?.id;
  });

  test.afterAll(async () => {
    await cleanupApiKeys(userA.id);
    await cleanupApiKeys(userB.id);
    await execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-idor-%'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-idor-%@e2e-test.local'`);
  });

  // --- Web UI IDOR ---

  test('User A cannot access User B zone detail page via Web UI', async ({ page }) => {
    await loginAsUser(page, userA.email, userA.password);

    // The Web UI panel addresses zones by numeric id; the voter must still return 404.
    if (userBZoneId) {
      const response = await page.goto(`/zones/${userBZoneId}`, {
        waitUntil: 'domcontentloaded',
      });
      // Should get 404 (not 403, to avoid leaking existence)
      expect(response?.status()).toBeGreaterThanOrEqual(400);
    }

    await logout(page);
  });

  // --- API IDOR ---

  test('User A API key cannot read User B zones via API', async ({ request }) => {
    // Use User B's real public id – the voter must hide it from User A.
    if (userBZoneApiId) {
      const response = await request.get(`${BASE_URL}/api/v1/zones/${userBZoneApiId}`, {
        headers: {
          'Authorization': `Bearer ${userAApiKey}`,
          'Accept': 'application/json',
        },
        ignoreHTTPSErrors: true,
      });
      // Should get 404 (voter hides non-owned resources)
      expect(response.status()).toBeGreaterThanOrEqual(400);
      expect(response.status()).not.toBe(200);
    }
  });

  test('User A API key cannot delete User B zone via API', async ({ request }) => {
    if (userBZoneApiId) {
      const response = await request.delete(`${BASE_URL}/api/v1/zones/${userBZoneApiId}`, {
        headers: {
          'Authorization': `Bearer ${userAApiKey}`,
          'Accept': 'application/json',
        },
        ignoreHTTPSErrors: true,
      });
      expect(response.status()).toBeGreaterThanOrEqual(400);
      expect(response.status()).not.toBe(200);
      expect(response.status()).not.toBe(204);

      // Verify zone B still exists
      const zoneBStill = await queryOne<any>(
        `SELECT id FROM user_domains WHERE domain_name = ?`,
        [userBZone.domain]
      );
      expect(zoneBStill).not.toBeNull();
    }
  });

  test('User A API key cannot list User B records via API', async ({ request }) => {
    if (userBZoneApiId) {
      const response = await request.get(
        `${BASE_URL}/api/v1/zones/${userBZoneApiId}/records`,
        {
          headers: {
            'Authorization': `Bearer ${userAApiKey}`,
            'Accept': 'application/json',
          },
          ignoreHTTPSErrors: true,
        }
      );
      expect(response.status()).toBeGreaterThanOrEqual(400);
    }
  });

  test('User A API key cannot create record in User B zone via API', async ({ request }) => {
    if (userBZoneApiId) {
      const response = await request.post(
        `${BASE_URL}/api/v1/zones/${userBZoneApiId}/records`,
        {
          headers: {
            'Authorization': `Bearer ${userAApiKey}`,
            'Content-Type': 'application/json',
            'Accept': 'application/json',
          },
          data: { type: 'A', name: 'hack', content: '1.2.3.4', ttl: 3600 },
          ignoreHTTPSErrors: true,
        }
      );
      expect(response.status()).toBeGreaterThanOrEqual(400);
    }
  });

  // --- Consistent 404 for non-existent vs non-owned ---

  test('non-existent zone ID returns same status as non-owned zone', async ({ request }) => {
    const headers = {
      'Authorization': `Bearer ${userAApiKey}`,
      'Accept': 'application/json',
    };

    // Request non-owned zone (User B's real public id)
    const responseNonOwned = await request.get(
      `${BASE_URL}/api/v1/zones/${userBZoneApiId}`,
      { headers, ignoreHTTPSErrors: true }
    );

    // Request a well-formed but non-existent public id
    const responseNonExistent = await request.get(
      `${BASE_URL}/api/v1/zones/zz00zz00`,
      { headers, ignoreHTTPSErrors: true }
    );

    // Both should return the same status code (no information leakage)
    expect(responseNonOwned.status()).toBe(responseNonExistent.status());
  });

  // --- API key cross-user management ---

  test('User A cannot revoke User B API key via API', async ({ request }) => {
    // Use User B's real public key id (numeric DB ids are not accepted by the API).
    if (userBKeyApiId) {
      const response = await request.delete(
        `${BASE_URL}/api/v1/account/api-keys/${userBKeyApiId}`,
        {
          headers: {
            'Authorization': `Bearer ${userAApiKey}`,
            'Accept': 'application/json',
          },
          ignoreHTTPSErrors: true,
        }
      );
      expect(response.status()).toBeGreaterThanOrEqual(400);

      // Verify key B still exists
      const keyBStill = await queryOne<any>(
        `SELECT id FROM api_keys WHERE user_id = ? AND name = 'E2E IDOR Key B'`,
        [userB.id]
      );
      expect(keyBStill).not.toBeNull();
    }
  });

  // --- Admin endpoints as regular user ---

  test('regular user API key cannot access admin endpoints', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/admin/users`, {
      headers: {
        'Authorization': `Bearer ${userAApiKey}`,
        'Accept': 'application/json',
      },
      ignoreHTTPSErrors: true,
    });
    // Should be denied – 403 or 404 (admin routes may be hidden)
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(200);
  });
});
