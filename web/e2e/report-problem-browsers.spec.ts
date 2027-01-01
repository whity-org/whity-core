import { test, expect, type APIRequestContext, type Page } from '@playwright/test';
import { createAuthedApi } from './support/api';

/**
 * WHIT-2180: the picture of the page in the engines of Safari and Firefox.
 * Each draws it, with what was typed gone from it, or says plainly that it
 * can't. Never an error, and never readable private text.
 */
const SUFFIX = Date.now().toString(36);
let api: APIRequestContext;
let formId = 0;
let slug = '';

test.beforeAll(async ({ baseURL }) => {
  api = await createAuthedApi(baseURL!);
  const made = async (path: string, data?: unknown) => {
    const response = await api.post(path, data === undefined ? {} : { data });
    expect(response.ok(), `${path}: ${response.status()} ${await response.text()}`).toBe(true);
    return (await response.json()).data as Record<string, unknown>;
  };
  formId = (await made('/api/v1/forms', { form_key: `browsers_${SUFFIX}`, name: { en: 'Supplier application', ar: 'طلب مورّد' } })).id as number;
  await made(`/api/v1/forms/${formId}/fields`, { field_key: 'title', field_type: 'text', required: true, label: { en: 'Name of the business', ar: 'اسم النشاط' } });
  await made(`/api/v1/forms/${formId}/publish`);
  slug = (await made(`/api/v1/forms/${formId}/public-link`, {})).public_slug as string;
});
test.afterAll(async () => {
  await api.delete(`/api/v1/forms/${formId}/public-link`);
  await api.post(`/api/v1/forms/${formId}/archive`);
  await api.dispose();
});

/** The picture in the dialog: how many colours are left where the text was typed and on the whole, and a sum of its pixels. */
async function drawn(page: Page, text: string) {
  await page.goto(`/f/${slug}`);
  const box = page.getByRole('textbox', { name: /Name of the business/ });
  await box.fill(text);
  await box.blur();
  await expect(page.getByTestId('report-problem')).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.getAnimations().length)).toBe(0);
  const typed = (await box.boundingBox())!;
  await page.getByTestId('report-problem').click();
  const dialog = page.getByTestId('report-dialog');
  await expect(dialog.getByTestId('report-preview').or(dialog.getByText('could not take a picture'))).toBeVisible();
  if ((await dialog.getByTestId('report-preview').count()) === 0) return null;
  return dialog.getByTestId('report-preview').evaluate(async (canvas, typed) => {
    const { width, height } = canvas as HTMLCanvasElement;
    const by = width / window.innerWidth;
    const { data } = (canvas as HTMLCanvasElement).getContext('2d')!.getImageData(0, 0, width, height);
    const colours = (x0: number, y0: number, x1: number, y1: number) => {
      const seen = new Set<number>();
      for (let y = Math.ceil(y0 * by); y < y1 * by; y++) for (let x = Math.ceil(x0 * by); x < x1 * by; x++) seen.add(((data[(y * width + x) * 4]! << 16) | (data[(y * width + x) * 4 + 1]! << 8) | data[(y * width + x) * 4 + 2]!) >>> 0);
      return seen.size;
    };
    let sum = 0;
    for (const value of data) sum = (sum * 31 + value) | 0;
    return { width, height, sum, whereTyped: colours(typed.x + 6, typed.y + 6, typed.x + typed.width - 6, typed.y + typed.height - 6), all: colours(0, 0, window.innerWidth, window.innerHeight) };
  }, typed);
}

test('the picture is covered, or the page says that it could not take one', async ({ browser }) => {
  test.setTimeout(120_000);
  const pictures = [];
  for (const text of ['Example Dairy', 'WWWWWW 4120 WWWWWW']) {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] }, reducedMotion: 'reduce' });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    pictures.push(await drawn(page, text));
    expect(errors).toEqual([]);
    await context.close();
  }
  const [one, two] = pictures;
  expect(two === null).toBe(one === null);
  if (one === null) return;
  expect(one!.whereTyped, 'the box that was typed in is one block').toBe(1);
  expect(one!.all, 'the page is there to see').toBeGreaterThan(20);
  expect(two, 'not one pixel tells what was typed').toEqual(one);
});
