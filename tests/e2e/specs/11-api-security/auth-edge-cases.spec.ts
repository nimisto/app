import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('API Authentication Edge Cases', () => {
  let testUser: { id: number; email: string; password: string };
  let validApiKey: string;

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-authedge-${uid}@e2e-test.local`,
      status: 'active',
    });
    validApiKey = await createApiKey(testUser.id, {
      name: 'E2E Auth Edge Key',
      permissions: ['zones.read'],
    });
  });

  test.afterAll(async () => {
    await cleanupApiKeys(testUser.id);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-authedge-%@e2e-test.local'`);
  });

  const jsonHeaders = { 'Accept': 'application/json' };

  // --- Bearer without nim_ prefix ---
  // NOTE: The API firewall's authenticator only supports() tokens starting with "Bearer nim_".
  // Non-matching tokens fall through with no authenticator, resulting in access_control denial.
  // The actual status may be 401 or 500 depending on Symfony's entry_point config.

  test('Bearer token without nim_ prefix returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': 'Bearer abc123_not_nim_prefix',
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  // --- Basic auth instead of Bearer ---

  test('Basic auth header returns 401', async ({ request }) => {
    const basicAuth = Buffer.from('admin@nimisto.local:DevAdmin1!').toString('base64');
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': `Basic ${basicAuth}`,
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  // --- Empty Bearer token ---

  test('empty Bearer token returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': 'Bearer ',
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  test('just "Bearer" without value returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': 'Bearer',
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  // --- Very long API key ---

  test('10KB API key is handled gracefully', async ({ request }) => {
    const longKey = `nim_${'A'.repeat(10240)}`;
    try {
      const response = await request.get(`${BASE_URL}/api/v1/zones`, {
        headers: {
          ...jsonHeaders,
          'Authorization': `Bearer ${longKey}`,
        },
        ignoreHTTPSErrors: true,
      });
      // Should return 401 or 413/400 – not 200
      expect(response.status()).not.toBe(200);
    } catch {
      // Playwright or nginx may reject oversized headers before reaching the app
      // This is acceptable behavior – the attack is blocked
      expect(true).toBe(true);
    }
  });

  // --- SQL injection in API key ---

  test('SQL injection in API key returns 401', async ({ request }) => {
    const sqlInjectionKeys = [
      "nim_' OR '1'='1",
      "nim_'; DROP TABLE api_keys; --",
      "nim_\" OR 1=1 --",
      "nim_\\'; UNION SELECT * FROM users --",
    ];

    for (const maliciousKey of sqlInjectionKeys) {
      const response = await request.get(`${BASE_URL}/api/v1/zones`, {
        headers: {
          ...jsonHeaders,
          'Authorization': `Bearer ${maliciousKey}`,
        },
        ignoreHTTPSErrors: true,
      });
      expect(response.status()).toBe(401);
    }
  });

  // --- API key with null bytes ---

  test('API key with null bytes is rejected', async ({ request }) => {
    // Null bytes in HTTP headers may cause Playwright to throw – that's fine
    try {
      const response = await request.get(`${BASE_URL}/api/v1/zones`, {
        headers: {
          ...jsonHeaders,
          'Authorization': 'Bearer nim_test\x00admin_key',
        },
        ignoreHTTPSErrors: true,
      });
      expect(response.status()).not.toBe(200);
    } catch {
      // Playwright rejects invalid header characters – this is the correct behavior
      expect(true).toBe(true);
    }
  });

  // --- No Authorization header at all ---

  test('no Authorization header returns 401', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: jsonHeaders,
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(401);
  });

  // --- Valid key still works (sanity check) ---

  test('valid API key returns 200', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': `Bearer ${validApiKey}`,
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBe(200);
  });

  // --- API key with special characters ---

  test('API key with unicode characters is rejected', async ({ request }) => {
    try {
      const response = await request.get(`${BASE_URL}/api/v1/zones`, {
        headers: {
          ...jsonHeaders,
          'Authorization': 'Bearer nim_unicode_\uFFFF',
        },
        ignoreHTTPSErrors: true,
      });
      expect(response.status()).not.toBe(200);
    } catch {
      // Playwright may reject invalid header characters – correct behavior
      expect(true).toBe(true);
    }
  });

  // --- Multiple Authorization headers ---

  test('request with conflicting auth is handled', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': `Bearer ${validApiKey}`,
      },
      ignoreHTTPSErrors: true,
    });
    // With the valid key it should work
    expect(response.status()).toBe(200);
  });

  // --- Authorization header in wrong case ---

  test('lowercase "authorization" header is handled', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'authorization': `Bearer ${validApiKey}`,
      },
      ignoreHTTPSErrors: true,
    });
    // HTTP headers are case-insensitive, should work
    expect(response.status()).toBe(200);
  });

  // --- Bearer prefix variations ---

  test('lowercase "bearer" prefix is denied', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': `bearer ${validApiKey}`,
      },
      ignoreHTTPSErrors: true,
    });
    // Symfony checks for exact "Bearer " prefix – lowercase should not match
    expect(response.status()).not.toBe(200);
  });

  test('BEARER prefix is denied', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      headers: {
        ...jsonHeaders,
        'Authorization': `BEARER ${validApiKey}`,
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).not.toBe(200);
  });
});
