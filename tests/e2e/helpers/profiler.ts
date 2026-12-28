import { type Page, type APIRequestContext } from '@playwright/test';

/**
 * Extract the Symfony profiler token from a response.
 * Works with both direct responses and intercepted POST responses (redirects).
 */
export function getProfilerToken(headers: Record<string, string>): string | null {
  // Try both header name variations
  return headers['x-debug-token'] || headers['X-Debug-Token'] || null;
}

/**
 * After a form POST that triggers an email (registration, password reset, etc.),
 * intercept the profiler token from the server response and extract the email content.
 *
 * Usage:
 *   const emailContent = await interceptEmail(page, async () => {
 *     await page.locator('button[type="submit"]').click();
 *   });
 *   const verifyUrl = extractUrlFromEmail(emailContent, /\/verify-email\/[a-f0-9]{64}/);
 */
export async function interceptEmail(
  page: Page,
  triggerAction: () => Promise<void>,
  { urlPattern = '**/register' }: { urlPattern?: string } = {}
): Promise<string | null> {
  // Listen for the POST response to capture the profiler token
  const responsePromise = page.waitForResponse(
    resp => resp.request().method() === 'POST' && resp.url().includes(urlPattern.replace('**', '')),
    { timeout: 15_000 }
  );

  await triggerAction();

  const response = await responsePromise;
  const headers = await response.allHeaders();
  const token = getProfilerToken(headers);

  if (!token) {
    return null;
  }

  return await fetchEmailFromProfiler(page.request, token);
}

/**
 * Fetch the email content from the Symfony profiler using the debug token.
 */
async function fetchEmailFromProfiler(
  request: APIRequestContext,
  debugToken: string
): Promise<string | null> {
  try {
    // Fetch the profiler data for the mailer panel
    const profilerResponse = await request.get(
      `https://nimisto.local/_profiler/${debugToken}?panel=mailer`,
      { ignoreHTTPSErrors: true }
    );

    if (!profilerResponse.ok()) {
      return null;
    }

    const html = await profilerResponse.text();
    return html;
  } catch {
    return null;
  }
}

/**
 * Extract a URL matching a pattern from the profiler email HTML content.
 */
export function extractUrlFromEmail(profilerHtml: string, pattern: RegExp): string | null {
  const match = profilerHtml.match(pattern);
  return match ? match[0] : null;
}

/**
 * Extract verification token from profiler email HTML.
 * The email contains a link like: https://nimisto.local/verify-email/{64-char-hex-token}
 */
export function extractVerificationUrl(profilerHtml: string): string | null {
  return extractUrlFromEmail(profilerHtml, /\/verify-email\/[a-f0-9]{64}/);
}

/**
 * Extract password reset URL from profiler email HTML.
 */
export function extractPasswordResetUrl(profilerHtml: string): string | null {
  return extractUrlFromEmail(profilerHtml, /\/password\/reset\/[a-f0-9]+/);
}
