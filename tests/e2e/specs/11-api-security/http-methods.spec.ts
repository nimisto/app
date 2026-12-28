import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('HTTP Method Security', () => {
  let testUser: { id: number; email: string; password: string };
  let apiKey: string;

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-methods-${uid}@e2e-test.local`,
      status: 'active',
    });
    apiKey = await createApiKey(testUser.id, {
      name: 'E2E Methods Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    await cleanupApiKeys(testUser.id);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-methods-%@e2e-test.local'`);
  });

  const headers = () => ({
    'Authorization': `Bearer ${apiKey}`,
    'Accept': 'application/json',
  });

  // --- PATCH on non-PATCH endpoints ---

  test('PATCH on /api/v1/zones is rejected', async ({ request }) => {
    const response = await request.patch(`${BASE_URL}/api/v1/zones`, {
      headers: headers(),
      data: {},
      ignoreHTTPSErrors: true,
    });
    // Should be 405 or similar error, not 200
    expect(response.status()).not.toBe(200);
    expect(response.status()).not.toBe(201);
  });

  // --- OPTIONS for CORS preflight ---

  test('OPTIONS request returns 204 for CORS preflight', async ({ request }) => {
    const response = await request.fetch(`${BASE_URL}/api/v1/zones`, {
      method: 'OPTIONS',
      headers: {
        'Origin': 'https://nimisto.local',
        'Access-Control-Request-Method': 'GET',
        'Access-Control-Request-Headers': 'Authorization',
      },
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).toBe(204);

    // Should include CORS headers
    const headers = response.headers();
    expect(headers['access-control-allow-methods']).toContain('GET');
  });

  // --- HEAD requests ---

  test('HEAD request returns headers without body', async ({ request }) => {
    const response = await request.head(`${BASE_URL}/api/v1/zones`, {
      headers: headers(),
      ignoreHTTPSErrors: true,
    });

    // HEAD should work and return the same status as GET
    // (either 200 if authenticated, or redirect)
    expect(response.status()).not.toBe(500);

    // Body should be empty for HEAD
    const body = await response.text();
    expect(body).toBe('');
  });

  // --- TRACE method ---

  test('TRACE method is blocked', async ({ request }) => {
    const response = await request.fetch(`${BASE_URL}/api/v1/zones`, {
      method: 'TRACE',
      headers: headers(),
      ignoreHTTPSErrors: true,
    });

    // TRACE should be blocked – 405 or similar
    expect(response.status()).not.toBe(200);
  });

  // --- X-HTTP-Method-Override ---

  test('X-HTTP-Method-Override header does not change method', async ({ request }) => {
    // Send a POST with X-HTTP-Method-Override: DELETE
    // This should NOT actually delete anything
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...headers(),
        'X-HTTP-Method-Override': 'DELETE',
        'Content-Type': 'application/json',
      },
      data: {},
      ignoreHTTPSErrors: true,
    });

    // Should be treated as a POST (validation error), not a DELETE
    // 204 would mean delete succeeded – that must not happen
    expect(response.status()).not.toBe(204);
  });

  // --- PUT on collection endpoints ---

  test('PUT on /api/v1/zones collection is rejected', async ({ request }) => {
    const response = await request.put(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...headers(),
        'Content-Type': 'application/json',
      },
      data: { domain: 'test.com' },
      ignoreHTTPSErrors: true,
    });

    // Should not succeed – 405 or other error
    expect(response.status()).not.toBe(200);
    expect(response.status()).not.toBe(201);
  });

  // --- DELETE on collection endpoints ---

  test('DELETE on /api/v1/zones collection is rejected', async ({ request }) => {
    const response = await request.delete(`${BASE_URL}/api/v1/zones`, {
      headers: headers(),
      ignoreHTTPSErrors: true,
    });

    // Should not succeed
    expect(response.status()).not.toBe(200);
    expect(response.status()).not.toBe(204);
  });
});
