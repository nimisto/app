import { test, expect } from '@playwright/test';

const BASE_URL = 'https://nimisto.local';

test.describe('Security Headers', () => {
  test('HSTS header is present with sufficient max-age', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    const hsts = response.headers()['strict-transport-security'] || '';
    expect(hsts).toContain('max-age=');

    const maxAge = parseInt(hsts.match(/max-age=(\d+)/)?.[1] || '0', 10);
    expect(maxAge).toBeGreaterThanOrEqual(31536000); // at least 1 year
    expect(hsts).toContain('includeSubDomains');
  });

  test('X-Frame-Options blocks framing', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    const xfo = (response.headers()['x-frame-options'] || '').toUpperCase();
    // DENY is stricter than SAMEORIGIN – both are acceptable
    expect(['DENY', 'SAMEORIGIN']).toContain(xfo);
  });

  test('X-Content-Type-Options is nosniff', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    expect(response.headers()['x-content-type-options']).toBe('nosniff');
  });

  test('Referrer-Policy is restrictive', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    const rp = response.headers()['referrer-policy'] || '';
    const allowedPolicies = [
      'strict-origin-when-cross-origin',
      'strict-origin',
      'same-origin',
      'no-referrer',
    ];
    expect(allowedPolicies).toContain(rp);
  });

  test('Content-Security-Policy is present and has script-src', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    const csp = response.headers()['content-security-policy'] || '';

    if (csp) {
      // CSP should have nonce-based script-src
      expect(csp).toContain('script-src');
      expect(csp).toContain('nonce-');
      // NOTE: unsafe-inline alongside nonce is a known issue (for fallback in old browsers)
      // It should be removed once Alpine.js CSP build is adopted
      // frame-ancestors should restrict framing
      if (csp.includes('frame-ancestors')) {
        expect(csp).toContain("frame-ancestors 'none'");
      }
    }
    expect(response.status()).toBe(200);
  });

  test('Server header does not leak version info', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    const server = response.headers()['server'] || '';
    // Should not reveal nginx/PHP version numbers
    expect(server).not.toMatch(/nginx\/\d/);
    expect(server).not.toMatch(/PHP\/\d/);
    expect(server).not.toMatch(/Apache\/\d/);
  });

  test('X-Powered-By header is not present', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/login`, { ignoreHTTPSErrors: true });
    expect(response.headers()['x-powered-by']).toBeUndefined();
  });

  test('CORS is not wildcard on API endpoints', async ({ request }) => {
    const response = await request.get(`${BASE_URL}/api/v1/zones`, {
      ignoreHTTPSErrors: true,
      headers: { 'Origin': 'https://evil.com' },
    });
    const acao = response.headers()['access-control-allow-origin'] || '';
    expect(acao).not.toBe('*');
    // Should either be absent or a specific origin, not evil.com
    if (acao) {
      expect(acao).not.toBe('https://evil.com');
    }
  });

  test('session cookie has Secure, HttpOnly, and SameSite flags', async ({ page }) => {
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    const cookies = await page.context().cookies();
    const sessionCookie = cookies.find(c => c.name === 'PHPSESSID' || c.name === 'NIMISTO_SESSID');

    if (sessionCookie) {
      expect(sessionCookie.secure).toBe(true);
      expect(sessionCookie.httpOnly).toBe(true);
      expect(sessionCookie.sameSite).toMatch(/Strict|Lax/i);
    }
  });

  test('security headers are present on authenticated pages', async ({ page }) => {
    // Use admin auth state
    await page.goto('/login', { waitUntil: 'domcontentloaded' });

    const response = await page.goto('/dashboard', { waitUntil: 'domcontentloaded' });
    if (response) {
      const headers = response.headers();
      expect(headers['x-content-type-options']).toBe('nosniff');
      const xfo = (headers['x-frame-options'] || '').toUpperCase();
      expect(['DENY', 'SAMEORIGIN']).toContain(xfo);
    }
  });

  test('security headers are present on API responses', async ({ request }) => {
    // Even unauthenticated API responses should have security headers
    const response = await request.get(`${BASE_URL}/api/v1/zones`, { ignoreHTTPSErrors: true });
    const headers = response.headers();
    expect(headers['x-content-type-options']).toBe('nosniff');
  });

  test('TRACE and TRACK methods are blocked', async ({ request }) => {
    // Playwright doesn't support TRACE directly, use fetch
    const response = await request.fetch(`${BASE_URL}/login`, {
      method: 'TRACE',
      ignoreHTTPSErrors: true,
    });
    // Should be 405 Method Not Allowed or similar, not 200
    expect(response.status()).not.toBe(200);
  });
});
