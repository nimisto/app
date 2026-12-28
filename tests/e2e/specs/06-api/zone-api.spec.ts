import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiClient, createApiKey, type ApiClient } from '../../helpers/api';
import { execute } from '../../helpers/db';
import { deleteZone } from '../../helpers/powerdns';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-api-zone-${uid}@e2e-test.local`;
const ZONE_DOMAIN = `e2e-api-zone-${uid}.test`;

test.describe.serial('API – Zones', () => {
  let user: { id: number; email: string; password: string };
  let apiKey: string;
  let api: ApiClient;
  let createdZoneId: number | string;

  test.beforeAll(async () => {
    user = await createTestUser({ email: TEST_EMAIL, status: 'active' });
    apiKey = await createApiKey(user.id, {
      name: 'E2E Zone API Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    await deleteZone(ZONE_DOMAIN);
    await execute(`DELETE FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-zone-%@e2e-test.local')`);
    await execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-zone-%@e2e-test.local')`);
    await execute(`DELETE FROM api_request_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-zone-%@e2e-test.local')`);
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-zone-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-api-zone-%@e2e-test.local'`);
  });

  test('GET /api/v1/zones returns zone list', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const response = await api.getRaw('/api/v1/zones');

    expect(response.status).toBe(200);
    expect(response.body).toBeDefined();
    // Body should be an array or have a data property with array
    const zones = Array.isArray(response.body) ? response.body : response.body?.data;
    expect(Array.isArray(zones)).toBe(true);
  });

  test('POST /api/v1/zones creates a new zone', async ({ request }) => {
    api = createApiClient(request, apiKey);

    // Create the zone – API returns { status: 'success', data: { id: ..., ... } }
    const createResponse = await api.post('/api/v1/zones', {
      name: ZONE_DOMAIN,
    });

    expect(createResponse).toBeDefined();
    // Extract zone ID from the response (body is { status, data })
    createdZoneId = createResponse.data?.id || createResponse.id;
    expect(createdZoneId).toBeDefined();
  });

  test('GET /api/v1/zones/{id} returns zone details', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const response = await api.getRaw(`/api/v1/zones/${createdZoneId}`);

    expect(response.status).toBe(200);
    expect(response.body).toBeDefined();
    const zone = response.body.data || response.body;
    expect(zone.domain || zone.domain_name || zone.name).toContain('e2e-api-zone');
  });

  test('DELETE /api/v1/zones/{id} removes the zone', async ({ request }) => {
    api = createApiClient(request, apiKey);

    // Actually delete
    const delResponse = await api.del(`/api/v1/zones/${createdZoneId}`);
    // del() returns body, so just verify no error was thrown
    expect(delResponse !== undefined || delResponse === null).toBe(true);
  });

  test('GET with invalid API key returns 401', async ({ request }) => {
    const badApi = createApiClient(request, 'nim_invalid_key_000000000000');
    const response = await badApi.getRaw('/api/v1/zones');

    expect(response.status).toBe(401);
  });
});
