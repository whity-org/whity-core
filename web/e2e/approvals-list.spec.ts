import { test, expect, type Page } from '@playwright/test';
import { answer, PHONE, speak, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-1766: 50 calls an AI app asked for together, on one card. The whole
 * list stands on the page, with Approve under it (WHIT-2008). The list itself is made up here (an app
 * has to ask for one); everything around it is the real app. The pictures are
 * attached to the report.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const TOPICS = {
  en: ['Why does bread dough rise in a warm place?', 'What does salt do to yeast?', 'How long does a sourdough starter keep?'],
  ar: ['لماذا يرتفع العجين في مكان دافئ؟', 'ماذا يفعل الملح بالخميرة؟', 'كم يوماً يبقى خمير العجين صالحاً؟'],
};

function list(language: 'en' | 'ar') {
  return {
    id: 1,
    agent: { name: 'Study helper', nameAr: 'مساعد الدراسة' },
    status: 'waiting',
    tool: 'lessons_approve',
    toolInfo: {
      plainName: 'Approve a question',
      plainNameAr: 'الموافقة على سؤال',
      area: { id: 'lessons', title: 'Lessons', titleAr: 'الدروس' },
      agentAccess: 'proposes',
      readOnly: false,
      undoWindowSeconds: null,
    },
    tier: 2,
    summary: 'Approve a question × 50',
    arguments: {},
    diff: null,
    permissions: ['lessons:manage'],
    undoWindowSeconds: null,
    result: null,
    decidedAt: null,
    expiresAt: '2099-01-01 00:00:00',
    createdAt: '2026-12-22 09:00:00',
    action: null,
    items: Array.from({ length: 50 }, (_, i) => ({
      item: i + 1,
      name: i === 3 ? null : `${TOPICS[language][i % 3]} (${i + 1})`,
      arguments: { question: i + 1 },
      diff: i === 1 ? [{ label: language === 'ar' ? 'الإجابة الصحيحة' : 'Right answer', after: 'B', peopleOnly: true }] : null,
      status: 'waiting',
      message: null,
    })),
  };
}

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe('A list for one approval', () => {
  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
  });

  for (const language of ['en', 'ar'] as const) {
    for (const [device, size] of [
      ['phone', { width: 390, height: 844 }],
      ['computer', { width: 1280, height: 800 }],
    ] as const) {
      test(`50 items on a ${device} (${language})`, async ({ page }, testInfo) => {
        await page.setViewportSize(size);
        await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
        await page.route(
          (url) => url.pathname === '/api/v1/me/agent-proposals',
          (route) => route.fulfill({ json: { data: [list(language)] } }),
        );
        await page.goto('/admin/approvals');
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');

        const box = page.getByRole('list', { name: language === 'ar' ? 'محتوى هذه القائمة' : 'What is in this list' });
        await expect(box.getByRole('checkbox')).toHaveCount(50);
        const approve = page.getByRole('button', { name: /50/ }).last();
        expect(await box.evaluate((element) => element.scrollHeight - element.clientHeight), 'no item is cut off').toBeLessThanOrEqual(0);
        await testInfo.attach(`${device}-${language}-1-top`, { body: await page.screenshot(), contentType: 'image/png' });

        await expect(approve).toBeEnabled();
        await approve.scrollIntoViewIfNeeded();
        await testInfo.attach(`${device}-${language}-2-end`, { body: await page.screenshot(), contentType: 'image/png' });
        expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);

        // Clicking it at its middle reaches it: no bar of the phone lies over it.
        await approve.click({ trial: true });
      });
    }

    // WHIT-2008: what each one sends, on the narrowest phone.
    test(`what each one does on a small phone (${language})`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width: 320, height: 700 });
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      const calls = [
        { name: 'INV-2026-0001', diff: null, arguments: { id: 1, to: ['bakery@example.com', 'second@example.com'], notes: { en: 'Thank you', ar: 'شكرًا لكم' } } },
        { name: 'INV-2026-0002', diff: [{ label: 'due_date', before: '2027-01-05', after: '2027-02-05' }], arguments: { id: 2, due_date: '2027-02-05', copy_to: 'second@example.com' } },
        { name: 'BILL-2026-0003', diff: null, arguments: { id: 3, lines: [{ description: 'Flour', quantity: 3 }], access_code: '•••' } },
      ];
      const proposal = { ...list(language), items: calls.map((call, i) => ({ item: i + 1, status: 'waiting', message: null, ...call })) };
      await page.route(
        (url) => url.pathname === '/api/v1/me/agent-proposals',
        (route) => route.fulfill({ json: { data: [proposal] } }),
      );
      await page.goto('/admin/approvals');
      await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
      await expect(page.getByRole('checkbox')).toHaveCount(3);
      await page.evaluate(() => document.fonts.ready);
      await testInfo.attach(`small-phone-${language}`, { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
      expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);
    });
  }
});

