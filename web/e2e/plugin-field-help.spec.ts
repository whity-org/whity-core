import { test, expect, type Locator, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, allow, answer, expectFitsTheSmallest, expectNothingSideways, speak, still, withLargerText, type Language } from './support/phone';

/**
 * WHIT-1995: a plugin's form explains a field with a line under it, on a block
 * screen and on a generated form, linked to the field for a screen reader.
 */

const RENT_HELP = { en: 'For one month, as it is on the lease. Leave out the currency.', ar: 'عن شهر واحد، كما هو في العقد. لا تكتبوا العملة.' };
const LONG_HELP = {
  en: 'Tell us what is wrong, which room it is in and when someone can come. Add anything that helps us bring the right tools, so the work is done in one visit and you do not wait a second time.',
  ar: 'اكتبوا ما المشكلة، وفي أي غرفة، ومتى يمكن أن نأتي. أضيفوا كل ما يساعدنا على إحضار الأدوات المناسبة، لكي ينتهي العمل في زيارة واحدة ولا تنتظروا مرة ثانية.',
};

const BLOCK_FORM = (say: (text: { en: string; ar: string }) => string) => ({
  type: 'form',
  submit: { method: 'POST', endpoint: '/api/v1/field-help/save' },
  children: [
    { type: 'textInput', name: 'tenant', label: say({ en: 'Tenant', ar: 'المستأجر' }), required: true },
    { type: 'numberInput', name: 'rent', label: say({ en: 'Rent', ar: 'الأجرة' }), required: true, help: say(RENT_HELP) },
    {
      type: 'select', name: 'kind', label: say({ en: 'Kind', ar: 'النوع' }), help: say({ en: 'What the unit is used for.', ar: 'فيمَ تُستعمل الوحدة.' }),
      options: [{ value: 'flat', label: say({ en: 'Flat', ar: 'شقة' }) }],
    },
    { type: 'checkbox', name: 'furnished', label: say({ en: 'Furnished', ar: 'مفروشة' }), help: say({ en: 'Tick it when the furniture stays in the unit.', ar: 'ضعوا علامة إذا كان الأثاث يبقى في الوحدة.' }) },
    { type: 'textArea', name: 'notes', label: say({ en: 'Notes', ar: 'ملاحظات' }), rows: 2, help: say(LONG_HELP) },
    { type: 'submitButton', label: say({ en: 'Save', ar: 'حفظ' }) },
  ],
});

const LIST = '/api/v1/field-help/units';
const PROPERTIES = {
  code: { type: 'string', maxLength: 20, 'x-whity-label': { en: 'Unit code', ar: 'رمز الوحدة' }, 'x-whity-help': { en: 'As it is on the door.', ar: 'كما هو على الباب.' } },
  floor: { type: 'integer', 'x-whity-label': { en: 'Floor', ar: 'الطابق' } },
  notes: { type: 'string', maxLength: 500, 'x-whity-label': { en: 'Notes', ar: 'ملاحظات' }, 'x-whity-help': LONG_HELP },
};
const SPEC = {
  [LIST]: {
    get: { responses: { 200: { content: { 'application/json': { schema: { type: 'object', properties: { data: { type: 'array', items: { type: 'object', properties: { id: { type: 'integer' }, ...PROPERTIES } } } } } } } } } },
    post: { requestBody: { content: { 'application/json': { schema: { type: 'object', required: ['code'], properties: PROPERTIES } } } } },
  },
};

