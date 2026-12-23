import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectAboveTheBar, expectAmountsWhole, expectFitsTheSmallest, expectNothingSideways, speak, still, withLargerText, type Language } from './support/phone';

/**
 * WHIT-1842: on a phone every amount of a money report is on the screen,
 * nothing to swipe for, with the largest text and with seven-figure dinars.
 */

const main = (page: Page) => page.locator('main').first();

const line = (id: number, code: string, en: string, ar: string, now: number, then: number) => ({ account_id: id, code, name: en, names: { en, ar }, amount_minor: now, compare_minor: then });
const section = (key: string, rows: ReturnType<typeof line>[]) => ({
  key,
  rows,
  total_minor: rows.reduce((sum, row) => sum + row.amount_minor, 0),
  compare_minor: rows.reduce((sum, row) => sum + row.compare_minor, 0),
});
const profitTotals = (income: number, cost: number, running: number) => ({
  income_minor: income, cost_of_sales_minor: cost, gross_profit_minor: income - cost, running_costs_minor: running, net_profit_minor: income - cost - running,
});
const account = (id: number, code: string, en: string, ar: string, type: string, sides: [number, number, number, number, number, number]) => ({
  account_id: id, code, name: en, names: { en, ar }, type,
  opening_debit_minor: sides[0], opening_credit_minor: sides[1], debit_minor: sides[2], credit_minor: sides[3], closing_debit_minor: sides[4], closing_credit_minor: sides[5],
});
const owes = (id: number, name: string, not_due: number, d1: number, d31: number, d61: number, over: number) => ({
  contact_id: id, contact_name: name, not_due, days_1_30: d1, days_31_60: d31, days_61_90: d61, days_over_90: over, balance_minor: not_due + d1 + d31 + d61 + over,
});
const statementLine = (id: number, number: string, date: string, description: string, debit: number, credit: number, balance: number) => ({
  line_id: id, entry_id: id, number, date, description, memo: '', debit_minor: debit, credit_minor: credit, balance_minor: balance,
});

const REPORTS = {
  '/accounting/branches': [{ id: 1, name: 'Amman', in_books: true }, { id: 2, name: 'Irbid', in_books: true }],
  '/accounting/reports/profit-and-loss': {
    from: '2026-12-01', to: '2026-12-23', currency: 'JOD',
    sections: [
      section('income', [line(1, '4100', 'Cakes and bread', 'الكعك والخبز', 1234567890, 1120400500), line(2, '4200', 'Delivery', 'التوصيل', 184000500, 171500250)]),
      section('cost_of_sales', [line(3, '5100', 'Ingredients', 'المكونات', 842000750, 797000000)]),
      section('running_costs', [line(4, '6100', 'Salaries', 'الرواتب', 380000000, 380000000), line(5, '6200', 'Rent for the shop on Rainbow Street', 'إيجار المحل في شارع الرينبو', 12000000, 0)]),
    ],
    totals: profitTotals(1418568390, 842000750, 392000000),
    compare: { from: '2026-11-08', to: '2026-11-30', kind: 'previous_period', totals: profitTotals(1291900750, 797000000, 380000000) },
  },
  '/accounting/reports/balance-sheet': {
    as_of: '2026-12-23', currency: 'JOD', balanced: true,
    sections: [
      section('assets', [line(11, '1100', 'Cash and bank', 'النقد والبنك', 1520000000, 1310000000), line(12, '1200', 'Customers', 'العملاء', 274032000, 190000000)]),
      section('liabilities', [line(13, '2100', 'Suppliers', 'الموردون', 312000000, 290000000)]),
      section('equity', [line(14, '3100', 'Owners’ money', 'أموال المالكين', 1482032000, 1210000000)]),
    ],
    totals: { assets: 1794032000, liabilities: 312000000, equity: 1482032000, liabilities_and_equity: 1794032000 },
    compare: { as_of: '2025-12-23', kind: 'previous_year', totals: { assets: 1500000000, liabilities: 290000000, equity: 1210000000, liabilities_and_equity: 1500000000 } },
  },
  '/accounting/reports/cash-flow': {
    from: '2026-10-01', to: '2026-12-23', currency: 'JOD', opening_minor: 1120000000, in_minor: 1684000000, out_minor: 1284000000, closing_minor: 1520000000,
    months: [
      { month: '2026-10', from: '2026-10-01', to: '2026-10-31', opening_minor: 1120000000, in_minor: 540000000, out_minor: 420000000, net_minor: 120000000, closing_minor: 1240000000 },
      { month: '2026-11', from: '2026-11-01', to: '2026-11-30', opening_minor: 1240000000, in_minor: 610000000, out_minor: 540000000, net_minor: 70000000, closing_minor: 1310000000 },
      { month: '2026-12', from: '2026-12-01', to: '2026-12-23', opening_minor: 1310000000, in_minor: 534000000, out_minor: 324000000, net_minor: 210000000, closing_minor: 1520000000 },
    ],
  },
  '/accounting/reports/aged-receivables': {
    as_of: '2026-12-23', basis: 'due_date', currency: 'JOD',
    rows: [owes(1, 'Northwind', 120000500, 48000000, 0, 0, 1106032000), owes(2, 'Learnco', 96000000, 0, 0, 0, 0)],
    totals: { not_due: 216000500, days_1_30: 48000000, days_31_60: 0, days_61_90: 0, days_over_90: 1106032000, balance_minor: 1370032500 },
  },
  '/accounting/reports/aged-payables': {
    as_of: '2026-12-23', basis: 'due_date', currency: 'JOD',
    rows: [owes(3, 'Example Mills', 212000000, 0, 100000000, 0, 0)],
    totals: { not_due: 212000000, days_1_30: 0, days_31_60: 100000000, days_61_90: 0, days_over_90: 0, balance_minor: 312000000 },
  },
  '/accounting/reports/trial-balance': {
    from: '2026-12-01', to: '2026-12-23', currency: 'JOD', balanced: true,
    rows: [
      account(11, '1100', 'Cash and bank', 'النقد والبنك', 'asset', [1310000000, 0, 534000000, 324000000, 1520000000, 0]),
      account(1, '4100', 'Cakes and bread', 'الكعك والخبز', 'income', [0, 1310000000, 324000000, 534000000, 0, 1520000000]),
    ],
    totals: { opening_debit_minor: 1310000000, opening_credit_minor: 1310000000, debit_minor: 858000000, credit_minor: 858000000, closing_debit_minor: 1520000000, closing_credit_minor: 1520000000 },
  },
  '/accounting/accounts/11/statement': {
    account: { id: 11, code: '1100', name: 'Cash and bank', names: { en: 'Cash and bank', ar: 'النقد والبنك' }, type: 'asset' },
    from: '2026-12-01', to: '2026-12-23', currency: 'JOD', opening_minor: 1310000000, closing_minor: 1520000000, next: null,
    lines: [statementLine(71, 'JE-2026-0071', '2026-12-04', 'Northwind paid INV-2026-0142', 534000000, 0, 1844000000), statementLine(72, 'JE-2026-0072', '2026-12-18', 'Rent for the shop on Rainbow Street', 0, 324000000, 1520000000)],
  },
  '/accounting/entries/71': {
    id: 71, journal_id: 1, journal_code: 'BANK', number: 'JE-2026-0071', date: '2026-12-04', memo: 'Northwind paid INV-2026-0142', source_type: 'payment', currency: 'JOD', total_minor: 534000000, hash: 'sample',
    lines: [
      { id: 1, line_no: 1, account_id: 11, account_code: '1100', account_name: 'Cash and bank', debit_minor: 534000000, credit_minor: 0, contact_id: null, ou_id: null, description: 'Bank transfer' },
      { id: 2, line_no: 2, account_id: 12, account_code: '1200', account_name: 'Customers', debit_minor: 0, credit_minor: 534000000, contact_id: null, ou_id: null, description: '' },
    ],
  },
};
const PAGES = [
  ['profit-and-loss', '/money/reports', 'pl'],
  ['balance-sheet', '/money/reports?report=bs', 'bs'],
  ['cash-flow', '/money/reports?report=cash', 'cash-flow'],
  ['who-owes-you', '/money/reports?report=owed', 'aged-receivables'],
  ['whom-you-owe', '/money/reports?report=owing', 'aged-payables'],
  ['trial-balance', '/money/trial-balance', 'trial-balance'],
  ['account', '/money/accounts/11', 'account-statement'],
  ['entry', '/money/journal/71', 'entry-lines'],
] as const;

