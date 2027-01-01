import { test, expect, type APIRequestContext, type Page } from '@playwright/test';
import { createAuthedApi } from './support/api';
import { DEFAULT_TENANT_NAME, SYSTEM_ADMIN } from './support/constants';
import { speak } from './support/phone';
import { adminStatePath, userStatePath } from './support/storage';

/**
 * WHIT-2180: reporting a problem from a page, signed in and from a public
 * form. What reached the server is read back from the server: the report, and
 * the picture's own pixels.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const SUFFIX = Date.now().toString(36);

interface Box {
  x: number;
  y: number;
  width: number;
  height: number;
}

/** What the picture on the server holds: its size, and how many colours each box has. */
async function picture(page: Page, number: number, boxes: Box[] = []) {
  return page.evaluate(
    async ({ url, boxes }) => {
      const answer = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      if (!answer.ok) throw new Error(`the picture: ${answer.status}`);
      const image = await createImageBitmap(await answer.blob());
      const canvas = new OffscreenCanvas(image.width, image.height);
      const pen = canvas.getContext('2d')!;
      pen.drawImage(image, 0, 0);
      const colours = boxes.map((box) => {
        const { data } = pen.getImageData(Math.round(box.x), Math.round(box.y), Math.round(box.width), Math.round(box.height));
        const seen = new Set<string>();
        for (let i = 0; i < data.length; i += 4) seen.add(`${data[i]},${data[i + 1]},${data[i + 2]}`);
        return [...seen];
      });
      return { width: image.width, height: image.height, colours };
    },
    { url: `/api/v1/problem-reports/${number}/picture`, boxes },
  );
}

/** Where two stored pictures differ, as one box around every pixel that does; null when they are the same. */
async function difference(page: Page, numbers: [number, number]): Promise<(Box & { most: number }) | null> {
  return page.evaluate(
    async (urls) => {
      const [one, two] = await Promise.all(
        urls.map(async (url) => {
          const image = await createImageBitmap(await (await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).blob());
          const pen = new OffscreenCanvas(image.width, image.height).getContext('2d')!;
          pen.drawImage(image, 0, 0);
          return pen.getImageData(0, 0, image.width, image.height);
        }),
      );
      if (one!.width !== two!.width || one!.height !== two!.height) throw new Error('the pictures are not the same size');
      let [left, top, right, bottom, most] = [Infinity, Infinity, -1, -1, 0];
      for (let i = 0; i < one!.data.length; i += 1) {
        const by = Math.abs(one!.data[i]! - two!.data[i]!);
        if (by === 0) continue;
        const at = Math.floor(i / 4);
        const x = at % one!.width;
        const y = Math.floor(at / one!.width);
        [left, top, right, bottom, most] = [Math.min(left, x), Math.min(top, y), Math.max(right, x), Math.max(bottom, y), Math.max(most, by)];
      }
      return right < 0 ? null : { x: left, y: top, width: right - left + 1, height: bottom - top + 1, most };
    },
    numbers.map((number) => `/api/v1/problem-reports/${number}/picture`),
  );
}

const inner = (box: Box, by = 3): Box => ({ x: box.x + by, y: box.y + by, width: box.width - 2 * by, height: box.height - 2 * by });

async function openReport(page: Page) {
  await page.getByTestId('report-problem').first().click();
  const dialog = page.getByTestId('report-dialog');
  await expect(dialog.getByTestId('report-preview')).toBeVisible();
  return dialog;
}

async function numberSent(page: Page): Promise<number> {
  const said = await page.getByTestId('report-sent').innerText();
  return Number(/P-(\d+)/.exec(said)![1]);
}