async function open(page: Page, language: Language, screen: 'blocks' | 'crud'): Promise<Locator> {
  const feature = {
    id: `field-help-${screen}`, plugin: 'FieldHelp', label: language === 'ar' ? 'الوحدات' : 'Units', icon: null, group: 'plugins', order: 999, screen,
    resource: screen === 'crud' ? { basePath: LIST, titleField: 'code' } : null, action: null, embed: null, requiredPermission: 'field_help:view',
    capabilities: { canCreate: true, canEdit: true, canDelete: true }, capabilityReasons: {},
    ...(screen === 'blocks' ? { blocks: [{ type: 'card', title: language === 'ar' ? 'وحدة جديدة' : 'New unit', children: [BLOCK_FORM((text) => text[language])] }] } : {}),
  };
  await allow(page, ['field_help:view', 'field_help:manage']);
  await answer(page, { [LIST.replace('/api/v1', '')]: [{ id: 1, code: 'A-101', floor: 1, notes: '' }] });
  await page.route((url) => url.pathname === '/api/v1/frontend/features', async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { data: unknown[] };
    await route.fulfill({ response, json: { ...body, data: [...body.data, feature] } });
  });
  await page.route((url) => url.pathname === '/openapi.json', async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { paths: Record<string, unknown> };
    await route.fulfill({ response, json: { ...body, paths: { ...body.paths, ...SPEC } } });
  });
  await speak(page, language);
  await page.goto(`/admin/x/${feature.id}`);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  if (screen === 'blocks') return page.locator('main').first();
  await page.locator('main').first().getByRole('button', { name: language === 'ar' ? 'إنشاء' : 'Create', exact: true }).click();
  return page.getByRole('dialog');
}

test.afterEach(async ({ page }) => {
  await speak(page, 'en');
});

test('a line stands under its field and is read out with it, and with its error', async ({ page }) => {
  const form = await open(page, 'en', 'blocks');
  const rent = form.getByRole('spinbutton', { name: 'Rent' });
  await expect(rent).toHaveAccessibleDescription(RENT_HELP.en);
  const [box, line] = await Promise.all([rent.boundingBox(), form.getByText(RENT_HELP.en).boundingBox()]);
  expect(line!.y).toBeGreaterThanOrEqual(box!.y + box!.height);
  const next = await form.getByText('Kind', { exact: true }).first().boundingBox();
  expect(next!.y - (line!.y + line!.height), 'nearer its own field than the next one').toBeGreaterThan(line!.y - (box!.y + box!.height));
  await expect(form.getByRole('textbox', { name: 'Tenant' })).not.toHaveAttribute('aria-describedby');

  await form.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(rent).toHaveAccessibleDescription(/^For one month.* Rent /);
});

test('a generated form shows it too', async ({ page }) => {
  const form = await open(page, 'en', 'crud');
  await expect(form.getByLabel(/^Unit code/)).toHaveAccessibleDescription('As it is on the door.');
  await expect(form.getByLabel(/^Floor/)).not.toHaveAttribute('aria-describedby');
});

test.describe('on a phone', () => {
  test.use(PHONE);

  for (const language of ['en', 'ar'] as const) {
    test(`fits with the largest text, ${language}`, async ({ page }) => {
      await withLargerText(page);
      const form = await open(page, language, 'blocks');
      await expect(form.getByText(LONG_HELP[language])).toBeVisible();
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await expectNothingSideways(page);
      await expectFitsTheSmallest(page);
    });
  }
});

test.describe('Pictures of help under a field', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');

  const LOOKS = [
    ['computer', 'en', { viewport: { width: 1280, height: 900 } }],
    ['phone', 'ar', { ...PHONE, viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 }],
  ] as const;
  for (const [device, language, use] of LOOKS) test.describe(device, () => {
    test.use(use);
    for (const text of ['standard', 'larger'] as const) for (const screen of ['blocks', 'crud'] as const) {
      test(`${screen} ${language} ${text}`, async ({ page }, testInfo) => {
        if (text === 'larger') await withLargerText(page);
        const form = await open(page, language, screen);
        await still(page);
        await picture(page, testInfo, `field-help-${screen}-${device}-${language}-${text}-1`);
        if (screen === 'blocks') await form.getByRole('button', { name: language === 'ar' ? 'حفظ' : 'Save', exact: true }).click();
        await form.getByText(LONG_HELP[language]).scrollIntoViewIfNeeded();
        await still(page);
        await picture(page, testInfo, `field-help-${screen}-${device}-${language}-${text}-2`);
      });
    }
  });
});
