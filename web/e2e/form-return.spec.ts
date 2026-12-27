import { type APIRequestContext, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { createAuthedApi, ensureUser } from './support/api';
import { SYSTEM_ADMIN, type Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { PHONE, expectNothingSideways, speak, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-1872: somebody who opens a form's public link while still signed in goes
 * on without a new code. Against the real server: its own form, its own person,
 * and one session for each test, since "Not you?" ends it.
 */

const SUFFIX = Date.now().toString(36);
const HUDA: Credentials = { email: `huda-${SUFFIX}@example.com`, password: `Orbit-${SUFFIX}-walk-7` };
const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };

const WORDS = {
  en: { form: 'Grant request', question: /Title of the project/, start: 'Fill in this form', goOn: 'Carry on where you stopped', status: 'See where it stands', again: 'Fill in a new one', leave: /^Not you\?/, failed: /^Signing out did not work/ },
  ar: { form: 'طلب منحة', leave: /حساب/ },
} as const;

let formId = 0;
let slug = '';

async function made(response: Awaited<ReturnType<APIRequestContext['post']>>): Promise<Record<string, unknown>> {
  expect(response.ok(), `${response.url()}: ${response.status()} ${await response.text()}`).toBe(true);
  return ((await response.json()) as { data: Record<string, unknown> }).data;
}

/** A browser of their own, signed in, or a stranger's when nobody is named. */
async function visitor(browser: Browser, baseURL: string, who: Credentials | null, { phone = false, language = 'en' as Language } = {}): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, ...(phone ? PHONE : {}) });
  const page = await context.newPage();
  if (who !== null) {
    const signedIn = await page.request.post('/api/v1/login', { data: who, headers: HEADERS });
    expect(signedIn.status(), `signing in ${who.email}`).toBe(200);
    if (language === 'ar') expect((await speak(page, 'ar')).ok()).toBe(true);
  }
  return { context, page };
}

const panel = (page: Page) => page.getByTestId('form-signed-in');
/** The box for a code, or the sign-in button where the server sends no email, as in this suite. */
const askedToSignIn = (page: Page) => page.locator('input[type="email"]').or(page.getByRole('link', { name: 'Sign in to fill it in' })).first();
const say = (page: Page, name: string) => panel(page).getByRole('button', { name, exact: true });

