import { test, expect, type Page } from '@playwright/test';
import { uniqueSuffix } from './support/constants';

/**
 * WHIT-1778 and WHIT-1780: a role that reads visit records, and the people in
 * it. The role, the page and what it opens are the real app; the code and what
 * follows it are answered here, because a test can't read the person's code.
 * The pictures are attached to the report.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const NOTES = 'calendar:visit_notes';
const WORDS = {
  en: { access: 'Access', allow: 'Allow visit records', next: 'Continue', add: 'Add people', opens: /Whoever has this role can read visit notes/, readers: /Everyone you add will be able to read/, search: 'Search by name' },
  ar: { access: 'ما يمكن لهذا الدور فعله', allow: 'السماح بسجلات الزيارات', next: 'متابعة', add: 'إضافة أشخاص', opens: /كل من لديه هذا الدور يستطيع قراءة ملاحظات الزيارات/, readers: /كل من تضيفه سيستطيع قراءة ملاحظات الزيارات/, search: 'ابحث بالاسم' },
} as const;

const sideways = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe('A role that reads visit records', () => {
  let roleId: number | null = null;

  test.afterEach(async ({ page }) => {
    await page.request.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS });
    if (roleId !== null) await page.request.delete(`/api/v1/roles/${roleId}`, { headers: HEADERS });
    roleId = null;
  });

  for (const language of ['en', 'ar'] as const) {
    for (const [device, size] of [
      ['phone', { width: 390, height: 844 }],
      ['computer', { width: 1280, height: 800 }],
    ] as const) {
      test(`given and filled on a ${device} (${language})`, async ({ page }, testInfo) => {
        const words = WORDS[language];
        const shot = async (name: string) => {
          await testInfo.attach(`${device}-${language}-${name}`, { body: await page.screenshot({ animations: 'disabled' }), contentType: 'image/png' });
          expect(await sideways(page), 'nothing sticks out sideways').toBeLessThanOrEqual(0);
        };
        await page.setViewportSize(size);
        const made = await page.request.post('/api/v1/roles', { data: { name: `Clinic ${uniqueSuffix()}`, description: 'Doctors', permissions: [] }, headers: HEADERS });
        expect(made.ok(), await made.text()).toBeTruthy();
        roleId = ((await made.json()) as { data: { id: number } }).data.id;
        await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });

        let has = false;
        const answer = () => ({ data: { permissions: [{ name: NOTES, has }], yours: false, private: false } });
        const check = { data: { method: 'totp', email_hint: null } };
        const base = `/api/v1/roles/${roleId}/given-permissions`;
        await page.route((url) => url.pathname === `${base}/identity-check` || url.pathname === `${base}/people/identity-check`, (route) => route.fulfill({ json: check }));
        await page.route((url) => url.pathname === `${base}/people`, (route) => route.fulfill({ json: { data: { added: 1, invited: null, delivery: null, link: null } } }));
        await page.route(
          (url) => url.pathname === base,
          (route) => {
            if (route.request().method() === 'POST') has = true;
            // Before it is given, the server itself says what this role has.
            return has ? route.fulfill({ json: answer() }) : route.continue();
          },
        );

        await page.goto(`/admin/roles/${roleId}`);
        await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
        await page.getByRole('tab', { name: words.access }).click();
        const part = page.getByTestId('role-visit-records');
        await expect(part).toContainText(words.opens);
        const allow = part.getByRole('button', { name: words.allow });
        await allow.scrollIntoViewIfNeeded();
        await shot('1-role');

        await allow.click();
        await expect(page.getByRole('alertdialog')).toContainText(words.opens);
        await shot('2-asks');
        await page.getByRole('button', { name: words.next }).click();
        await expect(page.getByRole('dialog').getByRole('textbox')).toHaveCount(6);
        await shot('3-code');
        await page.getByRole('dialog').getByRole('textbox').first().fill('123456');

        const add = part.getByRole('button', { name: words.add });
        await expect(add).toBeVisible();
        await add.scrollIntoViewIfNeeded();
        await shot('4-given');

        await add.click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText(words.readers);
        await dialog.getByPlaceholder(words.search).fill('a');
        await expect(dialog.getByRole('button', { name: words.next })).toBeInViewport();
        await shot('5-people');
      });
    }
  }
});
