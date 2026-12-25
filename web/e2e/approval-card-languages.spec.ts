import { test, expect, type Page } from '@playwright/test';
import { sampleProposal } from './support/sample-inbox';
import { picture, PICTURES } from './support/pictures';

/**
 * WHIT-1965: an approval on a phone, in both languages. The name's Arabic is
 * harmless and its English says something else; the reader is told there is
 * another text before Approve. The proposal is made up here, the rest is the
 * real app. Pictures only: `gh workflow run e2e.yml --ref <branch> -f pictures=true`.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const TRAP = { ar: 'خصم صغير على الكعك', en: 'Give every cake away for free' };
const WORDS = {
  en: { also: 'Also in Arabic', missing: 'There is no Arabic text.', shown: TRAP.en, hidden: TRAP.ar, list: 'Show the list' },
  ar: { also: 'وبالإنجليزية أيضًا', missing: 'لا يوجد نص بالعربية.', shown: TRAP.ar, hidden: TRAP.en, list: 'عرض القائمة' },
};

const info = { plainName: 'Change a form', plainNameAr: 'تعديل نموذج' };
const card = sampleProposal(1, 12, {
  tool: 'patch_api_forms_id', summary: 'Change a form', toolInfo: info, permissions: ['forms:write'],
  arguments: { name: TRAP, description: { ar: '', en: 'Cakes for two' }, form_key: 'cake-order' },
});
const decided = sampleProposal(2, 60, {
  tool: 'patch_api_forms_id', summary: 'Change a form × 2', toolInfo: info, status: 'approved', decidedAt: new Date().toISOString(),
  items: [1, 2].map((item) => ({ item, name: JSON.stringify(TRAP), arguments: {}, diff: null, status: 'done', message: null })),
});

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe('An approval in two languages @pictures', () => {
  test.skip(!PICTURES, 'Pictures are taken on request.');
  test.use({ viewport: { width: 390, height: 844 } });
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    const L = WORDS[language];
    const start = async (page: Page) => {
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      await page.route((url) => url.pathname === '/api/v1/me/agent-proposals', (route) => route.fulfill({ json: { data: [card, decided] } }));
    };

    test(`the card and Decided on a phone (${language})`, async ({ page }, testInfo) => {
      await start(page);
      await page.goto('/admin/approvals');
      const article = page.locator('[data-slot="action-proposal"]').first();
      await expect(article.getByText(L.shown)).toBeVisible();
      await expect(article.getByText(L.hidden)).toHaveCount(0);
      await article.scrollIntoViewIfNeeded();
      await picture(page, testInfo, `card-${language}-1-closed`);
      const also = article.getByRole('button', { name: L.also }).first();
      expect((await also.boundingBox())!.height).toBeGreaterThanOrEqual(44);
      await also.click();
      await expect(article.getByText(L.hidden)).toBeVisible();
      await picture(page, testInfo, `card-${language}-2-open`);
      expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);

      await page.getByRole('tab').nth(1).click();
      await page.getByTestId('decided-2').getByRole('button', { name: L.list }).click();
      await page.getByTestId('decided-2').getByRole('button', { name: L.also }).first().click();
      await picture(page, testInfo, `decided-${language}`);
      expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);
    });

    test(`easy mode on a phone (${language})`, async ({ page }, testInfo) => {
      await start(page);
      await page.route('**/api/v1/me/display-preferences', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        await route.fulfill({ response, json: { ...body, data: { ...body.data, appMode: 'easy' } } });
      });
      await page.route((url) => url.pathname === '/api/v1/me/waiting', (route) =>
        route.fulfill({ json: { data: [{ key: 'proposal:1', kind: 'proposal', at: card.createdAt, source: 'proposals', proposal: card }], counts: { inbox: 0, proposals: 1, total: 1 }, types: [], next_cursor: null, unavailable: [], truncated: [] } }),
      );
      await page.goto('/admin/inbox?answer=proposal%3A1');
      await expect(page.getByText(L.shown)).toBeVisible();
      await picture(page, testInfo, `easy-${language}-1-closed`);
      await page.getByRole('button', { name: L.also }).first().click();
      await expect(page.getByText(L.hidden)).toBeVisible();
      await picture(page, testInfo, `easy-${language}-2-open`);
      expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);
    });
  }
});
