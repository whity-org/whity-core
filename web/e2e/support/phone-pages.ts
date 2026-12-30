import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectFitsTheSmallest, expectNothingSideways, expectRowsFit, speak, still, withLargerText, type Language } from './phone';

/** One page of the phone round (WHIT-1815), with made-up records. */
export interface PhonePage {
  name: string;
  path: string;
  permissions: readonly string[];
  /** GETs under /api/v1 by path: the `data` of the answer, or the whole answer from `whole`. */
  answers: Record<string, unknown>;
  /** Text of the row that shows the records have arrived. */
  shows: string;
  /** Where that text stands, when it is not in a row. */
  within?: string;
  /** What to do before looking, such as opening a tab. */
  before?: (page: Page) => Promise<void>;
}

const main = (page: Page) => page.locator('main').first();
const row = (page: Page, { shows, within = 'tr:visible, [role="row"]:visible, li:visible' }: PhonePage) => main(page).locator(within).filter({ hasText: shows }).first();

async function open(page: Page, language: Language, each: PhonePage) {
  const { path, permissions, answers, before } = each;
  await allow(page, permissions);
  await answer(page, answers);
  await speak(page, language);
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  await before?.(page);
  await expect(row(page, each)).toBeVisible();
}

/** A group can have its pictures on a computer too, so one look covers both. */
const COMPUTER = { width: 1280, use: { viewport: { width: 1280, height: 800 } } };

/** Each page fits at the largest text, and has its pictures when they are asked for. */
export function phonePages(group: string, pages: readonly PhonePage[], { computer = false }: { computer?: boolean } = {}): void {
  test.describe(`${group} on a phone`, () => {
    test.use(PHONE);
    test.afterEach(async ({ page }) => {
      await speak(page, 'en');
    });
    for (const language of ['en', 'ar'] as const) for (const each of pages) {
      test(`${each.name} fits, with the largest text, ${language}`, async ({ page }) => {
        await withLargerText(page);
        await open(page, language, each);
        await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
        await expectNothingSideways(page);
        await expectRowsFit(page);
        await expectFitsTheSmallest(page);
      });
    }
  });

  test.describe(`Pictures: ${group}`, { tag: '@pictures' }, () => {
    test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
    test.afterEach(async ({ page }) => {
      await speak(page, 'en');
    });
    for (const { width, use } of computer ? [...PICTURE_PHONES, COMPUTER] : PICTURE_PHONES) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${width} ${colorScheme}`, () => {
      test.use({ ...use, colorScheme });
      for (const language of ['en', 'ar'] as const) for (const text of width === COMPUTER.width ? (['standard'] as const) : (['standard', 'larger'] as const)) {
        test(`${language} ${text}`, async ({ page }, testInfo) => {
          test.setTimeout(180_000);
          if (text === 'larger') await withLargerText(page);
          for (const each of pages) {
            await open(page, language, each);
            await row(page, each).evaluate((el) => el.scrollIntoView({ block: 'center' }));
            await still(page);
            await picture(page, testInfo, `round-${each.name}-${language}-${colorScheme}-${text}-${width}`);
          }
        });
      }
    });
  });
}
