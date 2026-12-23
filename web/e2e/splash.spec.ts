import { join } from 'node:path';
import { readFile } from 'node:fs/promises';
import { test, expect, type APIRequestContext, type Browser, type Page, type TestInfo } from '@playwright/test';
import { ADMIN, REGULAR_USER, SYSTEM_ADMIN, type Credentials } from './support/constants';
import { createAuthedApi } from './support/api';
import { LoginPage } from './support/pages';
import { zipPluginDir } from './support/plugin-zip';

/**
 * Splash screens after sign-in, on the real server (docs/design/52-splash-screens.md).
 *
 * Each test signs in afresh, because a splash opens once for each sign-in. What
 * a test publishes is ended and deleted after it, so no other spec meets a
 * splash. Pictures of the settings pages are attached to the report.
 */
const FIXTURE = join(__dirname, 'fixtures', 'plugin-upload', 'SplashFixture');
const PICTURE = join(FIXTURE, 'pictures', 'hills.png');
const SETTINGS = '/admin/settings/splash-screens';
const ALL_ON = { new: true, tips: true, offers: true };
/** A second workspace, kept: the server only closes one after confirming who asks. */
const NORTHWIND: Credentials = { email: 'northwind-admin@example.com', password: 'Northwind-e2e-4821' };

const words = (heading: string) => ({
  en: { heading, body: 'A few words about it.', button: 'Have a look', alt: 'Hills under the sun' },
  ar: { heading: `${heading} ع`, body: 'كلمات قليلة عنه.', button: 'ألقِ نظرة', alt: 'تلال تحت الشمس' },
});

let operator: APIRequestContext;
let admin: APIRequestContext;
let made: { api: APIRequestContext; id: number }[] = [];

async function dataOf<T>(sent: Promise<{ ok(): boolean; text(): Promise<string>; url(): string }>): Promise<T> {
  const response = await sent;
  const text = await response.text();
  expect(response.ok(), `${response.url()}: ${text}`).toBeTruthy();
  return (JSON.parse(text) as { data: T }).data;
}

async function draft(api: APIRequestContext, heading: string, more: Record<string, unknown> = {}): Promise<number> {
  const { id } = await dataOf<{ id: number }>(api.post('/api/v1/splashes', { data: { texts: words(heading), link: '/settings', ...more } }));
  made.push({ api, id });
  const file = { name: 'hills.png', mimeType: 'image/png', buffer: await readFile(PICTURE) };
  await dataOf(api.post(`/api/v1/splashes/${id}/picture`, { multipart: { file } }));
  return id;
}

async function published(api: APIRequestContext, heading: string, more: Record<string, unknown> = {}): Promise<number> {
  const id = await draft(api, heading, more);
  await dataOf(api.post(`/api/v1/splashes/${id}/publish`));
  return id;
}

/** A page of a browser nobody has signed in with, in this language and mode. */
async function newPage(browser: Browser, { language = 'en', easy = false, phone = false } = {}): Promise<Page> {
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] }, viewport: phone ? { width: 390, height: 844 } : { width: 1360, height: 1000 } });
  const page = await context.newPage();
  // Answered here, not saved: the test accounts stay as other specs expect them.
  await page.route('**/api/v1/me/display-preferences', async (route) => {
    const response = await route.fetch();
    if (!response.ok()) return route.fulfill({ response });
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, data: { ...body.data, appMode: easy ? 'easy' : 'full' } } });
  });
  await page.route('**/api/v1/settings/language', async (route) => {
    const response = await route.fetch();
    if (!response.ok()) return route.fulfill({ response });
    await route.fulfill({ response, json: { ...(await response.json()), language_code: language } });
  });
  return page;
}

async function signIn(page: Page, who: Credentials, next?: string): Promise<void> {
  const login = new LoginPage(page);
  await login.goto();
  if (next !== undefined) {
    await page.goto(`/login?next=${encodeURIComponent(next)}`);
    await expect(login.signInButton).toBeEnabled();
  }
  await login.submit(who);
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

/** The queue has had its time and nothing opened. */
async function expectNoSplash(page: Page): Promise<void> {
  await page.waitForTimeout(4000);
  await expect(page.getByTestId('splash')).toHaveCount(0);
}

const answered = (page: Page) => page.waitForResponse((r) => /\/me\/splash\/\d+$/.test(new URL(r.url()).pathname) && !(r.request().postData() ?? '').includes('"shown"'));

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ baseURL }) => {
  operator = await createAuthedApi(baseURL!, SYSTEM_ADMIN);
  admin = await createAuthedApi(baseURL!, ADMIN);
});

test.afterEach(async () => {
  for (const { api, id } of made) {
    await api.post(`/api/v1/splashes/${id}/end`);
    await api.delete(`/api/v1/splashes/${id}`);
  }
  made = [];
  await admin.put('/api/v1/splashes/settings', { data: { shows: ALL_ON } });
});

