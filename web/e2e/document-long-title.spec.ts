import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, speak, type Language } from './support/phone';

/**
 * WHIT-2315: a title longer than the server keeps never stops the rest of the
 * document from saving. The document is real: it is made, saved and deleted on the
 * server. Runs on every pull request, and takes pictures when they are asked for.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const W = {
  en: {
    field: 'Document title',
    before: 'Opening hours of Example Bakery',
    sentence: 'Opening hours of Example Bakery for the week of the new year, with every branch, every day and every holiday. ',
    body: 'We open at eight.',
    typed: ' On Friday we open at two.',
    offline: ' Closed on Monday.',
    why: 'Too long, so this isn’t saved yet. The most is 255 characters.',
    over: (n: number) => `Characters to remove: ${n}.`,
    saved: /^Saved \d\d:\d\d, but not the title$/,
    savedAll: /^Saved \d\d:\d\d$/,
    back: 'Back',
    leave: 'Leave without saving?',
    stay: 'Keep editing',
  },
  ar: {
    field: 'عنوان المستند',
    before: 'ساعات عمل Example Bakery',
    sentence: 'ساعات عمل Example Bakery في أسبوع رأس السنة، لكل فرع ولكل يوم، مع أيام العطل الرسمية وساعات التوصيل. ',
    body: 'نفتح في الثامنة صباحًا.',
    typed: ' ونفتح يوم الجمعة في الثانية ظهرًا.',
    offline: ' ونغلق يوم الاثنين.',
    why: 'النص أطول من اللازم، ولذلك لم يُحفظ بعد. الحد الأقصى 255 حرفًا.',
    over: (n: number) => (n % 100 >= 11 ? `احذف ${n} حرفًا.` : n === 1 ? 'احذف حرفًا واحدًا.' : `احذف ${n} ${n % 100 >= 3 ? 'أحرف' : 'حرف'}.`),
    saved: /^حُفظ \d\d:\d\d ما عدا العنوان$/,
    savedAll: /^حُفظ \d\d:\d\d$/,
    back: 'رجوع',
    leave: 'المغادرة دون حفظ؟',
    stay: 'متابعة التعديل',
  },
};
const SCREENS = {
  phone: { ...PHONE, viewport: { width: 390, height: 844 }, deviceScaleFactor: 2 },
  computer: { viewport: { width: 1280, height: 860 } },
};

type Stored = { title: string; blocks: unknown };

async function stored(page: Page, id: number): Promise<Stored> {
  const response = await page.request.get(`/api/v1/document-sources/${id}`);
  expect(response.ok()).toBe(true);
  return (await response.json()).data as Stored;
}

for (const [screen, use] of Object.entries(SCREENS)) {
  test.describe(`A title that is too long, on a ${screen} @pictures`, () => {
    test.use(use);
    test.afterEach(async ({ page }) => {
      await speak(page, 'en');
    });

    for (const language of ['en', 'ar'] as Language[]) {
      test(`the rest of the document still saves, ${language}`, async ({ page }, testInfo) => {
        test.setTimeout(90_000);
        const w = W[language];
        const long = w.sentence.repeat(3).trim();
        expect([...long].length).toBeGreaterThan(255);
        await speak(page, language);
        const made = await page.request.post('/api/v1/document-sources', {
          headers: HEADERS,
          data: { kind: 'note', title: w.before, lang: language, blocks: [{ id: 'b1', type: 'paragraph', content: [{ type: 'text', text: w.body }] }] },
        });
        expect(made.status()).toBe(201);
        const id = (await made.json()).data.id as number;
        try {
          await page.goto(`/admin/document-sources/${id}`);
          const title = page.getByRole('textbox', { name: w.field, exact: true });
          await expect(title).toHaveValue(w.before);
          await title.fill(long);
          // Typing has paused, so the editor has tried to save the title.
          await page.waitForTimeout(1500);

          await page.locator('[contenteditable="true"]').getByText(w.body).click();
          await page.keyboard.press('End');
          await page.keyboard.type(w.typed);
          try {
            await expect.poll(async () => JSON.stringify((await stored(page, id)).blocks), { message: 'the body is saved' }).toContain(w.typed.trim());
          } finally {
            if (PICTURES) await picture(page, testInfo, `long-title-${screen}-${language}`);
          }

          // Nothing typed is cut, and the title kept is the last good one.
          await expect(title).toHaveValue(long);
          expect((await stored(page, id)).title).toBe(w.before);

          // The title says what is wrong, also to a screen reader, and nothing claims that all is saved.
          const over = [...long].length - 255;
          await expect(title).toHaveAttribute('aria-invalid', 'true');
          await expect(title).toHaveAccessibleDescription(`${w.why} ${w.over(over)}`);
          await expect(page.locator('[data-slot="text-limit"]')).toBeInViewport({ ratio: 1 });
          await expect(page.getByRole('status').filter({ hasText: w.saved })).toBeVisible();

          // Leaving warns: closing the page, and Back.
          const warns = () => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
          expect(await warns()).toBe(true);
          await page.getByRole('button', { name: w.back, exact: true }).click();
          await expect(page.getByRole('alertdialog')).toContainText(w.leave);
          await page.getByRole('button', { name: w.stay, exact: true }).click();
          await expect(title).toHaveValue(long);

          // The connection goes and comes back: the body follows, and the title is still there.
          await page.context().setOffline(true);
          await page.locator('[contenteditable="true"]').getByText(w.body).click();
          await page.keyboard.press('End');
          await page.keyboard.type(w.offline);
          await page.waitForTimeout(1500);
          await page.context().setOffline(false);
          await expect.poll(async () => JSON.stringify((await stored(page, id)).blocks), { message: 'the body is saved after the connection comes back', timeout: 20_000 }).toContain(w.offline.trim());
          await expect(title).toHaveValue(long);

          // Undo in the body takes back the body only; undo in the title, what was typed there.
          await page.keyboard.press('Control+z');
          await expect(page.locator('[contenteditable="true"]')).not.toContainText(w.offline.trim());
          await expect(title).toHaveValue(long);
          await title.press('End');
          await page.keyboard.insertText('!!');
          await expect(title).toHaveValue(`${long}!!`);
          await page.keyboard.press('Control+z');
          await expect(title).toHaveValue(long);

          // One character over, with an emoji that is one character for the server and two for JavaScript.
          const fits = `${[...long].slice(0, 254).join('')}🎉`;
          await title.fill(`${fits}!`);
          await expect(title).toHaveAccessibleDescription(`${w.why} ${w.over(1)}`);
          // At the limit it saves by itself.
          await title.fill(fits);
          await expect(title).not.toHaveAttribute('aria-invalid');
          await expect.poll(async () => (await stored(page, id)).title, { message: 'the title is saved once it fits' }).toBe(fits);
          await expect(page.getByRole('status').filter({ hasText: w.savedAll })).toBeVisible();
          expect(await warns()).toBe(false);
        } finally {
          await page.request.delete(`/api/v1/document-sources/${id}`, { headers: HEADERS });
        }
      });
    }
  });
}