test.describe('coming back to a form’s link', () => {
  test.describe.configure({ mode: 'serial' });

  test.beforeAll(async ({ baseURL }) => {
    const api = await createAuthedApi(baseURL!);
    await ensureUser(api, { ...HUDA, role: 'user' });
    formId = (await made(await api.post('/api/v1/forms', { data: { form_key: `return_${SUFFIX}`, name: { en: WORDS.en.form, ar: WORDS.ar.form } } }))).id as number;
    await made(await api.post(`/api/v1/forms/${formId}/fields`, { data: { field_key: 'title', field_type: 'text', required: true, label: { en: 'Title of the project', ar: 'عنوان المشروع' } } }));
    await made(await api.post(`/api/v1/forms/${formId}/publish`));
    await made(await api.post(`/api/v1/forms/${formId}/member-access`));
    slug = (await made(await api.post(`/api/v1/forms/${formId}/public-link`, { data: {} }))).public_slug as string;
    await made(await api.patch(`/api/v1/forms/${formId}`, { data: { public_requires_sign_in: true } }));
    await api.dispose();
  });

  test.afterAll(async ({ baseURL }) => {
    const api = await createAuthedApi(baseURL!);
    await api.delete(`/api/v1/forms/${formId}/public-link`);
    await api.post(`/api/v1/forms/${formId}/archive`);
    await api.dispose();
  });

  test('a stranger and a member of another workspace are asked to sign in, and nobody is named', async ({ browser, baseURL }) => {
    for (const who of [null, SYSTEM_ADMIN]) {
      const { context, page } = await visitor(browser, baseURL!, who);
      const asked = who === null ? null : page.waitForResponse((r) => r.url().includes(`/me/forms/${formId}/draft`));
      await page.goto(`/f/${slug}`);
      if (asked !== null) expect((await asked).status()).toBe(404);
      await expect(askedToSignIn(page)).toBeVisible();
      await expect(panel(page)).toHaveCount(0);
      if (who !== null) await expect(page.locator('body')).not.toContainText(who.email);
      await context.close();
    }
  });

  test('a new form, an unfinished one and a sent one each open where they should', async ({ browser, baseURL }) => {
    test.setTimeout(90_000);
    const words = WORDS.en;
    const { context, page } = await visitor(browser, baseURL!, HUDA);

    await page.goto(`/f/${slug}`);
    await expect(panel(page)).toContainText(HUDA.email);
    await say(page, words.start).click();
    await page.waitForURL(`**/forms/${formId}`);
    const saved = page.waitForResponse((r) => r.url().includes(`/me/forms/${formId}/draft`) && r.request().method() === 'PUT' && r.ok());
    await page.getByLabel(words.question).fill('Orbit study');
    await saved;

    await page.goto(`/f/${slug}`);
    await say(page, words.goOn).click();
    await page.waitForURL(`**/forms/${formId}`);
    await expect(page.getByLabel(words.question)).toHaveValue('Orbit study');
    const sent = page.waitForResponse((r) => r.url().endsWith(`/me/forms/${formId}/submissions`) && r.request().method() === 'POST');
    await page.locator('main form button[type="submit"]').click();
    expect((await sent).status()).toBe(201);

    await page.goto(`/f/${slug}`);
    await expect(say(page, words.again)).toBeVisible();
    await expect(say(page, words.goOn)).toHaveCount(0);
    await say(page, words.status).click();
    await expect(page.locator('main').first()).toContainText(words.form);
    await context.close();
  });

  for (const [language, phone] of [['en', true], ['ar', true], ['ar', false]] as const) {
    test(`the panel fits and speaks ${language} ${phone ? 'on a phone' : 'on a computer'} @pictures`, async ({ browser, baseURL }, testInfo) => {
      const { context, page } = await visitor(browser, baseURL!, HUDA, { phone, language });
      await page.goto(`/f/${slug}`);
      await expect(panel(page)).toContainText(HUDA.email);
      await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
      if (language === 'ar') await expect(panel(page)).not.toContainText(/You are signed in as|Not you/);
      await expectNothingSideways(page);
      if (PICTURES) await picture(page, testInfo, `form-return-${language}-${phone ? 'phone' : 'computer'}`);
      // The language belongs to the person, and the next test reads English.
      await speak(page, 'en');
      await context.close();
    });
  }

  test('a sign-out that fails says so and still names the account; the next one ends the session', async ({ browser, baseURL }, testInfo) => {
    const words = WORDS.en;
    for (const how of ['no connection', 'refused'] as const) {
      const { context, page } = await visitor(browser, baseURL!, HUDA, { phone: how === 'refused' });
      await page.goto(`/f/${slug}`);
      const leave = panel(page).getByRole('button', { name: words.leave });
      const logout = (url: URL) => /\/logout$/.test(url.pathname);
      await page.route(logout, (route) => (how === 'refused' ? route.fulfill({ status: 503, json: { error: 'Try later' } }) : route.abort()));
      await leave.click();
      await expect(panel(page).getByRole('alert')).toHaveText(words.failed);
      await expect(panel(page)).toContainText(HUDA.email);
      if (PICTURES) await picture(page, testInfo, `form-return-still-in-${how === 'refused' ? 'phone' : 'computer'}`);

      await page.unroute(logout);
      await leave.click();
      await expect(askedToSignIn(page)).toBeVisible();
      await expect(page.locator('body')).not.toContainText(HUDA.email);
      expect((await page.request.get(`/api/v1/me/forms/${formId}/draft`)).status()).toBe(401);
      await page.reload();
      await expect(askedToSignIn(page)).toBeVisible();
      await context.close();
    }
  });

  test('another website cannot show the page in a frame', async ({ browser, baseURL }) => {
    const { context, page } = await visitor(browser, baseURL!, HUDA);
    // Another port on this computer is the same site, so the session's cookie does go along: only the page's own refusal protects it here.
    const other = createServer((_, response) => {
      response.setHeader('Content-Type', 'text/html');
      response.end(`<h1>Another website</h1><iframe src="${baseURL}/f/${slug}" width="900" height="700"></iframe>`);
    });
    await new Promise<void>((ready) => other.listen(0, 'localhost', ready));
    try {
      const refused = page.waitForEvent('console', (message) => /frame-ancestors|X-Frame-Options/i.test(message.text()));
      await page.goto(`http://localhost:${(other.address() as AddressInfo).port}/`);
      await refused;
      for (const frame of page.frames().slice(1)) {
        expect(await frame.evaluate(() => document.body?.innerText ?? '').catch(() => '')).not.toContain(HUDA.email);
      }
    } finally {
      other.close();
      await context.close();
    }
  });
});