test.afterAll(async () => {
  await operator.post('/api/v1/plugins/SplashFixture/uninstall', { data: { force: true, now: true } });
  await operator.dispose();
  await admin.dispose();
});

test("the operator's splash reaches every workspace, and Dismiss ends it for that person", async ({ browser, baseURL }) => {
  const first = await operator.post('/api/v1/tenants', { data: { name: 'Northwind', admin: NORTHWIND } });
  // Refused when an earlier run made it.
  if (!first.ok()) expect([400, 409, 422], await first.text()).toContain(first.status());
  const northwind = await createAuthedApi(baseURL!, NORTHWIND);
  const id = await published(operator, 'New on the platform', { kind: 'new' });

  const there = await dataOf<{ id: number; from: string; required: boolean }>(northwind.get('/api/v1/me/splash'));
  expect(there).toMatchObject({ id, from: 'operator', required: false });
  await northwind.dispose();

  const page = await newPage(browser);
  await signIn(page, REGULAR_USER);
  const splash = page.getByRole('dialog', { name: 'New on the platform' });
  await expect(splash).toBeVisible();
  await expect(splash.getByRole('img', { name: 'Hills under the sun' })).toBeVisible();
  const kept = answered(page);
  await splash.getByRole('button', { name: 'Dismiss' }).click();
  expect((await kept).status()).toBe(204);
  await expect(splash).toHaveCount(0);
  await page.context().close();

  const again = await newPage(browser);
  await signIn(again, REGULAR_USER);
  await expectNoSplash(again);
  await again.context().close();

  // Somebody else in the same workspace still has it, and later means the next sign-in, not a reload.
  const other = await newPage(browser);
  await signIn(other, ADMIN);
  await other.getByTestId('splash').getByRole('button', { name: 'Show me later' }).click();
  await other.reload();
  await expectNoSplash(other);
  await other.context().close();
  const next = await newPage(browser);
  await signIn(next, ADMIN);
  await expect(next.getByTestId('splash')).toBeVisible();
  await next.context().close();
});

test('somebody who followed a link is left alone until the next sign-in', async ({ browser }) => {
  await published(admin, 'Spring courses');
  const page = await newPage(browser);
  await signIn(page, REGULAR_USER, '/admin/x/my-form-submissions');
  expect(new URL(page.url()).pathname).toBe('/admin/x/my-form-submissions');
  await expectNoSplash(page);
  await page.goto('/dashboard');
  await expectNoSplash(page);
  await page.context().close();

  const next = await newPage(browser);
  await signIn(next, REGULAR_USER);
  await expect(next.getByRole('dialog', { name: 'Spring courses' })).toBeVisible();
  await next.context().close();
});

for (const language of ['en', 'ar'] as const) {
  test(`in easy mode it has one button and Not now, ${language}`, async ({ browser }, testInfo) => {
    await published(admin, 'Spring courses');
    const page = await newPage(browser, { language, easy: true, phone: true });
    await signIn(page, REGULAR_USER);
    const splash = page.getByTestId('splash');
    await expect(splash).toBeVisible();
    await expect(splash.getByRole('link', { name: language === 'ar' ? 'ألقِ نظرة' : 'Have a look' })).toBeVisible();
    await expect(splash.getByRole('button')).toHaveText([language === 'ar' ? 'ليس الآن' : 'Not now']);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    await picture(page, testInfo, `splash-easy-${language}`);
    await page.context().close();
  });
}

test('a picture that does not load leaves the words alone', async ({ browser }, testInfo) => {
  const id = await published(admin, 'Spring courses');
  const { picture_url: url } = await dataOf<{ picture_url: string }>(admin.get(`/api/v1/splashes/${id}`));
  const page = await newPage(browser);
  await page.route(`**${new URL(url, 'http://localhost').pathname}`, (route) => route.abort());
  await signIn(page, REGULAR_USER);
  const splash = page.getByTestId('splash');
  await expect(splash).toBeVisible();
  await expect(splash.getByRole('img')).toHaveCount(0);
  await picture(page, testInfo, 'splash-without-picture');
  await page.context().close();
});

test('a workspace turns offers off, and a required notice still comes, to be read', async ({ browser }, testInfo) => {
  const page = await newPage(browser);
  await signIn(page, ADMIN);
  // The menu is the server's: it is there, beside the page.
  await page.goto(SETTINGS);
  const offers = page.getByRole('switch', { name: 'Offers and marketing' });
  await expect(offers).toBeChecked();
  await expect(page.locator('a[href="/dashboard"]').first()).toBeVisible();
  const saved = page.waitForResponse((r) => r.url().endsWith('/splashes/settings') && r.request().method() === 'PUT');
  await offers.click();
  expect((await saved).ok()).toBeTruthy();
  await expect(offers).not.toBeChecked();
  await picture(page, testInfo, 'switches-paid-en');
  await page.context().close();

  await published(operator, 'Two months free', { kind: 'offers' });
  const without = await newPage(browser);
  await signIn(without, REGULAR_USER);
  await expectNoSplash(without);
  await without.context().close();

  await published(operator, 'Change your password by Sunday', { kind: 'required', notice_for: 'security', reason: 'Old passwords stop working on Sunday.' });
  const told = await newPage(browser);
  await signIn(told, REGULAR_USER);
  const notice = told.getByRole('dialog', { name: 'Change your password by Sunday' });
  await expect(notice.getByRole('button')).toHaveText(['Show me later', 'I’ve read it']);
  await picture(told, testInfo, 'splash-required-en');
  await notice.getByRole('button', { name: 'I’ve read it' }).click();
  await expect(notice).toHaveCount(0);
  await told.context().close();
});

