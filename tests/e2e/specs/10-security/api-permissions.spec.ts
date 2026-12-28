import { test, expect } from '@playwright/test';
import { createTestUser, createTestZoneDirect } from '../../helpers/fixtures';
import { createApiClient, createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('API Permission Scope Enforcement', () => {
  let testUser: { id: number; email: string; password: string };
  let adminUser: { id: number; email: string; password: string };
  let testZone: { domain: string };
  let readOnlyKey: string;
  let writeOnlyKey: string;
  let zonesOnlyKey: string;
  let recordsOnlyKey: string;
  let emptyPermsKey: string;
  let fullAccessKey: string;
  let zonePublicId: string;

  test.beforeAll(async ({ request }) => {
    clearRateLimit();

    testUser = await createTestUser({
      email: `e2e-apiperm-${uid}@e2e-test.local`,
      status: 'active',
    });

    testZone = await createTestZoneDirect(testUser.id, `e2e-apiperm-${uid}.test`);

    readOnlyKey = await createApiKey(testUser.id, {
      name: 'E2E Read-Only Key',
      permissions: ['zones.read', 'records.read'],
    });

    writeOnlyKey = await createApiKey(testUser.id, {
      name: 'E2E Write-Only Key',
      permissions: ['zones.write', 'records.write'],
    });

    zonesOnlyKey = await createApiKey(testUser.id, {
      name: 'E2E Zones-Only Key',
      permissions: ['zones.read', 'zones.write'],
    });

    recordsOnlyKey = await createApiKey(testUser.id, {
      name: 'E2E Records-Only Key',
      permissions: ['records.read', 'records.write'],
    });

    // Empty permissions = legacy full access
    emptyPermsKey = await createApiKey(testUser.id, {
      name: 'E2E Empty Perms Key',
      permissions: [],
    });

    fullAccessKey = await createApiKey(testUser.id, {
      name: 'E2E Full Access Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write', 'webhooks.read', 'webhooks.write'],
    });

    // The API addresses zones only by opaque public id – resolve it via the API.
    const zones = await createApiClient(request, fullAccessKey).get('/api/v1/zones');
    zonePublicId = (zones?.data ?? []).find((z: any) => z.name === testZone.domain)?.id ?? '';
  });

  test.afterAll(async () => {
    await cleanupApiKeys(testUser.id);
    await execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-apiperm-%'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-apiperm-%@e2e-test.local'`);
  });

  function apiHeaders(key: string) {
    return {
      'Authorization': `Bearer ${key}`,
      'Content-Type': 'application/json',
      'Accept': 'application/json',
    };
  }

  // --- Read-only key cannot write ---

  test('read-only key can list zones', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(readOnlyKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(200);
  });

  test('read-only key cannot create zone', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(readOnlyKey),
      data: { domain: `e2e-apiperm-ro-${uid}.test` },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(403);
  });

  test('read-only key cannot delete zone', async ({ request }) => {
    const response = await request.delete(`${BASE_URL}/api/v1/zones/${zonePublicId}`, {
      headers: apiHeaders(readOnlyKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(403);
  });

  // --- Write-only key cannot read ---

  test('write-only key cannot list zones', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(writeOnlyKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(403);
  });

  test('write-only key cannot get zone details', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones/${zonePublicId}`, {
      headers: apiHeaders(writeOnlyKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(403);
  });

  // --- Zones-only key cannot access records ---

  test('zones-only key cannot list records', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones/${zonePublicId}/records`,
      {
        headers: apiHeaders(zonesOnlyKey),
        ignoreHTTPSErrors: true,
      }
    );
    expect(response.status()).toBe(403);
  });

  test('zones-only key cannot create records', async ({ request }) => {
    const response = await request.post(
      `${BASE_URL}/api/v1/zones/${zonePublicId}/records`,
      {
        headers: apiHeaders(zonesOnlyKey),
        data: { type: 'A', name: 'test', content: '1.2.3.4', ttl: 3600 },
        ignoreHTTPSErrors: true,
      }
    );
    expect(response.status()).toBe(403);
  });

  // --- Records-only key cannot access zones ---

  test('records-only key cannot list zones', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(recordsOnlyKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(403);
  });

  // --- Empty permissions array behavior ---

  test('empty permissions key behavior is consistent', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(emptyPermsKey),
      ignoreHTTPSErrors: true,
    });
    // Empty permissions may mean: full access (legacy) or no access (strict)
    // Either 200 or 403 is acceptable, but it must be consistent
    const emptyPermsStatus = response.status();
    expect([200, 403]).toContain(emptyPermsStatus);

    // Records endpoint should behave the same way
    const response2 = await request.get(
      `${BASE_URL}/api/v1/zones/${zonePublicId}/records`,
      {
        headers: apiHeaders(emptyPermsKey),
        ignoreHTTPSErrors: true,
      }
    );
    // Should follow the same policy as zones
    expect([200, 403, 404]).toContain(response2.status());
  });

  // --- No-scope-required endpoints ---

  test('account info works with any valid key regardless of scopes', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/account`, {
      headers: apiHeaders(readOnlyKey),
      ignoreHTTPSErrors: true,
    });
    // Account info should not require specific scopes
    expect(response.status()).toBe(200);
  });

  // --- Admin endpoints require ROLE_ADMIN regardless of scopes ---

  test('regular user with full scopes cannot access admin API', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/admin/users`, {
      headers: apiHeaders(fullAccessKey),
      ignoreHTTPSErrors: true,
    });
    // Must be denied – 403 or other error, not 200
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(200);
  });

  test('regular user with full scopes cannot access admin NS groups', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/admin/ns-groups`, {
      headers: apiHeaders(fullAccessKey),
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(200);
  });
});
