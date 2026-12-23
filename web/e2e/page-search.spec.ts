import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { showSampleLists } from './support/sample-lists';

/**
 * WHIT-1813: one search field on every page. It searches the page's own list
 * first, everywhere on a second Ctrl+K, and "/" opens the commands. On a phone
 * it stands at the bottom, near the thumb.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const SIZES = { phone: { width: 390, height: 844 }, computer: { width: 1280, height: 800 } } as const;
/** A phone is touched, too: the bottom bar steps aside for a keyboard only there. */
const AS = { phone: { viewport: SIZES.phone, hasTouch: true, isMobile: true }, computer: { viewport: SIZES.computer } };
const DEVICES = ['phone', 'computer'] as const;

const field = (page: Page) => page.getByTestId('page-search').filter({ visible: true });
const everywhere = (page: Page) => page.getByTestId('command-palette-input');
/** The choice between This page and Everywhere, wherever it stands. */
const scope = (page: Page, which: 'page' | 'everywhere') =>
  page.locator('[data-search-anchor], [data-testid="command-palette"]').getByRole('group').getByRole('button').filter({ visible: true }).nth(which === 'page' ? 0 : 1);
const main = (page: Page) => page.locator('main').first();

test.describe('One search field on every page', () => {
  test.beforeEach(async ({ page }) => {
    await showSampleLists(page);
  });
  // The page may still be asking for something when a test ends.
  test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

  for (const device of DEVICES) test.describe(`on a ${device}`, () => {
    test.use(AS[device]);
    for (const [path, words, stays, goes] of [
      ['/inventory?tab=items', 'flour', 'Rye flour', 'Butter'],
      ['/sales/deals', 'north', 'Cake for Northwind', 'Bread for Learnco'],
      ['/sales/leads', 'north', 'Northwind', 'Learnco'],
      ['/admin/roles', 'bak', 'Baker', 'Cashier'],
    ] as const) {
      test(`${path} is searched from the one field`, async ({ page }) => {
        await page.goto(path);
        await expect(main(page).getByText(goes).filter({ visible: true }).first()).toBeVisible();
        await expect(field(page)).toHaveCount(1);
        await expect(main(page).locator('input[type=search]:not([data-testid=page-search])').filter({ visible: true })).toHaveCount(0);
        await field(page).fill(words);
        await expect(main(page).getByText(goes).filter({ visible: true })).toHaveCount(0);
        await expect(main(page).getByText(stays).filter({ visible: true }).first()).toBeVisible();
      });
    }

    test(`Everywhere and back keeps the words and the cursor`, async ({ page }) => {
      await page.goto('/admin/users');
      await field(page).click();
      await field(page).fill('north');
      await scope(page, 'everywhere').click();
      await expect(everywhere(page)).toHaveValue('north');
      await expect(everywhere(page)).toBeFocused();
      await scope(page, 'page').click();
      await expect(everywhere(page)).toHaveCount(0);
      await expect(field(page)).toHaveValue('north');
      await expect(field(page)).toBeFocused();
    });

    test('a list this person may not see says so', async ({ page }) => {
      await page.goto('/admin/document-templates');
      await expect(main(page).getByText('Access denied')).toBeVisible();
    });
  });

  test.describe('over a phone keyboard', () => {
    test.use(AS.phone);
    test('typing shows the results, not the page heading', async ({ page }) => {
      await page.goto('/admin/users');
      await field(page).tap();
      await page.setViewportSize({ ...SIZES.phone, height: SIZES.phone.height - 300 });
      await field(page).fill('north');
      await expect(main(page).getByText('Awss Haddad')).toHaveCount(0);
      const found = await main(page).getByText('northwind.desk@example.com').filter({ visible: true }).first().boundingBox();
      const bar = await page.locator('[data-phone-search]').boundingBox();
      const top = await page.locator('[data-top-bar]').boundingBox();
      const note = await main(page).locator('[data-slot=page-search-note]').boundingBox();
      expect(note!.y, 'what is searched for is not under the top bar').toBeGreaterThanOrEqual(top!.y + top!.height);
      expect(found!.y + found!.height, 'the result stands above the field').toBeLessThan(bar!.y);

      await field(page).fill('zzz');
      await expect(main(page).getByRole('button', { name: 'Search everywhere' })).toBeVisible();
      // The computer's top bar has the line too, hidden on a phone.
      await expect(main(page).getByText(/zzz/).filter({ visible: true }), 'said once').toHaveCount(1);
    });
  });

  test('Ctrl+K is this page, and again is everywhere', async ({ page }) => {
    await page.goto('/admin/users');
    await expect(field(page)).toBeVisible();
    await page.keyboard.press('Control+k');
    await expect(field(page)).toBeFocused();
    await page.keyboard.type('north');
    await page.keyboard.press('Control+k');
    await expect(everywhere(page)).toHaveValue('north');
    await page.keyboard.press('Control+k');
    await expect(everywhere(page)).toHaveCount(0);
  });

  test('each screen keeps its own words, and "/" opens the commands', async ({ page }) => {
    await page.goto('/admin/users');
    await field(page).fill('north');
    await expect(main(page).getByText('Awss Haddad')).toHaveCount(0);
    await page.goto('/admin/roles');
    await field(page).fill('baker');
    await expect(main(page).getByText('Cashier')).toHaveCount(0);
    await page.goBack();
    await page.waitForURL('**/admin/users');
    await expect(field(page)).toHaveValue('north');
    await field(page).fill('/');
    await expect(everywhere(page)).toHaveValue('/');
  });
});

