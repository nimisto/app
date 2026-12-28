import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiClient, createApiKey, type ApiClient } from '../../helpers/api';
import { execute } from '../../helpers/db';
import { deleteZone } from '../../helpers/powerdns';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-api-dnssec-${uid}@e2e-test.local`;
const ZONE_DOMAIN = `e2e-api-dnssec-${uid}.test`;

test.describe.serial('API – DNSSEC', () => {
  let user: { id: number; email: string; password: string };
  let apiKey: string;
  let api: ApiClient;
  let zoneId: number | string;

  test.beforeAll(async () => {
    user = await createTestUser({ email: TEST_EMAIL, status: 'active' });
    apiKey = await createApiKey(user.id, {
      name: 'E2E DNSSEC API Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    await deleteZone(ZONE_DOMAIN);
    await execute(`DELETE FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-dnssec-%@e2e-test.local')`);
    await execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-dnssec-%@e2e-test.local')`);
    await execute(`DELETE FROM api_request_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-dnssec-%@e2e-test.local')`);
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-dnssec-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-api-dnssec-%@e2e-test.local'`);
  });

  test('setup: create zone for DNSSEC tests', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const result = await api.post('/api/v1/zones', { name: ZONE_DOMAIN });
    zoneId = result.data?.id || result.id;
    expect(zoneId).toBeDefined();
  });

  test('GET DNSSEC status', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const response = await api.getRaw(`/api/v1/zones/${zoneId}/dnssec`);

    expect(response.status).toBe(200);
    expect(response.body).toBeDefined();
  });

  test('POST enable DNSSEC', async ({ request }) => {
    api = createApiClient(request, apiKey);
    // Enable endpoint is at /api/v1/zones/{id}/dnssec/enable
    const result = await api.post(`/api/v1/zones/${zoneId}/dnssec/enable`);

    expect(result).toBeDefined();
  });

  test('POST disable DNSSEC', async ({ request }) => {
    api = createApiClient(request, apiKey);
    // Disable endpoint is at /api/v1/zones/{id}/dnssec/disable
    const result = await api.post(`/api/v1/zones/${zoneId}/dnssec/disable`);

    expect(result).toBeDefined();
  });
});
