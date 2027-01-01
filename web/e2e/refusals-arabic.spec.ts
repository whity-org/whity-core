import { test, expect, type Page } from '@playwright/test';
import { answer, expectNothingSideways, speak } from './support/phone';
import { picture } from './support/pictures';
import { sampleProposal } from './support/sample-inbox';
import { systemStatePath } from './support/storage';

/**
 * WHIT-2241, WHIT-2242: a refusal reads in Arabic for an Arabic reader, and a
 * count has the right word for its number. The refused answers are made up here,
 * as the server sends them: an English sentence with a fixed code beside it.
 *   gh workflow run e2e.yml --ref <branch> -f pictures=true
 */

/** One answer the server refuses. */
const refuse = (page: Page, method: string, path: string, status: number, error: string, details: object) =>
  page.route(
    (url) => url.pathname === `/api/v1/${path}`,
    (route) => (route.request().method() === method ? route.fulfill({ status, json: { error, details } }) : route.fallback()),
  );

const NOW = new Date().toISOString().slice(0, 19).replace('T', ' ');
const DEVICES = {
  phone: { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true },
  computer: { viewport: { width: 1280, height: 800 } },
} as const;

for (const [device, use] of Object.entries(DEVICES)) {
  test.describe(`Refusals and counts in Arabic, on a ${device} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.beforeEach(({ page }) => speak(page, 'ar'));
    test.afterEach(async ({ page }) => {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await speak(page, 'en');
    });

    test('a setting that can’t be saved', async ({ page }, testInfo) => {
      const english = 'timezone must be a valid IANA time zone identifier.';
      await refuse(page, 'PATCH', 'settings', 422, 'Validation failed', { timezone: english, reasons: { timezone: { code: 'timezone_wrong' } } });
      await page.goto('/admin/settings');
      await page.locator('#tenant-support_email').fill('hello@example.com');
      await page.getByRole('button', { name: 'حفظ إعدادات مساحة العمل' }).click();
      await expect(page.getByText('اختر منطقة زمنية من القائمة.')).toBeInViewport();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-1-setting`);
    });

    test('a two-step reset the same person can’t approve twice', async ({ page }, testInfo) => {
      const english = 'You gave the first approval. A different admin has to give the second.';
      await answer(page, {
        '2fa-recovery/pending': [
          {
            id: 7, profile_id: 9001, email: 'amira@example.com', display_name: 'أميرة خالد', reason: 'ضاع هاتفي', created_at: NOW,
            requested_from: null, last_signed_in_at: NOW, checks: [], first_approval: null,
          },
        ],
      });
      await refuse(page, 'POST', '2fa-recovery/identity-check', 409, english, { reason: 'same_admin' });
      await page.goto('/admin/approval-gating/two-factor-recovery');
      await page.getByRole('button', { name: 'أكّد هويتك ووافِق' }).click();
      await expect(page.getByText('أعطيت أنت الموافقة الأولى.')).toBeInViewport();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-2-two-step`);
    });

    test('requests that waited, each with the right word for its number', async ({ page }, testInfo) => {
      const day = 24 * 60;
      const contact = (id: number, ago: number, name: string, undoWindowSeconds: number) =>
        sampleProposal(id, ago, {
          summary: 'Add a contact', subject: name, permissions: ['contacts:write'], arguments: { name }, undoWindowSeconds, expiresAt: null,
          toolInfo: { plainName: 'Add a contact', plainNameAr: 'إضافة جهة اتصال' },
        });
      await answer(page, {
        'me/agent-proposals': [contact(1, 11 * day, 'Orbit', 11 * 86400), contact(2, 5 * day, 'Northwind', 3 * 86400), contact(3, 2 * day, 'Example Bakery', 2 * 3600)],
      });
      await page.goto('/admin/approvals');
      await expect(page.locator('main')).toContainText('11 يومًا');
      await picture(page, testInfo, `refusals-${device}-ar-3-one-request`);
      await page.getByTestId('approvals-view').click();
      await page.getByRole('menuitemradio').last().click();
      await expect(page.locator('main')).toContainText('5 أيام');
      await expect(page.locator('main')).toContainText('يومان');
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-4-counts`);
    });

    test('a platform whose name can’t be used', async ({ page }, testInfo) => {
      const english = 'A name has no web address in it';
      await answer(page, { platform: null });
      await refuse(page, 'POST', 'platform', 422, english, { field: 'name', code: 'name_link' });
      await page.goto('/platform/vendors');
      await page.getByTestId('platform-start').click();
      await page.locator('#platform-name-en').fill('www.example-market.com');
      await page.getByTestId('platform-start-save').click();
      await expect(page.getByText('لا يمكن أن يحتوي الاسم على عنوان موقع.')).toBeInViewport();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-6-platform`);
    });

    test('a sales report whose dates can’t be used', async ({ page }, testInfo) => {
      const english = 'to is on or after from, and at most two years later';
      await refuse(page, 'GET', 'crm/reports/win_rate', 422, english, { field: 'to', code: 'period_wrong' });
      await page.goto('/sales/reports');
      await page.locator('#reports-key').click();
      await page.getByRole('option', { name: 'نسبة الفوز' }).click();
      await page.locator('#reports-period').click();
      await page.getByRole('option', { name: 'اختر التواريخ' }).click();
      // The last day before the first.
      for (const [field, day] of [['#reports-from', '20'], ['#reports-to', '10']]) {
        await page.locator(field).click();
        await page.locator('[data-slot="popover-content"]').last().getByRole('button', { name: day, exact: true }).click();
      }
      const why = page.getByText('اختر مدة لا تزيد على سنتين، على ألا يأتي اليوم الأول بعد الأخير.');
      await why.scrollIntoViewIfNeeded();
      await expect(why).toBeInViewport();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-7-report`);
    });
  });

  test.describe(`A visitor and a document, refused in Arabic, on a ${device} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2 });
    test.beforeEach(({ page }) => speak(page, 'ar'));
    test.afterEach(async ({ page }) => {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await speak(page, 'en');
    });

    test('a chat with a business, with an address that isn’t right', async ({ page }, testInfo) => {
      const english = 'The email address is not valid.';
      await answer(page, {
        'public/chat/example-bakery': { workspace_name: 'Example Bakery', greeting: 'أهلًا بك! كيف نساعدك؟', max_length: 4000, bot_check: null, bot_check_ready: true, brand: null },
      });
      await refuse(page, 'POST', 'public/chat/example-bakery/conversations', 422, english, { code: 'email_wrong' });
      await page.goto('/chat/example-bakery');
      await page.locator('#chat-email').fill('amira@example');
      await page.getByRole('textbox', { name: 'رسالتك' }).fill('هل تفتحون يوم الجمعة؟');
      await page.getByRole('button', { name: 'إرسال', exact: true }).click();
      const why = page.getByText('يبدو أن عنوان البريد غير صحيح. راجعه، أو اتركه فارغًا.');
      await why.scrollIntoViewIfNeeded();
      await expect(why).toBeInViewport();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-8-chat`);
    });

    test('a document with a value that is too long', async ({ page }, testInfo) => {
      const headers = { 'X-Requested-With': 'XMLHttpRequest' };
      const made = await page.request.post('/api/v1/document-sources', {
        headers,
        data: {
          kind: 'template', title: 'خطاب إلى مورّد', scope: 'tenant', own_fields: [{ key: 'supplier', label: 'المورّد' }],
          blocks: [{ id: 'b1', type: 'paragraph', content: [{ type: 'field', path: 'template.supplier', label: 'المورّد' }] }],
        },
      });
      expect(made.status()).toBe(201);
      const id = (await made.json()).data.id as number;
      try {
        const published = await page.request.post(`/api/v1/document-sources/${id}/publish`, { headers: { ...headers, 'If-Match': '"1"' } });
        expect(published.status()).toBe(201);
        const english = "'values.template.supplier' must be text of at most 1000 characters";
        await refuse(page, 'POST', 'documents', 422, english, { code: 'value_long', max: 1000 });
        await page.goto(`/admin/document-sources/${id}?issue=1`);
        await page.locator('#issue-field-supplier').fill('Northwind');
        await page.getByRole('button', { name: 'إصدار', exact: true }).click();
        await expect(page.getByText('إحدى القيم طويلة جدًا. الحد الأقصى 1000 حرف.')).toBeInViewport();
        await expect(page.getByText(english)).toHaveCount(0);
        await picture(page, testInfo, `refusals-${device}-ar-9-document`);
      } finally {
        await page.request.delete(`/api/v1/document-sources/${id}`, { headers });
      }
    });
  });

  test.describe(`What a store refuses, in Arabic, on a ${device} @pictures`, () => {
    test.use({ ...use, deviceScaleFactor: 2, storageState: systemStatePath });
    test.beforeEach(({ page }) => speak(page, 'ar'));
    test.afterEach(async ({ page }) => {
      await page.unrouteAll({ behavior: 'ignoreErrors' });
      await speak(page, 'en');
    });

    test('a store that can’t be reached', async ({ page }, testInfo) => {
      const english = 'The store could not be reached.';
      await answer(page, {
        'plugins/store/allowed': { hosts: ['store.example.com'], enabled: true, can_install: true, can_install_declarative: true, connection: { connected: false } },
      });
      await refuse(page, 'GET', 'plugins/store/catalog', 502, english, { code: 'store_unreachable' });
      await page.goto('/admin/plugins/store');
      await expect(page.getByText('تعذّر الوصول إلى المتجر', { exact: false })).toBeVisible();
      await expect(page.getByText(english)).toHaveCount(0);
      await expectNothingSideways(page);
      await picture(page, testInfo, `refusals-${device}-ar-5-store`);
    });
  });
}
