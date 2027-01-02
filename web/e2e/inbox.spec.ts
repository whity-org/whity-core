import { resolve } from 'node:path';
import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { showSampleInbox } from './support/sample-inbox';

/**
 * WHIT-1816: the Inbox is one list, urgent first and then newest, with one row
 * of controls and the app's one search field. Home starts with the same list.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const phone = (width: number, height = 780) => ({ viewport: { width, height }, hasTouch: true, isMobile: true });
const main = (page: Page) => page.locator('main').first();
const rows = (page: Page) => main(page).locator('[data-row]');
const field = (page: Page) => page.getByTestId('page-search').filter({ visible: true });
const speak = (page: Page, language: 'en' | 'ar') => page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });

async function openInbox(page: Page, language: 'en' | 'ar' = 'en') {
  await page.goto('/admin/inbox');
  await expect(main(page).getByRole('heading', { level: 1 })).toHaveText(language === 'ar' ? 'الوارد' : 'Inbox');
  await expect(rows(page).first()).toBeVisible();
}

test.describe('The Inbox', () => {
  for (const width of [320, 360, 390]) test.describe(`on a ${width}px phone`, () => {
    test.use(phone(width));
    test('its controls fit without scrolling sideways', async ({ page }) => {
      await showSampleInbox(page);
      await openInbox(page);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
      await expect(main(page).getByRole('tablist')).toHaveCount(1);
      await expect(field(page)).toHaveCount(1);
      await expect(main(page).locator('input[type=search]').filter({ visible: true })).toHaveCount(0);
      for (const control of await main(page).getByRole('tab').filter({ visible: true }).all()) expect((await control.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(44);
    });
  });

  test('an urgent item leads, a type narrows the list, and a decline can be taken back', async ({ page }) => {
    await showSampleInbox(page);
    await openInbox(page);
    await expect(rows(page).first()).toContainText('Northwind');
    await expect(rows(page).first()).toContainText('Urgent');
    await expect(rows(page)).toHaveCount(9);

    await page.getByRole('button', { name: 'Decline: Add a contact' }).click();
    await expect(rows(page)).toHaveCount(8);
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(rows(page)).toHaveCount(9);

    await page.getByTestId('inbox-types').click();
    await page.getByRole('menuitemradio').filter({ hasText: 'Documents' }).click();
    await expect(rows(page)).toHaveCount(3);
    await page.getByTestId('inbox-types-clear').click();
    await expect(rows(page)).toHaveCount(9);
  });

  test('what waits for a reviewer is in a group of its own and in no number (WHIT-2355)', async ({ page }) => {
    await showSampleInbox(page, { reviewers: true });
    await openInbox(page);
    await expect(page.getByTestId('inbox-tab-todo')).toContainText('9');
    const group = page.getByTestId('inbox-with-reviewers');
    await expect(group.locator('[data-row]')).toHaveCount(2);
    await expect(group.locator('[data-row]').first()).toContainText(/Sleep and studying at night.*With Emad Nasser, due/);
    await expect(group.locator('[data-row]').nth(1)).toContainText('1 of 2 answered');
    await field(page).fill('canteen');
    await expect(rows(page)).toHaveCount(1);
  });

  test('the search reaches items that are not loaded yet', async ({ page }) => {
    await showSampleInbox(page, { many: true });
    await openInbox(page);
    await expect(main(page).getByText('Order 258')).toHaveCount(0);
    await field(page).fill('Order 258');
    await expect(rows(page)).toHaveCount(1);
    await expect(rows(page)).toContainText('Order 258');
  });

  test('a question opens beside the list and is answered there', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 860 });
    await showSampleInbox(page, { questions: true });
    await openInbox(page);
    await expect(rows(page).first()).toContainText('Which photo goes on the new menu page?');
    await expect(rows(page).first()).toContainText('Answer');
    await rows(page).first().getByRole('link').click();
    const question = page.getByTestId('question');
    await expect(question.getByText('How it looks when printed.')).toBeVisible();
    await expect(rows(page)).toHaveCount(11);
    await question.getByRole('button', { name: 'The bread shelf' }).click();
    await expect(question.getByText('Sent: The bread shelf')).toBeVisible();
    await expect(rows(page)).toHaveCount(10);
    // The way back to change it.
    await expect(question.getByRole('button', { name: 'Change my answer' })).toBeVisible();
  });

  for (const language of ['en', 'ar'] as const) test.describe(`a question on a 360px phone, ${language}`, () => {
    test.use(phone(360));
    test.afterEach(async ({ page }) => {
      await speak(page, 'en');
    });
    test('has a page of its own that fits, and comes back later', async ({ page }) => {
      const arabic = language === 'ar';
      await showSampleInbox(page, { questions: true, arabic });
      await speak(page, language);
      await page.goto('/admin/inbox?question=71');
      const question = page.getByTestId('question');
      await expect(question.getByRole('button', { name: arabic ? 'رف الخبز' : 'The bread shelf' })).toBeVisible();
      await expect(rows(page).filter({ visible: true })).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
      for (const button of await question.getByRole('button').all()) expect((await button.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(48);
      await question.getByRole('button', { name: arabic ? 'لاحقًا' : 'Later' }).click();
      await question.getByRole('button', { name: arabic ? 'غدًا' : 'Tomorrow' }).click();
      await expect(question.getByText(arabic ? /يعود السؤال/ : /It comes back/)).toBeVisible();
    });
  });

  test('Home starts with the same list, in the same order', async ({ page }) => {
    await showSampleInbox(page);
    await page.goto('/dashboard');
    const waiting = main(page).getByRole('listitem').filter({ hasText: 'Northwind' }).first();
    await expect(waiting).toContainText('Urgent');
    await expect(main(page).getByText(/Urgent first, then newest/)).toBeVisible();
    // An invoice to send says which one, in both themes, and opens instead of going out from here.
    const invoice = main(page).getByRole('listitem').filter({ hasText: 'INV-2026-0142 · $312.00 · Northwind' });
    for (const colorScheme of ['light', 'dark'] as const) {
      await page.emulateMedia({ colorScheme });
      await expect(invoice.getByText('INV-2026-0142')).toBeVisible();
    }
    await expect(invoice.getByRole('button', { name: 'Open' })).toBeVisible();
    await expect(invoice.getByRole('button', { name: 'Approve' })).toHaveCount(0);
  });
});

test.describe('Pictures of the Inbox', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [device, use, size] of [
    ['phone', phone(390, 844), { width: 390, height: 844 }],
    ['computer', { viewport: { width: 1280, height: 860 } }, { width: 1280, height: 860 }],
  ] as const) test.describe(device, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test(language, async ({ page }, testInfo) => {
      const shot = (name: string) => picture(page, testInfo, `inbox-${device}-${language}-${name}`);
      await showSampleInbox(page, { arabic: language === 'ar' });
      await speak(page, language);
      await openInbox(page, language);
      await shot('1-at-rest');
      await field(page).click();
      if (device === 'phone') await page.setViewportSize({ ...size, height: size.height - 300 });
      await shot('2-pressed');
      await field(page).fill('northwind');
      await expect(rows(page)).toHaveCount(4);
      await shot('3-typed');
      await page.setViewportSize(size);
      await field(page).fill('');
      await expect(rows(page)).toHaveCount(9);
      await page.getByTestId('inbox-types').click();
      await expect(page.getByRole('menuitemradio').first()).toBeVisible();
      await shot('4-filter');

      await page.goto('/dashboard');
      const waiting = main(page).getByText(language === 'ar' ? /العاجل أولًا ثم الأحدث/ : /Urgent first, then newest/);
      await expect(waiting).toBeVisible();
      await waiting.scrollIntoViewIfNeeded();
      await shot('5-home');

      // WHIT-2355: what waits for a reviewer.
      await page.unrouteAll();
      await showSampleInbox(page, { arabic: language === 'ar', reviewers: true });
      await openInbox(page, language);
      const group = page.getByTestId('inbox-with-reviewers');
      await expect(group.locator('[data-row]')).toHaveCount(2);
      await shot('6-to-do');
      await group.scrollIntoViewIfNeeded();
      await page.mouse.wheel(0, 2000);
      await shot('7-with-reviewer');
    });
  });

  // WHIT-2274: an assistant's question.
  for (const language of ['en', 'ar'] as const) for (const theme of ['light', 'dark'] as const) for (const [device, use] of [
    ['phone', phone(390, 844)],
    ['computer', { viewport: { width: 1280, height: 860 } }],
  ] as const) test.describe(`question ${device} ${theme}`, () => {
    test.use({ ...use, deviceScaleFactor: 2, colorScheme: theme });
    test(language, async ({ page }, testInfo) => {
      const arabic = language === 'ar';
      const shot = (name: string) => picture(page, testInfo, `question-${device}-${language}-${theme}-${name}`);
      await showSampleInbox(page, { arabic, questions: true });
      await speak(page, language);
      await openInbox(page, language);
      await shot('1-list');
      await rows(page).first().getByRole('link').click();
      const question = page.getByTestId('question');
      await expect(question.getByRole('button').first()).toBeVisible();
      await shot('2-question');
      await question.getByRole('button', { name: arabic ? 'لاحقًا' : 'Later' }).click();
      await shot('3-later');
      await question.getByRole('button', { name: arabic ? 'رجوع' : 'Back' }).click();
      await question.getByRole('button', { name: arabic ? 'رف الخبز' : 'The bread shelf' }).click();
      await expect(question.getByRole('button')).toHaveCount(1);
      await shot('4-sent');
    });
  });

  // The design's own pictures of these cards (docs/design/screenshots).
  for (const [card, width, height] of [['TplInbox', 1280, 760], ['TmInbox', 1880, 954], ['TplHome', 1280, 1312], ['TmHome', 1880, 954]] as const) for (const theme of ['light', 'dark'] as const) {
    test(`${card} ${theme}`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width, height });
      await page.goto(`file://${resolve(process.cwd(), '../docs/design/components', card, 'index.html')}#theme=${theme}`);
      await expect(page.locator('#root > *')).toHaveCount(1);
      await page.evaluate(() => document.fonts.ready);
      await picture(page, testInfo, `${card}-${theme}`);
    });
  }
});
