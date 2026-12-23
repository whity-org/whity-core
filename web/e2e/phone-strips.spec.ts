import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, PICTURE_PHONES, allow, answer, expectNothingSideways, speak, still, withLargerText, type Language } from './support/phone';

/**
 * WHIT-1845: on a phone nothing is a strip to swipe. A board names its open
 * column and opens the others, Chat's kinds go into More, the collections are in
 * the Folder sheet, and a narrow tablet opens Settings as the phone's menu.
 */

const main = (page: Page) => page.locator('main').first();

const STAGES = ([['New', 'جديدة'], ['Qualified', 'مؤهلة'], ['Offer sent', 'عرض مرسل'], ['Talking about the price', 'التفاوض على السعر'], ['Contract', 'العقد']] as const).map(([en, ar], i) => ({
  id: 901 + i, name: en, names: { en, ar }, position: i, probability: 20 * i, kind: 'open', rotting_days: null,
}));
const deal = (id: number, title: string, company_name: string, value_minor: number, stage: number) => ({
  id, number: `D-00${id}`, title, pipeline_id: 91, stage_id: STAGES[stage].id, stage_name: STAGES[stage].name, stage_names: STAGES[stage].names, status: 'open', value_minor, currency: 'JOD', probability: 40, weighted_minor: 0,
  expected_close_on: null, owner_name: 'Sara Haddad', contact_name: null, company_name, source: 'manual', is_stale: false,
});
const DEALS = [deal(12, 'Bread for the new branch', 'Northwind', 31200500, 0), deal(11, 'Cakes for the graduation days', 'Learnco', 1234567890, 3)];
const task = (id: number, title: string, column: string) => ({
  id: `t${id}`, short_id: `EB-${id}`, title, status: column === 'done' ? 'done' : column === 'todo' ? 'pending' : 'in_progress', column, gate: column === 'review' ? 'awaiting_review' : 'none', url: 'https://example.com', labels: [], checks: null, due_date: null,
});
const BOARD = {
  project: { id: 'p1', slug: 'bakery', prefix: 'EB', name: 'Example Bakery', url: 'https://example.com' }, sections: [],
  tasks: [task(1, 'Order flour for January', 'todo'), task(2, 'Repair the big oven', 'doing'), task(3, 'Price list for Learnco', 'review'), task(4, 'New Friday hours', 'done')],
};

async function samples(page: Page, language: Language) {
  await allow(page, ['deals:read', 'deals:write', 'tasks:read', 'tasks:write']);
  await answer(page, {
    '/crm/pipelines': [{ id: 91, name: 'Sales', names: { en: 'Sales', ar: 'المبيعات' }, position: 0, is_default: true, currency: null, stages: STAGES }],
    '/crm/pipelines/91/summary': { pipeline_id: 91, stages: STAGES.map((stage) => ({ stage_id: stage.id, count: DEALS.filter((d) => d.stage_id === stage.id).length, totals: [] })) },
    '/tasks/boards/EB': BOARD,
  });
  await page.route((url) => url.pathname === '/api/v1/crm/deals', (route) => {
    const data = DEALS.filter((d) => String(d.stage_id) === new URL(route.request().url()).searchParams.get('stage_id'));
    return route.fulfill({ json: { data, total: data.length } });
  });
  await speak(page, language);
}

const PAGES = [
  ['pipeline', '/sales/pipeline', (page: Page) => main(page).getByTestId('deal-stage-picker')],
  ['board', '/boards/EB', (page: Page) => main(page).getByTestId('board-column-picker')],
  ['chat', '/chat', (page: Page) => main(page).getByRole('tab').first()],
  ['documents', '/admin/document-library', (page: Page) => main(page).getByTestId('folders-trigger')],
] as const;

test.describe('No strips to swipe on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) for (const [name, path, control] of PAGES) {
    test(`${name} fits, with the largest text, ${language}`, async ({ page }) => {
      await withLargerText(page);
      await samples(page, language);
      await page.goto(path);
      await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'larger');
      await expect(control(page)).toBeVisible();
      await expectNothingSideways(page);
    });
  }

  test('the pipeline opens another stage from its button', async ({ page }) => {
    await samples(page, 'en');
    await page.goto('/sales/pipeline');
    const stage = main(page).getByTestId('deal-stage-picker');
    await expect(stage).toHaveAccessibleName('Stage: New (1)');
    await expect(main(page).getByText('Bread for the new branch').filter({ visible: true })).toHaveCount(1);
    await stage.click();
    await page.getByRole('menuitemradio', { name: 'Talking about the price' }).click();
    await expect(stage).toHaveAccessibleName('Stage: Talking about the price (1)');
    await expect(main(page).getByText('Cakes for the graduation days').filter({ visible: true })).toHaveCount(1);
  });

  test('a task board shows the column its button names', async ({ page }) => {
    await samples(page, 'en');
    await page.goto('/boards/EB');
    await expect(main(page).getByText('Order flour for January')).toBeVisible();
    await expect(main(page).getByText('Repair the big oven')).toBeHidden();
    await main(page).getByTestId('board-column-picker').click();
    await page.getByRole('menuitemradio').nth(1).click();
    await expect(main(page).getByText('Repair the big oven')).toBeVisible();
    await expect(main(page).getByText('Order flour for January')).toBeHidden();
  });
});

test.describe('Settings on a narrow tablet', () => {
  test.use({ viewport: { width: 700, height: 900 } });

  test('opens as the menu page, and a page leads back to it', async ({ page }) => {
    await page.goto('/settings');
    await expect(page.getByTestId('settings-menu')).toBeVisible();
    await expectNothingSideways(page);
    await page.getByTestId('settings-menu-row-profile').click();
    await page.waitForURL('**/settings/profile');
    await expect(page.getByTestId('settings-area-nav')).toBeHidden();
    await page.getByTestId('settings-back').getByRole('link').click();
    await expect(page.getByTestId('settings-menu')).toBeVisible();
  });
});

test.describe('Pictures without strips', { tag: '@pictures' }, () => {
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
        await samples(page, language);
        for (const [name, path, control] of PAGES) {
          await page.goto(path);
          await expect(control(page)).toBeVisible();
          await still(page);
          await picture(page, testInfo, `strips-${name}-${language}-${colorScheme}-${text}-${width}`);
          if (name === 'pipeline') {
            await control(page).click();
            await still(page);
            await picture(page, testInfo, `strips-${name}-open-${language}-${colorScheme}-${text}-${width}`);
            await page.keyboard.press('Escape');
          }
        }
        await page.setViewportSize({ width: 700, height: 900 });
        await page.goto('/settings');
        await expect(page.getByTestId('settings-menu')).toBeVisible();
        await still(page);
        await picture(page, testInfo, `strips-settings-${language}-${colorScheme}-${text}-${width}`);
      });
    }
  });
});
