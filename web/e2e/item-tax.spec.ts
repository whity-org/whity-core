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
  en: { notSet: 'Not set', reduced: 'Reduced · 8%', none: 'No tax', uses: 'uses the standard rate, 16%', stays: 'Changing it never touches' },
  ar: { notSet: 'غير محددة', reduced: 'مخفّضة · 8%', none: 'بدون ضريبة', uses: 'بالنسبة الأساسية، 16%', stays: 'تغييرها لا يمسّ' },
} as const;

const made = async (api: APIRequestContext, path: string, data: object) => {
  const response = await api.post(`/api/v1/${path}`, { data });
  expect(response.status(), `${path}: ${await response.text()}`).toBe(201);
  return (await response.json()).data;
};

let api: APIRequestContext;
let customer: number;
const items: number[] = [];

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
  await page.getByTestId('tax-save').click();
  await expect(dialog).toBeHidden();
  await expect(page.getByTestId('tax-codes')).toContainText(rate.code);
}

for (const [device, use] of Object.entries(DEVICES)) for (const language of ['en', 'ar'] as Language[]) {
  test.describe(`A rate added in Money settings, on a ${device}, ${language} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.beforeEach(({ page }) => speak(page, language));
    test.afterEach(({ page }) => speak(page, 'en'));

    test('is in the Tax list of an item', async ({ page }) => {
      const stamp = `${Date.now()}`.slice(-7);
      const rate = { code: `E2E-5-${stamp}`, en: `Bakery rate ${stamp}`, ar: `نسبة المخبوزات ${stamp}`, percent: '5' };
      const { id } = await made(api, 'inventory/items', { name: { en: 'Birthday cake', ar: 'كعكة عيد ميلاد' }, kind: 'service', sku: `CAKE-${stamp}`, sale_price_minor: 10000 });
      items.push(id);
      await addRate(page, rate);

      await page.goto(`/inventory/items/${id}`);
      await page.getByTestId('item-edit').click();
      await choose(page, `${rate[language]} · 5%`);
    });
  });
}
