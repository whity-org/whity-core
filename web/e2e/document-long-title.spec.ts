import { test, expect, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, cutOff, speak, type Language } from './support/phone';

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
  },
  ar: {
    field: 'عنوان المستند',
    before: 'ساعات عمل Example Bakery',
    sentence: 'ساعات عمل Example Bakery في أسبوع رأس السنة، لكل فرع ولكل يوم، مع أيام العطل الرسمية وساعات التوصيل. ',
    body: 'نفتح في الثامنة صباحًا.',
    typed: ' ونفتح يوم الجمعة في الثانية ظهرًا.',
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
          expect(await cutOff(page)).toEqual([]);
        } finally {
          await page.request.delete(`/api/v1/document-sources/${id}`, { headers: HEADERS });
        }
      });
    }
  });
}
