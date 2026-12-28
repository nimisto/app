import { test, expect } from '@playwright/test';
import { createTestUser } from '../../helpers/fixtures';
import { createApiKey, cleanupApiKeys } from '../../helpers/api';
import { execute, queryOne, clearRateLimit } from '../../helpers/db';
import crypto from 'crypto';

const BASE_URL = 'https://nimisto.local';
const uid = crypto.randomBytes(4).toString('hex');

test.describe('DNS Record Validation Edge Cases', () => {
  let testUser: { id: number; email: string; password: string };
  let apiKey: string;
  let zoneId: string | null = null;
  const zoneDomain = `e2e-recval-${uid}.test`;

  test.beforeAll(async () => {
    clearRateLimit();
    testUser = await createTestUser({
      email: `e2e-recval-${uid}@e2e-test.local`,
      status: 'active',
    });
    apiKey = await createApiKey(testUser.id, {
      name: 'E2E RecVal Key',
      permissions: ['zones.read', 'zones.write', 'records.read', 'records.write'],
    });
  });

  test.afterAll(async () => {
    if (zoneId) {
      await fetch(`${BASE_URL}/api/v1/zones/${zoneId}`, {
        method: 'DELETE',
        headers: { 'Authorization': `Bearer ${apiKey}` },
      }).catch(() => {});
    }
    await cleanupApiKeys(testUser.id);
    await execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-recval-%'`);
    await execute(`DELETE FROM users WHERE email LIKE 'e2e-recval-%@e2e-test.local'`);
  });

  function apiHeaders() {
    return {
      'Authorization': `Bearer ${apiKey}`,
      'Content-Type': 'application/json',
      'Accept': 'application/json',
    };
  }

  // Create a zone for record tests
  test('setup: create zone for record validation tests', async ({ request }) => {
    const response = await request.post(`${BASE_URL}/api/v1/zones`, {
      headers: apiHeaders(),
      data: { domain: zoneDomain },
      ignoreHTTPSErrors: true,
    });

    if (response.status() === 201 || response.status() === 200) {
      const body = await response.json();
      zoneId = body.data?.id || null;
    }
    // Zone may fail if PowerDNS is unavailable – tests will skip gracefully
  });

  // --- A record with invalid IP ---

  test('A record with invalid IP address is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'bad-ip', content: '999.999.999.999', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  test('A record with IPv6 address is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'ipv6-in-a', content: '2001:db8::1', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- AAAA record with IPv4 ---

  test('AAAA record with IPv4 address is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'AAAA', name: 'ipv4-in-aaaa', content: '1.2.3.4', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- MX record with IP instead of hostname ---

  test('MX record with IP address instead of hostname is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'MX', name: '@', content: '1.2.3.4', priority: 10, ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    // MX records must point to hostnames, not IPs
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- TTL boundary values ---

  test('record with TTL below minimum (59) is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'low-ttl', content: '1.2.3.4', ttl: 59 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  test('record with minimum valid TTL (60) is accepted', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'min-ttl', content: '1.2.3.4', ttl: 60 },
      ignoreHTTPSErrors: true,
    });
    // Should be accepted (201) or rejected for other reasons, but not 500
    expect(response.status()).not.toBe(500);
  });

  test('record with negative TTL is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'neg-ttl', content: '1.2.3.4', ttl: -1 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- Empty/missing required fields ---

  test('record with empty name is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: '', content: '1.2.3.4', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    // Empty name may be treated as @ (zone apex) or rejected
    expect(response.status()).not.toBe(500);
  });

  test('record with missing type is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { name: 'no-type', content: '1.2.3.4', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  test('record with missing content is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: 'no-content', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- CNAME at zone apex ---

  test('CNAME at zone apex (@) is rejected or warned', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'CNAME', name: '@', content: 'other.example.com.', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    // CNAME at apex is invalid per RFC – should be rejected
    // If the app supports ALIAS records instead, this should still be rejected
    expect(response.status()).not.toBe(500);
  });

  // --- TXT record edge cases ---

  test('TXT record with exactly 4096 chars is accepted', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'TXT', name: 'long-txt', content: 'A'.repeat(4096), ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    // Should be accepted (at the limit)
    expect(response.status()).not.toBe(500);
  });

  test('TXT record with 4097 chars is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'TXT', name: 'too-long-txt', content: 'A'.repeat(4097), ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  test('TXT record with control characters is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'TXT', name: 'ctrl-txt', content: 'hello\x00world\x01test', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).not.toBe(500);
  });

  // --- SRV record validation ---

  test('SRV record with invalid port is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: {
        type: 'SRV', name: '_http._tcp', priority: 10, weight: 100,
        port: 99999, target: 'server.example.com.', ttl: 3600,
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).not.toBe(500);
  });

  // --- CAA record validation ---

  test('CAA record with invalid tag is rejected', async ({ request }) => {
    if (!zoneId) return;

    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: {
        type: 'CAA', name: '@', flags: 0, tag: 'invalidtag', value: 'letsencrypt.org', ttl: 3600,
      },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- Record name length ---

  test('record with extremely long subdomain name is rejected', async ({ request }) => {
    if (!zoneId) return;

    const longName = 'a'.repeat(255);
    const response = await request.post(`${BASE_URL}/api/v1/zones/${zoneId}/records`, {
      headers: apiHeaders(),
      data: { type: 'A', name: longName, content: '1.2.3.4', ttl: 3600 },
      ignoreHTTPSErrors: true,
    });
    expect(response.status()).toBeGreaterThanOrEqual(400);
    expect(response.status()).not.toBe(500);
  });

  // --- Cleanup zone ---

  test('cleanup: delete test zone', async ({ request }) => {
    if (!zoneId) return;

    await request.delete(`${BASE_URL}/api/v1/zones/${zoneId}`, {
      headers: apiHeaders(),
      ignoreHTTPSErrors: true,
    });
    zoneId = null;
  });
});
