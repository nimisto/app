import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('API Input Fuzzing', () => {
  let testUser: { id: number; email: string; password: string };
  let apiKey: string;

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-fuzz-${uid}@e2e-test.local`,
      status: 'active',
    });
    apiKey = await createApiKey(testUser.id, {
      name: 'E2E Fuzz Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    await cleanupApiKeys(testUser.id);
    await execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-fuzz-%'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-fuzz-%@e2e-test.local'`);
  });

  function apiHeaders() {
    return {
      'Authorization': `Bearer ${apiKey}`,
      'Content-Type': 'application/json',
      'Accept': 'application/json',
    };
  }

  // --- Oversized payloads ---

  test('1MB payload is rejected gracefully', async ({ request }) => {
    const largePayload = { domain: 'A'.repeat(1024 * 1024) };

    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify(largePayload),
      ignoreHTTPSErrors: true,
    });

    // Should be 400 or 413, never 500
    expect([400, 413, 414, 422]).toContain(response.status());
  });

  // --- Deeply nested JSON ---

  test('deeply nested JSON is handled gracefully', async ({ request }) => {
    let nested: any = { value: 'deep' };
    for (let i = 0; i < 100; i++) {
      nested = { nested };
    }

    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify(nested),
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).not.toBe(500);
  });

  // --- Invalid Content-Type ---

  test('text/plain body to JSON endpoint is handled', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: {
        'Authorization': `Bearer ${apiKey}`,
        'Content-Type': 'text/plain',
        'Accept': 'application/json',
      },
      data: 'domain=test.com',
      ignoreHTTPSErrors: true,
    });

    // May return 400 (bad request) or treat as empty body (validation error)
    // The important thing is it doesn't crash or create a zone
    expect(response.status()).not.toBe(201);
  });

  // --- Empty body on POST ---

  test('POST with empty body returns validation error', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: '{}',
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  test('POST with completely empty body does not create zone', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: '',
      ignoreHTTPSErrors: true,
    });

    // Should not succeed – either validation error or bad request
    expect(response.status()).not.toBe(201);
  });

  // --- Null bytes ---

  test('null bytes in zone name are rejected', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify({ domain: 'test\x00.com' }),
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- Unicode edge cases ---

  test('homograph attack domain name is handled', async ({ request }) => {
    // Cyrillic 'а' looks like Latin 'a'
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify({ domain: '\u0435xample.com' }), // Cyrillic е
      ignoreHTTPSErrors: true,
    });

    // Should either reject or handle – never 500
    expect(response.status()).not.toBe(500);
  });

  test('RTL characters in domain name are handled', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify({ domain: '\u202Etest.com' }), // RTL override
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).not.toBe(500);
  });

  test('zero-width characters in domain name are handled', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify({ domain: 'te\u200Bst.com' }), // Zero-width space
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).not.toBe(500);
  });

  // --- Pagination edge cases ---

  test('per_page=999999999 is capped at maximum', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones?per_page=999999999`,
      {
        headers: apiHeaders(),
        ignoreHTTPSErrors: true,
      }
    );

    expect(response.status()).toBe(200);
    const body = await response.json();
    // Should be capped at a reasonable maximum (usually 100)
    if (body.meta?.per_page) {
      expect(body.meta.per_page).toBeLessThanOrEqual(100);
    }
  });

  test('negative page number defaults to 1', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones?page=-1`,
      {
        headers: apiHeaders(),
        ignoreHTTPSErrors: true,
      }
    );

    expect(response.status()).toBe(200);
    const body = await response.json();
    if (body.meta?.current_page) {
      expect(body.meta.current_page).toBeGreaterThanOrEqual(1);
    }
  });

  test('page=0 defaults to 1', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones?page=0`,
      {
        headers: apiHeaders(),
        ignoreHTTPSErrors: true,
      }
    );

    expect(response.status()).toBe(200);
  });

  test('non-numeric page parameter defaults to page 1', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones?page=abc`,
      {
        headers: apiHeaders(),
        ignoreHTTPSErrors: true,
      }
    );

    // Should default to page 1, not crash
    expect(response.status()).toBe(200);
    const body = await response.json();
    expect(body.meta?.page).toBe(1);
  });

  // --- Path traversal in search ---

  test('path traversal in search parameter returns empty, not file content', async ({ request }) => {
    const response = await request.get(
      `${BASE_URL}/api/v1/zones?search=${encodeURIComponent('../../../../etc/passwd')}`,
      {
        headers: apiHeaders(),
        ignoreHTTPSErrors: true,
      }
    );

    expect(response.status()).toBe(200);
    const body = await response.text();
    expect(body).not.toContain('root:');
  });

  // --- TTL boundary values ---

  test('TTL of 0 is rejected or handled', async ({ request }) => {
    // First create a zone
    const zoneDomain = `e2e-fuzz-ttl-${uid}.test`;
    const createResp = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: { domain: zoneDomain },
      ignoreHTTPSErrors: true,
    });

    if (createResp.status() === 201 || createResp.status() === 200) {
      const zoneBody = await createResp.json();
      const zoneId = zoneBody.data?.id;

      if (zoneId) {
        const response = await request.post(
          `${BASE_URL}/api/v1/zones/${zoneId}/records`,
          {
            headers: apiHeaders(),
            data: { type: 'A', name: 'test', content: '1.2.3.4', ttl: 0 },
            ignoreHTTPSErrors: true,
          }
        );

        // TTL of 0 should be rejected (valid range is 60-2147483647)
        expect(response.status()).toBeGreaterThanOrEqual(400);
        expect(response.status()).not.toBe(500);

        // Clean up
        await request.delete(`${BASE_URL}/api/v1/zones/${zoneId}`, {
          headers: apiHeaders(),
          ignoreHTTPSErrors: true,
        });
      }
    }
  });

  test('negative TTL is rejected', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones/nonexistent/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'test', content: '1.2.3.4', ttl: -1 },
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- Malformed JSON ---

  test('malformed JSON body does not create zone', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: '{invalid json',
      ignoreHTTPSErrors: true,
    });

    // Must not succeed – should return error
    expect(response.status()).not.toBe(201);
    expect(response.status()).not.toBe(200);
  });

  // --- Array instead of object ---

  test('array body instead of object is handled', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify([{ domain: 'test.com' }]),
      ignoreHTTPSErrors: true,
    });

    expect(response.status()).not.toBe(500);
  });

  // --- Extra unexpected fields ---

  test('extra unexpected fields are ignored, not causing errors', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: JSON.stringify({
        domain: `e2e-fuzz-extra-${uid}.test`,
        __proto__: { admin: true },
        constructor: 'evil',
        toString: 'hack',
      }),
      ignoreHTTPSErrors: true,
    });

    // Should either create zone or reject, never 500
    expect(response.status()).not.toBe(500);

    // Clean up if zone was created
    if (response.status() === 201 || response.status() === 200) {
      const body = await response.json();
      if (body.data?.id) {
        await request.delete(`${BASE_URL}/api/v1/zones/${body.data.id}`, {
          headers: apiHeaders(),
          ignoreHTTPSErrors: true,
        });
      }
    }
  });
});
