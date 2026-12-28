import { type Page, type BrowserContext } from '@playwright/test';
import { clearRateLimit } from './db';

export async function loginAsAdmin(page: Page) {
  await login(page, 'admin@nimisto.local', 'DevAdmin1!');
}

export async function loginAsUser(page: Page, email: string, password: string) {
  await login(page, email, password);
}

async function login(page: Page, email: string, password: string) {
  // Login throttling is set to 100 attempts/min in dev environment (security.yaml when@dev)
  await page.goto('/login', { waitUntil: 'domcontentloaded', timeout: 30_000 });
  await page.locator('#_email').fill(email);
  await page.locator('#_password').fill(password);
  // Submit via JS to avoid click auto-wait hanging on 'load' event
  await page.evaluate(() => {
    (document.querySelector('form[action*="login"]') as HTMLFormElement)?.requestSubmit();
  });
  await page.waitForURL(url => !url.pathname.includes('/login'), {
    timeout: 15_000,
    waitUntil: 'domcontentloaded',
  });
}

export async function logout(page: Page) {
  await page.goto('/logout');
  await page.waitForURL('**/login');
}

export async function registerUser(
  page: Page,
  opts: { name: string; email: string; password: string }
) {
  await page.goto('/register');
  await page.locator('#name').fill(opts.name);
  await page.locator('#email').fill(opts.email);
  await page.locator('#password').fill(opts.password);
  await page.locator('#password_confirm').fill(opts.password);
  // Submit the form via JavaScript to avoid Playwright's auto-wait on click
  // which hangs waiting for the 'load' event
  await page.evaluate(() => {
    (document.querySelector('form[action*="register"]') as HTMLFormElement)?.requestSubmit();
  });
  // Wait for navigation to complete
  await page.waitForURL(url => !url.pathname.endsWith('/register'), {
    timeout: 20_000,
    waitUntil: 'domcontentloaded',
  });
}

export async function saveAuthState(page: Page, filePath: string) {
  await page.context().storageState({ path: filePath });
}

export async function ensureLoggedOut(page: Page) {
  // Check if we're logged in by looking for a dashboard element
  const response = await page.goto('/login');
  if (response && response.url().includes('/dashboard')) {
    await logout(page);
  }
}