test.describe('signed in', () => {
  test.use({ storageState: userStatePath });

  test('a person reports a problem from the top bar, covers more, and sends exactly what is shown', async ({ page, browser }) => {
    test.setTimeout(90_000);
    await speak(page, 'en');
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    let posted = 0;
    page.on('request', (request) => {
      if (request.method() === 'POST' && request.url().includes('/problem-reports')) posted++;
    });

    const dialog = await openReport(page);
    await expect(dialog.getByLabel('What went wrong?')).toBeFocused();
    await dialog.getByLabel('What went wrong?').fill(`The list stays empty ${SUFFIX}`);
    await dialog.getByRole('button', { name: 'See everything' }).click();
    await expect(dialog.getByTestId('report-facts')).toContainText('Dashboard');
    await expect(dialog.getByTestId('report-steps')).toContainText('Opened: Dashboard');

    // One more cover, by keyboard only, over the middle of the page.
    await dialog.getByRole('button', { name: 'Hide more' }).click();
    await dialog.getByRole('button', { name: 'Add a cover' }).click();
    const cover = dialog.getByRole('button', { name: /^Cover 1\./ });
    await expect(cover).toBeFocused();
    await page.keyboard.press('Shift+ArrowDown');
    await page.keyboard.press('ArrowLeft');
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(dialog.getByRole('button', { name: 'Hide more' })).toBeFocused();
    await expect(dialog.getByLabel('What went wrong?')).toHaveValue(`The list stays empty ${SUFFIX}`);
    expect(posted, 'nothing goes before Send').toBe(0);

    await dialog.getByRole('button', { name: 'Send', exact: true }).click();
    const number = await numberSent(page);
    await page.getByRole('link', { name: 'See my report' }).click();
    await expect(page).toHaveURL(new RegExp(`/problem-reports/${number}$`));
    await expect(page.getByText(`The list stays empty ${SUFFIX}`)).toBeVisible();

    const team = await browser.newContext({ storageState: adminStatePath });
    const admin = await team.newPage();
    await admin.goto('/dashboard');
    const report = (await (await admin.request.get(`/api/v1/problem-reports/${number}`)).json()).data;
    expect(report.page).toBe('/dashboard');
    expect(report.steps).toContainEqual(expect.objectContaining({ kind: 'opened', label: '/dashboard' }));
    const size = page.viewportSize()!;
    // Where the cover was: 40% by 6%, in the middle, 8 further left and 8 taller.
    const covered = { x: size.width * 0.3 - 8, y: size.height * 0.47, width: size.width * 0.4, height: size.height * 0.06 };
    const sent = await picture(admin, number, [inner(covered, 4), { x: 0, y: 0, ...size }]);
    expect([sent.width, sent.height]).toEqual([size.width, size.height]);
    expect(sent.colours[0], 'nothing is left under the cover').toHaveLength(1);
    expect(sent.colours[1]!.length).toBeGreaterThan(20);

    expect((await page.request.delete(`/api/v1/me/problem-reports/${number}`, { headers: HEADERS })).ok()).toBe(true);
    await team.close();
  });

  test('could not be sent: the words and the picture stay, and it goes the second time', async ({ page }) => {
    await speak(page, 'en');
    await page.goto('/dashboard');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await page.route('**/api/v1/me/problem-reports', (route) => route.abort('internetdisconnected'), { times: 1 });
    const dialog = await openReport(page);
    await dialog.getByLabel('What went wrong?').fill('It broke.');
    await dialog.getByRole('button', { name: 'Send', exact: true }).click();
    await expect(dialog.getByRole('alert')).toContainText('there is no internet connection');
    await expect(dialog.getByLabel('What went wrong?')).toHaveValue('It broke.');
    await expect(dialog.getByTestId('report-preview')).toBeVisible();
    await dialog.getByRole('button', { name: 'Try again' }).click();
    const number = await numberSent(page);
    await page.getByRole('button', { name: 'Back to what I was doing' }).click();
    await expect(page.getByTestId('report-problem')).toBeFocused();
    await page.request.delete(`/api/v1/me/problem-reports/${number}`, { headers: HEADERS });
  });
});