for (const language of ['en', 'ar'] as const) {
  test(`the operator chooses the kind, and sees who will not get it, ${language}`, async ({ browser }, testInfo) => {
    const say = language === 'ar'
      ? { offers: 'عروض وتسويق', required: 'إشعار إلزامي', read: 'قرأته', dismiss: 'إغلاق نهائي' }
      : { offers: 'Offers and marketing', required: 'Required notice', read: 'I’ve read it', dismiss: 'Dismiss' };
    await dataOf(admin.put('/api/v1/splashes/settings', { data: { shows: { offers: false } } }));
    const id = await draft(operator, 'Two months free');
    const page = await newPage(browser, { language });
    await signIn(page, SYSTEM_ADMIN);
    await page.goto(`${SETTINGS}/${id}`);
    const kinds = page.getByRole('radio');
    await expect(kinds).toHaveCount(4);
    for (const kind of await kinds.all()) await expect(kind).not.toBeChecked();
    await picture(page, testInfo, `kinds-choose-${language}`);

    const seenBy = page.getByTestId('splash-seen-by').first();
    await page.getByRole('radio', { name: say.offers }).click();
    await expect(seenBy).toContainText(language === 'ar' ? 'لا تظهر في مساحة عمل واحدة' : 'Not shown in 1 workspace');
    await expect(page.getByTestId('splash-preview').first()).toContainText(say.dismiss);
    await picture(page, testInfo, `kinds-offer-${language}`);

    await page.getByRole('radio', { name: say.required }).click();
    await expect(page.getByTestId('splash-preview').first()).toContainText(say.read);
    await expect(page.getByTestId('splash-preview').first()).not.toContainText(say.dismiss);
    await picture(page, testInfo, `kinds-required-${language}`);
    await page.context().close();
  });
}

test('the switches in Arabic, on a phone', async ({ browser }, testInfo) => {
  const page = await newPage(browser, { language: 'ar', phone: true });
  await signIn(page, ADMIN);
  await page.goto(SETTINGS);
  await expect(page.getByRole('switch', { name: 'عروض وتسويق' })).toBeChecked();
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
  await picture(page, testInfo, 'switches-phone-ar');
  await page.context().close();
});

test('a splash a plugin brings starts a draft with its words and picture', async ({ browser }) => {
  await operator.post('/api/v1/plugins/SplashFixture/uninstall', { data: { force: true, now: true } });
  const zip = { name: 'SplashFixture.zip', mimeType: 'application/zip', buffer: await zipPluginDir(FIXTURE) };
  const uploaded = await operator.post('/api/v1/plugins/upload', { multipart: { package: zip } });
  expect(uploaded.ok(), await uploaded.text()).toBeTruthy();
  const enabled = await operator.post('/api/v1/plugins/SplashFixture/enable');
  expect(enabled.ok(), await enabled.text()).toBeTruthy();
  // Offered only where the plugin is on, and each workspace turns it on itself.
  const offered = async () => (await dataOf<{ ready: { id: string }[] }>(admin.get('/api/v1/splashes/settings'))).ready.map((one) => one.id);
  expect(await offered()).toEqual([]);
  // Each server process loads the plugin in its own time.
  await expect.poll(async () => (await admin.post('/api/v1/workspace/code-plugins/SplashFixture/enable')).status(), { timeout: 30_000 }).toBe(200);
  await expect.poll(offered, { timeout: 30_000 }).toContain('SplashFixture/exams-are-here');

  const page = await newPage(browser);
  await signIn(page, ADMIN);
  await page.goto(SETTINGS);
  await page.getByTestId('splash-new').click();
  await page.getByRole('menuitem', { name: /Exams are here/ }).click();
  await page.waitForURL(/splash-screens\/\d+$/);
  made.push({ api: admin, id: Number(new URL(page.url()).pathname.split('/').pop()) });
  await expect(page.getByLabel('Heading')).toHaveValue('Exams are here');
  await expect(page.getByTestId('splash-preview').first().getByRole('img', { name: 'Hills under the sun', includeHidden: true })).toHaveAttribute('src', /./);
  await page.context().close();
});

async function picture(page: Page, testInfo: TestInfo, name: string): Promise<void> {
  await testInfo.attach(name, { body: await page.screenshot({ animations: 'disabled' }), contentType: 'image/png' });
}
