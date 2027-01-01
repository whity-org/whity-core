import { expect, test, type APIRequestContext, type Locator, type Page } from '@playwright/test';
import { createAuthedApi } from './support/api';
import { expectNothingSideways, speak, still, type Language } from './support/phone';
import { picture } from './support/pictures';

/**
 * WHIT-2334: the tax chosen on the item screen is the tax of a new quote, on the
 * real server, and a quote already saved keeps the one it has.
 *   gh workflow run e2e.yml --ref <branch> -f pictures=true
 */

const DEVICES = {
  phone: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true },
  computer: { viewport: { width: 1280, height: 900 } },
} as const;
const WORDS = {
  en: { notSet: 'Not set', reduced: 'Reduced · 8%', none: 'No tax', uses: 'uses the standard rate, 16%', stays: 'Changing it never touches', archived: '(archived)', asks: 'Type the tax for this line', onRate: 'Items that use this rate: 1', move: 'Move them to another rate', leave: 'Leave them as they are', noTotal: 'Total without tax', again: 'Choose another tax in Details' },
  ar: { notSet: 'غير محددة', reduced: 'مخفّضة · 8%', none: 'بدون ضريبة', uses: 'بالنسبة الأساسية، 16%', stays: 'تغييرها لا يمسّ', archived: '(مؤرشفة)', asks: 'اكتب ضريبة هذا السطر', onRate: 'الأصناف على هذه النسبة: 1', move: 'نقلها إلى نسبة أخرى', leave: 'تركها كما هي', noTotal: 'الإجمالي بدون ضريبة', again: 'اختر ضريبة أخرى من التفاصيل' },
} as const;

const made = async (api: APIRequestContext, path: string, data: object) => {
  const response = await api.post(`/api/v1/${path}`, { data });
  expect(response.status(), `${path}: ${await response.text()}`).toBe(201);
  return (await response.json()).data;
};

let api: APIRequestContext;
let customer: number;
const items: number[] = [];
const added: string[] = [];

test.beforeAll(async ({ baseURL }) => {
  api = await createAuthedApi(baseURL!);
  // Looking at the tax codes sets the books up, with their standard, zero and exempt ones.
  const codes: { code: string }[] = (await (await api.get('/api/v1/accounting/tax-codes')).json()).data;
  if (!codes.some((c) => c.code === 'E2E-8')) {
    await made(api, 'accounting/tax-codes', { code: 'E2E-8', name: { en: 'Reduced', ar: 'مخفّضة' }, direction: 'output', rate_bp: 800, category: 'reduced_8' });
  }
  customer = (await made(api, 'contacts', { name: 'Example Café', is_customer: true })).id;
});
test.afterAll(async () => {
  for (const id of items) await api.post(`/api/v1/inventory/items/${id}/archive`, { data: {} });
  const codes: { id: number; code: string; archived: boolean }[] = (await (await api.get('/api/v1/accounting/tax-codes')).json()).data;
  for (const c of codes) if (added.includes(c.code) && !c.archived) await api.post(`/api/v1/accounting/tax-codes/${c.id}/archive`, { data: {} });
  await api.dispose();
});

const taxOf = (page: Page) => page.getByTestId('item-form').locator('#item-tax');

async function choose(page: Page, name: string): Promise<void> {
  await taxOf(page).click();
  await page.getByRole('option', { name, exact: true }).click();
  await expect(taxOf(page)).toContainText(name);
}

/** A new quote with the item on it, not saved yet. */
async function quoteIt(page: Page, sku: string) {
  await page.goto(`/sales/quotes/new?customer=${customer}`);
  const form = page.getByTestId('quote-form');
  await form.locator('#quote-item-search').fill(sku);
  await form.getByTestId('quote-item-results').getByRole('button', { name: new RegExp(sku) }).click();
  return form;
}

