import { type Page } from '@playwright/test';

/**
 * Navigate to a page, waiting only for DOM content (not full load).
 */
export async function navigateTo(page: Page, path: string) {
  await page.goto(path, { waitUntil: 'domcontentloaded' });
}

/**
 * Submit the first form on the page via JS and wait for navigation.
 * Use this instead of clicking submit buttons to avoid 'load' event timeouts.
 */
export async function submitForm(page: Page, opts: {
  formSelector?: string;
  waitForUrl?: string | RegExp | ((url: URL) => boolean);
  timeout?: number;
} = {}) {
  const selector = opts.formSelector || 'form';
  const timeout = opts.timeout || 15_000;

  if (opts.waitForUrl) {
    await Promise.all([
      page.waitForURL(opts.waitForUrl, { waitUntil: 'domcontentloaded', timeout }),
      page.evaluate((sel) => {
        (document.querySelector(sel) as HTMLFormElement)?.requestSubmit();
      }, selector),
    ]);
  } else {
    // Just submit and wait for any navigation
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout }),
      page.evaluate((sel) => {
        (document.querySelector(sel) as HTMLFormElement)?.requestSubmit();
      }, selector),
    ]);
  }
}

/**
 * Click a button/link and wait for navigation.
 * Use noWaitAfter to avoid the default click auto-wait.
 */
export async function clickAndNavigate(page: Page, selector: string, opts: {
  waitForUrl?: string | RegExp | ((url: URL) => boolean);
  timeout?: number;
} = {}) {
  const timeout = opts.timeout || 15_000;

  if (opts.waitForUrl) {
    await Promise.all([
      page.waitForURL(opts.waitForUrl, { waitUntil: 'domcontentloaded', timeout }),
      page.locator(selector).click({ noWaitAfter: true }),
    ]);
  } else {
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout }),
      page.locator(selector).click({ noWaitAfter: true }),
    ]);
  }
}

/**
 * Fill a form field by label text (more resilient than by ID).
 */
export async function fillByLabel(page: Page, label: string, value: string) {
  const field = page.locator(`label:has-text("${label}") + * input, label:has-text("${label}") + * textarea, label:has-text("${label}") ~ div input`).first();
  await field.fill(value);
}
