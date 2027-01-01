import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectAboveTheBar, expectAmountsWhole, expectFitsTheSmallest, expectNothingSideways, speak, still, withLargerText, type Language } from './support/phone';

/**
 * WHIT-1847: on a phone every line of an invoice, a quote, an order and a
 * purchase order shows its amounts on the screen, with nothing to swipe.
 */

const main = (page: Page) => page.locator('main').first();

const parties = { contact_id: 41, contact_name: 'Northwind', contact_email: 'orders@example.com', currency: 'JOD', created_at: '2026-12-01T09:00:00Z', updated_at: '2026-12-01T09:00:00Z', notes: '' };
const totals = { subtotal_minor: 1064282664, tax_minor: 170285226, total_minor: 1234567890, prices_include_tax: false };
const goods = [
  { id: 1, variant_id: 3, item_id: 3, sku: 'CAKE-WEDDING-3', unit: 'pc', description: 'Wedding cake, three layers, with fresh flowers', quantity: '1200', price_minor: 886902220, discount_bp: 500, tax_bp: 1600, line_total_minor: 1062282664 },
  { id: 2, variant_id: null, sku: null, unit: null, description: 'Decorating, per hour', quantity: '1.500', price_minor: 1333333, discount_bp: 0, tax_bp: 0, line_total_minor: 2000000 },
];

const RECORDS = {
  '/accounting/invoices/142': {
    ...parties, ...totals, id: 142, kind: 'sale', number: 'INV-2026-0142', status: 'partly_paid', issue_date: '2026-12-20', due_date: '2027-01-03', overdue: false, due_minor: 234567890, allocations: [],
    lines: goods.map((line, i) => ({
      id: line.id, line_no: i + 1, description: line.description, quantity: i === 0 ? 1200 : 1500, quantity_decimals: i === 0 ? 0 : 3, unit_price_minor: line.price_minor, discount_bp: line.discount_bp, net_minor: line.line_total_minor,
      tax_code_id: 3, tax_rate_bp: line.tax_bp, tax_minor: i === 0 ? 170285226 : 0, total_minor: line.line_total_minor, account_id: 9,
    })),
  },
  '/sales/quotes/7': {
    ...parties, ...totals, id: 7, number: 'Q-0007', revision: 1, status: 'sent', issue_date: '2026-12-01', valid_until: '2026-12-31', terms: 'Half on order.', decided_by_name: '', decline_reason: '', lines: goods, conversions: [],
    revisions: [{ id: 7, revision: 1, status: 'sent' }],
  },
  '/sales/orders/46': {
    ...parties, ...totals, id: 46, number: 'SO-0046', status: 'partly_delivered', order_date: '2026-12-20', delivered_percent: 40, invoiced_minor: 0, can_change: false, deliveries: [], invoices: [],
    lines: goods.map((line, i) => ({ ...line, delivered: i === 0 ? '480' : '0', invoiced: '0', needs_delivery: i === 0, stock: i === 0 ? { reserved: '720', available: '1500', base_unit: 'pc' } : null })),
  },
  '/inventory/purchase-orders/9': {
    ...parties, ...totals, id: 9, kind: 'purchase', number: 'PO-0009', status: 'partly_done', location_id: 1, expected_on: '2026-12-28', contact_name: 'Example Mills', received_percent: 40, receipts: [],
    lines: [{ id: 1, variant_id: 5, item_id: 5, item_name: 'Flour, 50 kg', item_names: { en: 'Flour, 50 kg', ar: 'طحين، 50 كغم' }, sku: 'FLOUR-50', unit: 'bag', quantity: '1200', received: '480', price_minor: 886902220, line_total_minor: 1064282664, is_closed: false, is_over: false }],
  },
  '/inventory/locations': [{ id: 1, name: 'Main store', names: { en: 'Main store', ar: 'المخزن الرئيسي' }, is_active: true }],
  '/inventory/operations': [],
};

const PAGES = [
  ['invoice', '/money/invoices/142', 'invoice-lines-table'],
  ['quote', '/sales/quotes/7', 'quote-lines'],
  ['order', '/sales/orders/46', 'order-lines'],
  ['purchase-order', '/inventory/purchase-orders/9', 'po-lines'],
] as const;

async function open(page: Page, language: Language, path: string, id: string) {
  await allow(page, ['invoices:read', 'invoices:write', 'quotes:read', 'quotes:write', 'sales_orders:read', 'sales_orders:write', 'purchases:read', 'purchases:write', 'inventory:read']);
  await answer(page, RECORDS);
  await speak(page, language);
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  const lines = main(page).getByTestId(id);
  await expect(lines).toBeVisible();
  return lines;
}

test.describe('Lines of a record on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [name, path, id] of PAGES) {
    test(`${name} shows every amount whole, with the largest text, ${language}`, async ({ page }) => {
      await withLargerText(page);
      const lines = await open(page, language, path, id);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await expectNothingSideways(page);
      await expectAmountsWhole(page);
      await expectAboveTheBar(page, lines.locator('tr').last());
      await expectFitsTheSmallest(page);
    });
  }
});

/** #3460: a saved 0 is shown as 0, so changing something else on an old quote adds no tax; emptied, the item's own tax is used. */
test('a quote being changed keeps the tax it was saved with', async ({ page }) => {
  const draft = { ...RECORDS['/sales/quotes/7'], status: 'draft', number: null, lines: [{ ...goods[0], tax_bp: 0, item_tax_bp: 1600 }, goods[1]], revisions: [] };
  const sent: { lines: { tax_bp?: number }[] }[] = [];
  await allow(page, ['quotes:read', 'quotes:write', 'inventory:read']);
  await answer(page, { '/sales/quotes/7': draft });
  await page.route((url) => url.pathname === '/api/v1/sales/quotes/7', (route) => {
    if (route.request().method() !== 'PATCH') return route.fallback();
    sent.push(route.request().postDataJSON());
    return route.fulfill({ json: { data: draft } });
  });
  await page.goto('/sales/quotes/7');

  const form = page.getByTestId('quote-form');
  const save = async () => {
    await form.getByRole('button', { name: 'Save changes' }).click();
    await expect(form).toBeHidden();
  };
  await page.getByTestId('quote-edit').click();
  const tax = form.getByLabel('Tax %');
  await expect(tax.nth(0)).toHaveValue('0');
  await expect(tax.nth(1)).toHaveValue('0');
  await save();
  expect(sent[0].lines.map((line) => line.tax_bp)).toEqual([0, 0]);

  await page.getByTestId('quote-edit').click();
  await tax.nth(0).fill('');
  await expect(tax.nth(0)).toHaveAttribute('placeholder', '16');
  await save();
  expect(sent[1].lines.map((line) => line.tax_bp)).toEqual([undefined, 0]);
});

test.describe('Pictures of a record on a phone', { tag: '@pictures' }, () => {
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
        for (const [name, path, id] of PAGES) {
          const lines = await open(page, language, path, id);
          await still(page);
          await picture(page, testInfo, `record-${name}-${language}-${colorScheme}-${text}-${width}-1`);
          await lines.scrollIntoViewIfNeeded();
          await lines.evaluate((part) => part.scrollIntoView({ block: 'start' }));
          await still(page);
          await picture(page, testInfo, `record-${name}-${language}-${colorScheme}-${text}-${width}-2`);
        }
      });
    }
  });
});