/** WHIT-2261: Approvals beside the Inbox, for a person to compare. Made-up requests on the real pages. */
test.describe('The tabs of Approvals and the Inbox @pictures', () => {
  test.skip(!PICTURES, 'By hand only.');

  const words = {
    en: ['Send the invoice to Orbit', 'Change the opening hours', 'Add a supplier', 'Learnco helper'],
    ar: ['إرسال الفاتورة إلى أوربت', 'تغيير ساعات العمل', 'إضافة مورّد', 'مساعد ليرنكو'],
  };
  const requests = (language: Language) => {
    const [send, hours, supplier, name] = words[language];
    const one = (id: number, summary: string, more: object = {}) => ({
      ...list(language),
      id,
      agent: { name, nameAr: name },
      toolInfo: { ...list(language).toolInfo, plainName: summary, plainNameAr: summary },
      tier: 1,
      summary,
      arguments: { name: 'Example Bakery' },
      diff: [{ field: 'name', label: language === 'ar' ? 'الاسم' : 'Name', after: 'Example Bakery' }],
      items: undefined,
      ...more,
    });
    const now = new Date().toISOString().slice(0, 19).replace('T', ' ');
    return [
      one(1, send),
      one(2, hours, { tier: 2 }),
      one(3, supplier, { status: 'approved', decidedAt: now, createdAt: now }),
      one(4, hours, { status: 'declined', decidedAt: '2026-12-20 09:00:00' }),
      one(5, send, { status: 'expired', expiresAt: '2026-12-19 09:00:00' }),
    ];
  };

  for (const language of ['en', 'ar'] as const) {
    for (const device of ['computer', 'phone'] as const) {
      for (const theme of ['light', 'dark'] as const) {
        test(`${device} ${language} ${theme}`, async ({ browser, baseURL }, testInfo) => {
          test.setTimeout(90_000);
          const context = await browser.newContext({
            baseURL,
            storageState: testInfo.project.use.storageState,
            colorScheme: theme,
            ...(device === 'phone' ? PHONE : { viewport: { width: 1280, height: 800 } }),
          });
          const page = await context.newPage();
          await speak(page, language);
          const take = async (name: string) => {
            await page.evaluate(() => document.fonts.ready);
            await picture(page, testInfo, `${name}-${device}-${language}-${theme}`);
            expect(await sideways(page), `${name}: nothing sticks out sideways`).toBeLessThanOrEqual(0);
          };

          await page.goto('/admin/inbox');
          await expect(page.getByTestId('inbox-tab-todo')).toBeVisible();
          await page.waitForLoadState('networkidle');
          await take('inbox');

          await answer(page, { 'me/agent-proposals': requests(language) });
          await page.goto('/admin/approvals');
          const card = page.locator('[data-slot="tabs-card"]');
          await expect(card.locator('[data-slot="action-proposal"]')).toBeVisible();
          await take('approvals-one');
          await page.getByTestId('approvals-view').click();
          await page.getByRole('menuitemradio').last().click();
          await expect(card.locator('[data-slot="data-table"]')).toBeVisible();
          if (device === 'computer') await card.getByRole('checkbox', { disabled: false }).last().click({ timeout: 10_000 });
          await take('approvals-list');
          await page.getByRole('tab').nth(1).click();
          await expect(page.getByTestId('decided-3')).toBeVisible();
          await take('approvals-decided');
          await page.getByRole('tab').nth(2).click();
          await take('approvals-activity');

          await answer(page, { 'me/agent-proposals': [] });
          await page.goto('/admin/approvals');
          await expect(card.getByRole('status').first()).toBeVisible();
          await take('approvals-empty');
          await page.route(
            (url) => url.pathname === '/api/v1/me/agent-proposals',
            (route) => route.fulfill({ status: 500, json: { error: 'Down for a moment' } }),
          );
          await page.goto('/admin/approvals');
          await expect(card.getByRole('alert')).toBeVisible({ timeout: 30_000 });
          await take('approvals-error');
          await speak(page, 'en');
          await context.close();
        });
      }
    }
  }
});