async function open(page: Page, language: Language, path: string, table: string) {
  await allow(page, ['accounting:read', 'invoices:read', 'bills:read', 'documents:render']);
  await answer(page, REPORTS);
  await speak(page, language);
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  await expect(main(page).getByTestId(table)).toBeVisible();
  // The page's own words arrive a moment after its direction.
  if (language === 'ar') await expect(main(page).getByText(/^(Amount|Save|Debit|Reverse)$/)).toHaveCount(0);
  return main(page).getByTestId(table);
}

test.describe('Money on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [name, path, id] of PAGES) {
    test(`${name} shows every amount whole, with the largest text, ${language}`, async ({ page }) => {
      await withLargerText(page);
      const table = await open(page, language, path, id);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await expectNothingSideways(page);
      await expectAmountsWhole(page);
      await expectAboveTheBar(page, table.locator('tr').last());
      await expectFitsTheSmallest(page);
    });
  }

  test('what it is compared with stands under each amount', async ({ page }) => {
    const table = await open(page, 'en', '/money/reports', 'pl');
    const bread = table.getByRole('row').filter({ hasText: 'Cakes and bread' });
    await expect(bread.getByText('JOD 1,234,567.890').filter({ visible: true })).toHaveCount(1);
    await expect(bread.getByText('JOD 1,120,400.500').filter({ visible: true })).toHaveCount(1);
    await expect(bread.getByText('+10%').filter({ visible: true })).toHaveCount(1);
  });
});

test.describe('Pictures of Money on a phone', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const { width, use } of PICTURE_PHONES) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${width} ${colorScheme}`, () => {
    test.use({ ...use, colorScheme });
    for (const language of ['en', 'ar'] as const) for (const text of ['standard', 'larger'] as const) {
      test(`${language} ${text}`, async ({ page }, testInfo) => {
        test.setTimeout(120_000);
        if (text === 'larger') await withLargerText(page);
        for (const [name, path, id] of PAGES) {
          const table = await open(page, language, path, id);
          await still(page);
          await picture(page, testInfo, `money-${name}-${language}-${colorScheme}-${text}-${width}-1`);
          await table.locator('tr').last().scrollIntoViewIfNeeded();
          await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
          await still(page);
          await picture(page, testInfo, `money-${name}-${language}-${colorScheme}-${text}-${width}-2`);
        }
      });
    }
  });
});