for (const [device, use] of Object.entries(DEVICES)) for (const language of ['en', 'ar'] as Language[]) {
  const words = WORDS[language];
  test.describe(`An item's tax, on a ${device}, ${language} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.beforeEach(({ page }) => speak(page, language));
    test.afterEach(({ page }) => speak(page, 'en'));

    test('is chosen on the item and reaches a new quote, not a saved one', async ({ page }, testInfo) => {
      test.setTimeout(120_000);
      const sku = `CAKE-${Date.now()}`;
      const { id } = await made(api, 'inventory/items', { name: { en: 'Birthday cake', ar: 'كعكة عيد ميلاد' }, kind: 'service', sku, sale_price_minor: 10000 });
      items.push(id);
      const shot = async (name: string, of?: Locator) => {
        await still(page);
        await of?.evaluate((e) => e.scrollIntoView({ block: 'center' }));
        await picture(page, testInfo, `item-tax-${device}-${language}-${name}`);
      };

      await page.goto(`/inventory/items/${id}`);
      await expect(page.getByTestId('item-tax-shown')).toContainText(words.notSet);
      await page.getByTestId('item-edit').click();
      await expect(page.getByTestId('item-tax-about')).toContainText(words.uses);
      await expect(page.getByTestId('item-form')).toContainText(words.stays);
      await shot('1-not-set', taxOf(page));
      await taxOf(page).click();
      await expect(page.getByRole('option', { name: words.none, exact: true })).toBeVisible();
      await shot('2-choices');
      await page.getByRole('option', { name: words.reduced, exact: true }).click();
      await shot('3-chosen', taxOf(page));
      await page.getByTestId('item-form-save').click();
      await expect(page.getByTestId('item-form')).toBeHidden();
      await expect(page.getByTestId('item-tax-shown')).toContainText(words.reduced);
      await expectNothingSideways(page);
      await shot('4-item-page', page.getByTestId('item-tax-shown'));

      const form = await quoteIt(page, sku);
      const tax = form.locator('input[id$="-tax"]');
      await expect(tax).toHaveValue('8');
      await shot('5-quote-line', tax);
      await form.getByTestId('quote-save').click();
      await expect(page).toHaveURL(/\/sales\/quotes\/\d+$/);
      const quote = Number(page.url().split('/').pop());
      const saved = async () => (await (await api.get(`/api/v1/sales/quotes/${quote}`)).json()).data;
      expect(await saved()).toMatchObject({ subtotal_minor: 10000, tax_minor: 800, total_minor: 10800 });
      await expect(page.getByTestId('quote-lines')).toBeVisible();
      await shot('6-quote', page.getByTestId('quote-lines'));

      await page.goto(`/inventory/items/${id}`);
      await page.getByTestId('item-edit').click();
      await choose(page, words.none);
      await page.getByTestId('item-form-save').click();
      await expect(page.getByTestId('item-tax-shown')).toContainText(words.none);
      expect(await saved()).toMatchObject({ tax_minor: 800, total_minor: 10800 });
      await expect((await quoteIt(page, sku)).locator('input[id$="-tax"]')).toHaveValue('0');
    });
  });
}

/** WHIT-2334: a rate added the way a person adds one, on Money's own screen, never through the API. */
async function addRate(page: Page, rate: { code: string; en: string; ar: string; percent: string }, shot?: () => Promise<void>): Promise<void> {
  await page.goto('/money/settings');
  await page.getByTestId('tax-new').click();
  const dialog = page.getByTestId('tax-dialog');
  await dialog.locator('#tax-code').fill(rate.code);
  await dialog.locator('#tax-rate').fill(rate.percent);
  await dialog.locator('#tax-name-en').fill(rate.en);
  await dialog.locator('#tax-name-ar').fill(rate.ar);
  await shot?.();
  added.push(rate.code);
  await page.getByTestId('tax-save').click();
  await expect(dialog).toBeHidden();
  await expect(page.getByTestId('tax-codes')).toContainText(rate.code);
}

for (const [device, use] of Object.entries(DEVICES)) for (const language of ['en', 'ar'] as Language[]) {
  test.describe(`A rate added in Money settings, on a ${device}, ${language} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.beforeEach(({ page }) => speak(page, language));
    test.afterEach(({ page }) => speak(page, 'en'));

    test('is in the Tax list of an item', async ({ page }, testInfo) => {
      test.setTimeout(180_000);
      const words = WORDS[language];
      const stamp = `${Date.now()}`.slice(-7);
      const rate = { code: `E2E-5-${stamp}`, en: `Bakery rate ${stamp}`, ar: `نسبة المخبوزات ${stamp}`, percent: '5' };
      const next = { code: `E2E-6-${stamp}`, en: `New bakery rate ${stamp}`, ar: `نسبة المخبوزات الجديدة ${stamp}`, percent: '6' };
      const sku = `CAKE-${stamp}`;
      const shot = async (name: string, of?: Locator) => {
        await still(page);
        await of?.evaluate((e) => e.scrollIntoView({ block: 'center' }));
        await expectNothingSideways(page);
        await picture(page, testInfo, `added-rate-${device}-${language}-${name}`);
      };
      const { id } = await made(api, 'inventory/items', { name: { en: 'Birthday cake', ar: 'كعكة عيد ميلاد' }, kind: 'service', sku, sale_price_minor: 10000 });
      items.push(id);
      await addRate(page, rate, () => shot('1-adding'));

      await page.goto(`/inventory/items/${id}`);
      await page.getByTestId('item-edit').click();
      await taxOf(page).click();
      await expect(page.getByRole('option', { name: `${rate[language]} · 5%`, exact: true })).toBeVisible();
      await shot('2-in-the-list');
      await page.keyboard.press('Escape');
      await choose(page, `${rate[language]} · 5%`);
      await page.getByTestId('item-form-save').click();
      await expect(page.getByTestId('item-form')).toBeHidden();

      const form = await quoteIt(page, sku);
      await expect(form.locator('input[id$="-tax"]')).toHaveValue('5');
      await form.getByTestId('quote-save').click();
      await expect(page).toHaveURL(/\/sales\/quotes\/\d+$/);
      const quote = Number(page.url().split('/').pop());
      const saved = async () => (await (await api.get(`/api/v1/sales/quotes/${quote}`)).json()).data;
      expect(await saved()).toMatchObject({ tax_minor: 500, total_minor: 10500 });

      const catalog = await made(api, 'proposals/catalogs', { name: { en: `Cakes ${stamp}`, ar: `كعكات ${stamp}` } });
      const group = await made(api, `proposals/catalogs/${catalog.id}/groups`, { key: 'party', name: { en: 'The party', ar: 'الحفلة' } });
      const option = await made(api, `proposals/catalogs/${catalog.id}/options`, { key: 'cake', group_id: group.id, name: { en: 'Three cakes', ar: 'ثلاث كعكات' }, pricing: 'fixed', fixed_price_minor: 30000 });
      expect((await api.post(`/api/v1/proposals/options/${option.id}/publish`, { data: {} })).ok()).toBe(true);
      const proposal = await made(api, 'proposals', { catalog_id: catalog.id, contact_id: customer, title: 'Example Café party' });
      expect((await api.post(`/api/v1/proposals/${proposal.id}/items`, { data: { option_id: option.id } })).ok()).toBe(true);
      expect((await api.patch(`/api/v1/proposals/${proposal.id}`, { data: { tax_category: `code:${rate.code.toLowerCase()}` } })).ok()).toBe(true);
      await page.goto(`/sales/proposals/${proposal.id}`);
      await expect(page.getByTestId('total-tax')).toContainText('5%');

      // Archived, and its item left as it is.
      const dialog = page.getByTestId('tax-archive-dialog');
      const archiveIt = async () => {
        await page.goto('/money/settings');
        await page.getByTestId(`tax-toggle-${rate.code}`).click();
        await expect(page.getByTestId('tax-archive-count')).toHaveText(words.onRate);
        await expect(page.getByTestId('tax-archive-save')).toBeDisabled();
      };
      await archiveIt();
      await shot('3-archiving');
      await dialog.getByRole('radio', { name: words.leave }).click();
      await page.getByTestId('tax-archive-save').click();
      await expect(dialog).toBeHidden();
      await page.goto(`/inventory/items/${id}`);
      await expect(page.getByTestId('item-tax-shown')).toContainText(`${rate[language]} · 5% ${words.archived}`);
      await shot('4-archived-on-the-item', page.getByTestId('item-tax-shown'));

      const asking = await quoteIt(page, sku);
      await expect(asking.getByTestId('quote-line-tax-over')).toContainText(words.asks);
      await expect(asking.locator('input[id$="-tax"]')).toHaveValue('');
      await asking.getByTestId('quote-save').click();
      await expect(page).toHaveURL(/\/sales\/quotes\/new/);
      await shot('5-quote-asks', asking.getByTestId('quote-line-tax-over'));
      await asking.locator('input[id$="-tax"]').fill('16');
      await expect(asking.getByTestId('quote-line-tax-over')).toBeHidden();
      await asking.getByTestId('quote-save').click();
      await expect(page).toHaveURL(/\/sales\/quotes\/\d+$/);

      // So does the draft proposal under it: it can't go out without one.
      await page.goto(`/sales/proposals/${proposal.id}`);
      await expect(page.getByTestId('proposal-tax-over')).toBeVisible();
      await expect(page.getByTestId('total-total')).toContainText(words.noTotal);
      await expect(page.getByTestId('proposal-problems')).toContainText(words.again);
      await expect(page.getByTestId('proposal-send')).toBeDisabled();
      await shot('7-proposal-asks', page.getByTestId('proposal-tax-over'));
      await page.getByTestId('proposal-details').click();
      await page.locator('#details-tax').click();
      await page.getByRole('option', { name: language === 'en' ? 'Sales tax 16%' : 'ضريبة المبيعات 16%', exact: true }).click();
      await shot('8-proposal-tax', page.locator('#details-tax'));
      await page.getByTestId('details-save').click();
      await expect(page.getByTestId('total-tax')).toContainText('16%');
      await expect(page.getByTestId('proposal-send')).toBeEnabled();

      // Restored, then archived again and its item moved to a new rate.
      await page.goto('/money/settings');
      await page.getByTestId(`tax-toggle-${rate.code}`).click();
      await addRate(page, next);
      await archiveIt();
      await dialog.getByRole('radio', { name: words.move }).click();
      await expect(page.getByTestId('tax-archive-save')).toBeDisabled();
      await dialog.locator('#tax-move-to').click();
      await page.getByRole('option', { name: `${next[language]} (6%)`, exact: true }).click();
      await shot('6-moving');
      await page.getByTestId('tax-archive-save').click();
      await expect(dialog).toBeHidden();
      await page.goto(`/inventory/items/${id}`);
      await expect(page.getByTestId('item-tax-shown')).toContainText(`${next[language]} · 6%`);
      expect(await saved()).toMatchObject({ tax_minor: 500, total_minor: 10500 });
    });
  });
}
