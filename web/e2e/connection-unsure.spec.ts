import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectNothingSideways, speak, still, whole, withLargerText, type Language } from './support/phone';

/**
 * A connected product whose sync was stopped while records were on their way
 * (WHIT-2036): a person links the one that is there, sends it again, or leaves it.
 */

const WORDS = {
  en: { link: 'It’s already there', send: 'Send it again', leave: 'Leave it, don’t send', confirm: 'Link them', gone: 'Linked' },
  ar: { link: 'إنه موجود هناك', send: 'أرسله مجددًا', leave: 'اتركه ولا ترسله', confirm: 'اربطهما', gone: 'تم الربط' },
} as const;
const product = { en: 'Example CRM', ar: 'Example CRM' };
const minutes = (n: number) => new Date(Date.now() - n * 60_000).toISOString();
const waiting = (id: number, name: string, more: Record<string, unknown> = {}) => ({ id, record_type: 'contact', whity_id: 100 + id, name, twice: false, found: null, since: minutes(30), ...more });
const connection = (linked: boolean) => ({
  id: 5, provider: 'example-crm', product, offered: true, name: 'Example CRM', status: 'active', sign_in: 'api_key', account: 'Example Bakery', scopes: [], profile_id: 1,
  preview: null, last_error: null, attention_since: null, last_sync_at: minutes(4), disconnected_at: null, created_at: minutes(9000), links: 214, not_sent: [],
  unsure: [
    ...(linked ? [] : [waiting(1, 'Ibrahim Mansour', { found: { id: '4821', name: 'Ibrahim K. Mansour' } })]),
    waiting(2, 'Emad Nasser'),
    waiting(3, 'Northwind Bakeries and Kitchens of Greater Amman', { twice: true }),
  ],
  jobs: [
    { key: 'people-in', label: { en: 'Contacts into Whity', ar: 'جهات الاتصال إلى Whity' }, record_type: 'contact', direction: 'in', every_minutes: 15, last_success_at: minutes(4), failures: 0, last_error: null },
    { key: 'people-out', label: { en: 'Contacts out of Whity', ar: 'جهات الاتصال من Whity' }, record_type: 'contact', direction: 'out', every_minutes: 15, last_success_at: minutes(4), failures: 0, last_error: null },
  ],
  log: [],
});

async function open(page: Page, language: Language) {
  await allow(page, ['connections:manage', 'contacts:read']);
  await answer(page, { 'connections/products/5': connection(false), 'connections/products': whole({ data: [], offered: [] }) });
  await speak(page, language);
  await page.goto('/admin/settings/connections/products/5');
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  const list = page.getByRole('list').filter({ hasText: 'Ibrahim Mansour' });
  await expect(list).toBeVisible();
  return list;
}

test.describe('Records that may have arrived, on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) {
    test(`the one that was found is offered, asked about and linked, ${language}`, async ({ page }) => {
      const say = WORDS[language];
      await withLargerText(page);
      const list = await open(page, language);
      const [found, plain, twice] = [0, 1, 2].map((i) => list.getByRole('listitem').nth(i));
      await expect(found).toContainText('Ibrahim K. Mansour');
      // The sentence reads in the page's direction, whatever letters the name above it has.
      await expect(found.getByText('Ibrahim K. Mansour')).toHaveCSS('direction', language === 'ar' ? 'rtl' : 'ltr');
      await expect(plain.getByRole('button', { name: say.link })).toHaveCount(0);
      await expect(twice.getByRole('button', { name: say.send })).toHaveCount(0);
      await expect(twice.getByRole('button', { name: say.leave })).toBeVisible();
      await expectNothingSideways(page);

      let sent: unknown = null;
      await page.route('**/api/v1/connections/products/5/unsure/1/link', async (route) => {
        sent = route.request().postDataJSON();
        await answer(page, { 'connections/products/5': connection(true) });
        await route.fulfill({ json: { data: connection(true) } });
      });
      await found.getByRole('button', { name: say.link }).click();
      await page.getByRole('button', { name: say.confirm }).click();
      await expect(page.getByText(say.gone, { exact: true }).first()).toBeVisible();
      await expect(page.getByText('Ibrahim K. Mansour')).toHaveCount(0);
      expect(sent).toEqual({ found: '4821' });
    });
  }
});

test.describe('Pictures of records that may have arrived', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const { width, use } of PICTURE_PHONES) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${width} ${colorScheme}`, () => {
    test.use({ ...use, colorScheme });
    for (const language of ['en', 'ar'] as const) {
      test(language, async ({ page }, testInfo) => {
        const list = await open(page, language);
        await list.evaluate((part) => part.scrollIntoView({ block: 'start' }));
        await still(page);
        await picture(page, testInfo, `unsure-${language}-${colorScheme}-${width}-1`);
        await page.getByRole('button', { name: WORDS[language].link }).click();
        await expect(page.getByRole('button', { name: WORDS[language].confirm })).toBeVisible();
        await picture(page, testInfo, `unsure-${language}-${colorScheme}-${width}-2-asked`);
      });
    }
  });
});