test.describe('Pictures of the search field', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.use({ deviceScaleFactor: 2 });
  test.afterEach(async ({ page }) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    for (const device of DEVICES) test.describe(device, () => {
      test.use(AS[device]);
      test(`${language}`, async ({ page }, testInfo) => {
        const shot = (name: string) => picture(page, testInfo, `search-${device}-${language}-${name}`);
        // An open phone keyboard leaves the page this much less height.
        const keyboard = (up: boolean) => page.setViewportSize({ ...SIZES[device], height: SIZES[device].height - (up && device === 'phone' ? 300 : 0) });
        await showSampleLists(page);
        await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
        await page.goto('/admin/users');
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        await expect(main(page).getByRole('heading', { level: 1 })).toHaveText(language === 'ar' ? 'المستخدمون' : 'Users');
        await expect(main(page).getByText('Awss Haddad').filter({ visible: true }).first()).toBeVisible();
        if (device === 'phone') await expect(page.locator('[data-slot=phone-tab-row]').getByText(language === 'ar' ? 'الوارد' : 'Inbox')).toBeVisible();
        await shot('1-at-rest');

        await field(page).click();
        await keyboard(true);
        await shot('2-pressed');

        await field(page).fill('north');
        await expect(main(page).getByText('Awss Haddad')).toHaveCount(0);
        await shot('3-typed');

        await scope(page, 'everywhere').click();
        await expect(page.getByTestId('command-palette').getByText('INV-2026-0142 · Northwind')).toBeVisible();
        await shot('4-everywhere');

        await scope(page, 'page').click();
        await field(page).fill('zzz');
        await expect(main(page).locator('[data-slot=page-search-note]')).toContainText('zzz');
        await expect(main(page).getByText('Northwind Desk')).toHaveCount(0);
        await shot('5-nothing-found');

        await field(page).fill('/');
        await expect(everywhere(page)).toHaveValue('/');
        await shot('6-commands');

        if (device === 'computer') {
          await page.goto('/admin/roles');
          await expect(field(page)).toBeVisible();
          await page.keyboard.press('Control+k');
          await expect(field(page)).toBeFocused();
          await page.keyboard.type('north');
          await expect(main(page).getByText('Baker')).toHaveCount(0);
          await expect(main(page).locator('[data-slot=page-search-note]').getByRole('button')).toHaveCount(2);
          await expect(main(page)).not.toContainText('zzz');
          await shot('7-ctrl-k-once');
          await page.keyboard.press('Control+k');
          await expect(page.getByTestId('command-palette').getByText('INV-2026-0142 · Northwind')).toBeVisible();
          await shot('8-ctrl-k-twice');
        }
      });
    });
  }
});
