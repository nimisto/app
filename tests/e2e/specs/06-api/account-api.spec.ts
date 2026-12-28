import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiClient, createApiKey, type ApiClient } from '../../helpers/api';
import { execute } from '../../helpers/db';
import crypto from 'crypto';

const uid = crypto.randomBytes(4).toString('hex');
const TEST_EMAIL = `e2e-api-account-${uid}@e2e-test.local`;

test.describe.serial('API – Account', () => {
  let user: { id: number; email: string; password: string };
  let apiKey: string;
  let api: ApiClient;

  test.beforeAll(async () => {
    user = await createTestUser({ email: TEST_EMAIL, status: 'active', name: 'API Account User' });
    apiKey = await createApiKey(user.id, {
      name: 'E2E Account API Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write', 'account.read'],
    });
  });

  test.afterAll(async () => {
    await execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-account-%@e2e-test.local')`);
    await execute(`DELETE FROM api_request_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-account-%@e2e-test.local')`);
    await execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-api-account-%@e2e-test.local')`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-api-account-%@e2e-test.local'`);
  });

  test('GET /api/v1/account returns user info', async ({ request }) => {
    api = createApiClient(request, apiKey);
    const response = await api.getRaw('/api/v1/account');

    expect(response.status).toBe(200);
    expect(response.body).toBeDefined();

    const account = response.body.data || response.body;
    expect(account.email || account.user?.email).toBe(TEST_EMAIL);
  });

  test('GET with invalid API key returns 401', async ({ request }) => {
    const badApi = createApiClient(request, 'nim_invalid_account_key_000000');
    const response = await badApi.getRaw('/api/v1/account');

    expect(response.status).toBe(401);
  });
});