test.describe('from a public form', () => {
  let api: APIRequestContext;
  let platform: APIRequestContext;
  let withoutCheck = false;
  let formId = 0;
  let slug = '';
  const BOT_CHECK = '/api/v1/settings/public-forms/bot-check';

  test.beforeAll(async ({ baseURL }) => {
    api = await createAuthedApi(baseURL!);
    // This test server has no bot check, and takes public reports only when it is told that none is needed.
    platform = await createAuthedApi(baseURL!, SYSTEM_ADMIN);
    withoutCheck = (await (await platform.get(BOT_CHECK)).json()).data.allow_without_bot_check;
    expect((await platform.put(BOT_CHECK, { data: { allow_without_bot_check: true } })).ok()).toBe(true);
    const made = async (path: string, data?: unknown) => {
      const response = await api.post(path, data === undefined ? {} : { data });
      expect(response.ok(), `${path}: ${response.status()} ${await response.text()}`).toBe(true);
      return (await response.json()).data as Record<string, unknown>;
    };
    formId = (await made('/api/v1/forms', { form_key: `report_${SUFFIX}`, name: { en: 'Supplier application', ar: 'طلب مورّد' } })).id as number;
    await made(`/api/v1/forms/${formId}/fields`, { field_key: 'title', field_type: 'text', required: true, label: { en: 'Name of the business', ar: 'اسم النشاط' } });
    await made(`/api/v1/forms/${formId}/publish`);
    slug = (await made(`/api/v1/forms/${formId}/public-link`, {})).public_slug as string;
  });
  test.afterAll(async () => {
    await platform.put(BOT_CHECK, { data: { allow_without_bot_check: withoutCheck } });
    await platform.dispose();
    await api.delete(`/api/v1/forms/${formId}/public-link`);
    await api.post(`/api/v1/forms/${formId}/archive`);
    await api.dispose();
  });

  test('the picture that is sent is the same whatever was typed', async ({ browser, page: admin }) => {
    test.setTimeout(120_000);
    await admin.goto('/dashboard');
    const typed = ['Example Dairy', 'WWWWWW 4120 WWWWWW'];
    const pictures = [];
    const numbers: number[] = [];
    for (const text of typed) {
      const context = await browser.newContext({ storageState: { cookies: [], origins: [] }, reducedMotion: 'reduce' });
      const page = await context.newPage();
      await page.goto(`/f/${slug}`);
      const box = page.getByRole('textbox', { name: /Name of the business/ });
      await box.fill(text);
      await box.blur();
      await expect(page.getByTestId('report-problem')).toBeVisible();
      // The card's edge grows in as the page opens: both pictures are of a page at rest.
      await expect.poll(() => page.evaluate(() => document.getAnimations().length)).toBe(0);
      const where = (await box.boundingBox())!;
      const button = (await page.getByTestId('report-problem').boundingBox())!;

      const dialog = await openReport(page);
      // The form's own workspace, on an address whose name is the installation's.
      await expect(dialog).toContainText(`Goes to the people who run ${DEFAULT_TENANT_NAME}.`);
      await dialog.getByLabel('What went wrong?').fill('I cannot go on.');
      await dialog.getByLabel('Your email, for the answer').fill('orders@example-dairy.com');
      await dialog.getByRole('button', { name: 'Send', exact: true }).click();
      await expect(page.getByTestId('report-sent')).toContainText('orders@example-dairy.com');
      await expect(page.getByTestId('report-sent')).toContainText(`The people who run ${DEFAULT_TENANT_NAME} have it now.`);
      const number = await numberSent(page);
      numbers.push(number);

      const report = (await (await admin.request.get(`/api/v1/problem-reports/${number}`)).json()).data;
      expect(report.page).toBe('/f/[slug]');
      expect(report.reporter).toMatchObject({ kind: 'visitor', email: 'orders@example-dairy.com' });
      expect(JSON.stringify({ ...report, reporter: null })).not.toMatch(new RegExp(`${slug}|${text}`));
      pictures.push(await picture(admin, number, [inner(where, 6), button]));
      await context.close();
    }
    const [first] = pictures;
    expect(first!.colours[0], 'the box that was typed in is one block').toHaveLength(1);
    expect(first!.colours[1]!.length, 'Whity’s own button is there to read').toBeGreaterThan(4);
    expect(await difference(admin, [numbers[0]!, numbers[1]!]), 'not one pixel tells what was typed').toBeNull();
  });

  test('a page that belongs to no workspace has no button', async ({ browser }) => {
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const page = await context.newPage();
    await page.goto('/login');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByTestId('report-problem')).toHaveCount(0);
    await context.close();
  });
});
