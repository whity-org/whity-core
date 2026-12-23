import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectAboveTheBar, expectAmountsWhole, expectFitsTheSmallest, expectNothingSideways, speak, still, withLargerText, type Language } from './support/phone';

/**
 * WHIT-1843: a list's row on a phone is a short card. The name and the state
 * share the first line, who it is with and the amount the second, and a line
 * that says nothing is left out.
 */

const main = (page: Page) => page.locator('main').first();
const LONG = 'Northwind Bakeries and Kitchens of Greater Amman';

const orders = ([
  ['Northwind', 31200500, 'open', 0, 0], ['Learnco', 96000000, 'partly_delivered', 40, 0], ['Emad Nasser', 4800000, 'delivered', 100, 0], [LONG, 1234567890, 'invoiced', 100, 100],
] as const).map(([contact_name, total_minor, status, delivered_percent, invoiced_percent], i) => ({
  id: 46 - i, number: `SO-00${46 - i}`, status, contact_id: i + 1, contact_name, currency: 'JOD', total_minor, order_date: `2026-12-${22 - i}`, delivered_percent, invoiced_percent,
}));
const invoices = ([
  ['Northwind', 31200500, 31200500, 'issued', true], ['Learnco', 96000000, 0, 'paid', false], [LONG, 1234567890, 234567890, 'partly_paid', false],
] as const).map(([contact_name, total_minor, due_minor, status, overdue], i) => ({
  id: 142 - i, number: `INV-2026-0${142 - i}`, kind: 'invoice', type: 'invoice', status, overdue, contact_id: i + 1, contact_name, currency: 'JOD', total_minor, due_minor, issue_date: `2026-12-${20 - i}`, due_date: '2027-01-03',
}));
const deals = ([
  ['Bread for the new branch', 'Northwind', 31200500, 'Offer sent', 'عرض مرسل', true], ['Cakes for the graduation days', LONG, 1234567890, 'New', 'جديدة', false],
] as const).map(([title, company_name, value_minor, en, ar, is_stale], i) => ({
  id: 12 - i, number: `D-001${2 - i}`, title, pipeline_id: 1, stage_id: i + 1, stage_name: en, stage_names: { en, ar }, status: 'open', value_minor, currency: 'JOD', probability: 40, weighted_minor: 0,
  expected_close_on: is_stale ? '2026-12-30' : null, is_overdue: false, owner_name: 'Sara Haddad', contact_name: null, company_name, source: 'manual', is_stale, quiet_days: is_stale ? 12 : 0,
}));
const entries = ([
  ['Northwind paid INV-2026-0142', 534000000], ['Rent for the shop on Rainbow Street, December', 1234567890],
] as const).map(([memo, total_minor], i) => ({ id: 72 - i, journal_id: 1, journal_code: 'BANK', number: `JE-2026-007${2 - i}`, date: `2026-12-${18 - i}`, memo, source_type: 'payment', currency: 'JOD', total_minor, hash: 'sample' }));

const PAGES = [
  ['orders', '/sales/orders', '/sales/orders', orders, 'SO-0046'],
  ['invoices', '/money/invoices', '/accounting/invoices', invoices, 'INV-2026-0142'],
  ['deals', '/sales/deals', '/crm/deals', deals, 'Bread for the new branch'],
  ['journal', '/money/journal', '/accounting/entries', entries, 'JE-2026-0072'],
] as const;

async function open(page: Page, language: Language, [, path, endpoint, rows, first]: (typeof PAGES)[number]) {
  await allow(page, ['sales_orders:read', 'sales_orders:write', 'accounting:read', 'invoices:read', 'deals:read', 'deals:manage']);
  await answer(page, { [endpoint]: rows });
  await speak(page, language);
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  const row = main(page).getByRole('row').filter({ hasText: first });
  await expect(row).toBeVisible();
  return row;
}

test.describe('Short cards on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const each of PAGES) {
    test(`${each[0]} fits, with the largest text, ${language}`, async ({ page }) => {
      await withLargerText(page);
      const row = await open(page, language, each);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await expectNothingSideways(page);
      await expectAmountsWhole(page);
      await expectAboveTheBar(page, row.locator('xpath=..').getByRole('row').last());
      await expectFitsTheSmallest(page);
    });
  }

  test('the state stands beside the number, the customer beside the total, and only what is under way shows how far', async ({ page }) => {
    const first = await open(page, 'en', PAGES[0]);
    const middle = async (text: string) => {
      const box = (await first.getByText(text, { exact: true }).boundingBox())!;
      return box.y + box.height / 2;
    };
    expect(Math.abs((await middle('SO-0046')) - (await middle('Open')))).toBeLessThan(10);
    expect(Math.abs((await middle('Northwind')) - (await middle('JOD 31,200.500')))).toBeLessThan(10);
    await expect(first.getByRole('progressbar')).toHaveCount(0);
    await expect(main(page).getByRole('row').filter({ hasText: 'SO-0045' }).getByRole('progressbar')).toHaveCount(1);
  });
});

test.describe('Pictures of short cards on a phone', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const { width, use } of PICTURE_PHONES) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${width} ${colorScheme}`, () => {
    test.use({ ...use, colorScheme });
    for (const language of ['en', 'ar'] as const) for (const text of ['standard', 'larger'] as const) {
      test(`${language} ${text}`, async ({ page }, testInfo) => {
        test.setTimeout(90_000);
        if (text === 'larger') await withLargerText(page);
        for (const each of PAGES) {
          const row = await open(page, language, each);
          await still(page);
          await picture(page, testInfo, `cards-${each[0]}-${language}-${colorScheme}-${text}-${width}-1`);
          await row.locator('xpath=..').getByRole('row').last().scrollIntoViewIfNeeded();
          await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
          await still(page);
          await picture(page, testInfo, `cards-${each[0]}-${language}-${colorScheme}-${text}-${width}-2`);
        }
      });
    }
  });
});
