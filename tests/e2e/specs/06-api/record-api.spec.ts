import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiClient, createApiKey, type ApiClient } from '../../helpers/api';
import { execute } from '../../helpers/db';
import { deleteZone } from '../../helpers/powerdns';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-api-record-${uid}@e2e-test.local`;
const ZONE_DOMAIN = `e2e-api-record-${uid}.test`;

test.describe.serial('API – Records', () => {
  let user: { id: number; email: string; password: string };
  let apiKey: string;
  let api: ApiClient;
  let zoneId: number | string;
  let recordId: number | string;

  test.beforeAll(async () => {
    user = await createTestUser({ email: TEST_EMAIL, status: 'active' });
    apiKey = await createApiKey(user.id, {
      name: 'E2E Record API Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    await deleteZone(ZONE_DOMAIN);
    await execute(`DELETE FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-record-%@e2e-test.local')`);
    await execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-record-%@e2e-test.local')`);
    await execute(`DELETE FROM api_request_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-record-%@e2e-test.local')`);
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-record-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-api-record-%@e2e-test.local'`);
  });

  test('create zone for record tests', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const result = await api.post('/api/v1/zones', { name: ZONE_DOMAIN });
    // The API exposes a single opaque id (no numeric ids over the API).
    zoneId = result.data?.id || result.id;
    expect(zoneId).toBeDefined();
  });

  test('POST create A record', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const result = await api.post(`/api/v1/zones/${zoneId}/records`, {
      type: 'A',
      name: `test.${ZONE_DOMAIN}`,
      content: '93.184.216.34',
      ttl: 3600,
    });

    expect(result).toBeDefined();
    recordId = result.data?.id || result.id;
    expect(recordId).toBeDefined();
  });

  test('GET list records includes new record', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const response = await api.getRaw(`/api/v1/zones/${zoneId}/records`);

    expect(response.status).toBe(200);
    const records = Array.isArray(response.body) ? response.body : response.body?.data;
    expect(Array.isArray(records)).toBe(true);

    // Find our A record
    const aRecord = records.find(
      (r: any) => r.type === 'A' && (r.content === '93.184.216.34' || r.content?.includes('93.184.216.34'))
    );
    expect(aRecord).toBeDefined();
  });

  test('PUT update record', async ({ request }) => {
    api = createApiClient(request, apiKey);

    const updateResult = await api.put(`/api/v1/zones/${zoneId}/records/${recordId}`, {
      type: 'A',
      name: `test.${ZONE_DOMAIN}`,
      content: '93.184.216.35',
      ttl: 7200,
    });

    expect(updateResult).toBeDefined();
  });

  test('DELETE record', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const delResult = await api.del(`/api/v1/zones/${zoneId}/records/${recordId}`);
    // Successful deletion – no error thrown
    expect(delResult !== undefined || delResult === null).toBe(true);

    // Verify record is gone
    const response = await api.getRaw(`/api/v1/zones/${zoneId}/records`);
    const records = Array.isArray(response.body) ? response.body : response.body?.data;
    const deleted = records?.find((r: any) => r.id === recordId);
    expect(deleted).toBeUndefined();
  });
});
