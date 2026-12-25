import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, expectNothingSideways, speak, still, type Language } from './support/phone';

/**
 * WHIT-1985, WHIT-1986: a plugin's list and record page on a phone, on the
 * Glossary example plugin. Its columns and fields have Arabic names, and a save
 * after somebody else's is stopped without losing what was typed.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const TERMS = '/api/v1/glossary/terms';
const LIST = '/admin/x/glossary-terms';
const TERM = { ar: 'فاتورة', en: 'Invoice' };
const DEFINITION = {
  ar: 'ورقة تطلب من العميل أن يدفع ثمن ما اشتراه قبل تاريخ محدد.',
  en: 'A paper that asks a customer to pay for what they bought by a date.',
};
const WORDS = {
  en: { term: 'Term', refused: 'Someone else saved this record while you were editing', mine: 'Save mine' },
  ar: { term: 'المصطلح', refused: 'حفظ شخص آخر هذا السجل أثناء تعديلك له', mine: 'احفظ نسختي' },
} as const;

let id: number | null = null;
const code = () => `INV-${Date.now().toString(36)}`;

async function add(page: Page): Promise<string> {
  const name = code();
  const made = await page.request.post(TERMS, { data: { code: name, term: TERM, definition: DEFINITION }, headers: HEADERS });
  expect(made.status()).toBe(201);
  id = (await made.json()).data.id as number;
  return name;
}

/** Another person saves the record this page has open. */
async function somebodyElseSaves(page: Page, name: string): Promise<void> {
  const saved = await page.request.patch(`${TERMS}/${id}`, {
    data: { code: name, term: { ar: 'فاتورة ضريبية', en: 'Tax invoice' }, definition: DEFINITION },
    headers: HEADERS,
  });
  expect(saved.status()).toBe(200);
}

async function openRecord(page: Page, language: Language, name: string) {
  await page.goto(`${LIST}/${id}`);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  const field = page.locator('#crud-record-form input').first();
  await expect(field).toHaveValue(name);
  return field;
}

async function tidy(page: Page): Promise<void> {
  if (id !== null) await page.request.delete(`${TERMS}/${id}`, { headers: HEADERS });
  id = null;
  await speak(page, 'en');
}

test.describe("A plugin's record on a phone", () => {
  test.use(PHONE);
  test.afterEach(({ page }) => tidy(page));

  for (const language of ['en', 'ar'] as const) {
    test(`names, and a save after somebody else's, ${language}`, async ({ page }) => {
      await speak(page, language);
      const name = await add(page);
      const words = WORDS[language];

      await page.goto(LIST);
      await expect(page.getByText(name).first()).toBeVisible();
      // The wide table's own heading is in the page too, hidden on a phone.
      await expect(page.getByText(words.term, { exact: true }).locator('visible=true').first()).toBeVisible();
      await expectNothingSideways(page);

      const field = await openRecord(page, language, name);
      await expect(page.locator('#crud-record-form').getByText(words.term).locator('visible=true').first()).toBeVisible();
      await field.fill(`${name}-MINE`);
      await somebodyElseSaves(page, name);
      await page.getByTestId('crud-record-save').click();

      const notice = page.getByTestId('record-conflict');
      await expect(notice).toContainText(words.refused);
      await expect(notice).toContainText(language === 'ar' ? 'فاتورة ضريبية' : 'Tax invoice');
      await expect(field).toHaveValue(`${name}-MINE`);
      await expectNothingSideways(page);

      await notice.getByRole('button', { name: words.mine }).click();
      await expect(notice).toBeHidden();
      const stored = (await (await page.request.get(TERMS)).json()).data.find((term: { id: number }) => term.id === id);
      expect(stored).toMatchObject({ code: `${name}-MINE`, term: { ar: 'فاتورة ضريبية', en: 'Tax invoice' } });
    });
  }
});

test.describe("Pictures of a plugin's record on a phone", { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(({ page }) => tidy(page));

  for (const { width, use } of PICTURE_PHONES) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${width} ${colorScheme}`, () => {
    test.use({ ...use, colorScheme });
    for (const language of ['en', 'ar'] as const) {
      test(language, async ({ page }, testInfo) => {
        await speak(page, language);
        const name = await add(page);
        await page.goto(LIST);
        await expect(page.getByText(name).first()).toBeVisible();
        await still(page);
        await picture(page, testInfo, `plugin-list-${language}-${colorScheme}-${width}`);

        const field = await openRecord(page, language, name);
        await still(page);
        await picture(page, testInfo, `plugin-record-${language}-${colorScheme}-${width}`);

        await field.fill(`${name}-MINE`);
        await somebodyElseSaves(page, name);
        await page.getByTestId('crud-record-save').click();
        await expect(page.getByTestId('record-conflict')).toBeVisible();
        await page.getByTestId('record-conflict').scrollIntoViewIfNeeded();
        await still(page);
        await picture(page, testInfo, `plugin-conflict-${language}-${colorScheme}-${width}`);
      });
    }
  });
});
