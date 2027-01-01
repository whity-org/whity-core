import { test, expect, type Browser, type Page } from '@playwright/test';
import { speak } from './support/phone';
import { systemStatePath, userStatePath } from './support/storage';

/**
 * WHIT-2180: a person reports a problem, an administrator of the workspace
 * answers and passes it on, and the person reads the answer and writes back.
 * The reports are real: they are sent, answered and deleted on the server.
 */

const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const host = () => new URL(test.info().project.use.baseURL ?? 'http://localhost:3000').host;

async function as<T>(browser: Browser, storageState: string, what: (page: Page) => Promise<T>): Promise<T> {
  const context = await browser.newContext({ storageState });
  try {
    return await what(await context.newPage());
  } finally {
    await context.close();
  }
}

/** Every entry of the menu. Opening one group closes the last, so they are read one by one. */
async function menu(page: Page): Promise<string[]> {
  await expect(page.getByRole('link', { name: 'Dashboard' }).first()).toBeVisible();
  const toggles = page.locator('[data-slot="app-sidebar-group-toggle"]');
  const found = new Set<string>();
  const read = async () => {
    for (const name of await page.getByRole('navigation', { name: 'Main' }).getByRole('link').allInnerTexts()) found.add(name.trim());
  };
  await read();
  for (let i = 0; i < (await toggles.count()); i++) {
    const toggle = toggles.nth(i);
    if ((await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await read();
  }
  return [...found];
}

/** Reported through the same door as the screens, with a small real picture. */
async function report(page: Page, words: string, withPicture: boolean): Promise<number> {
  await page.goto('/dashboard');
  const png = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = 390;
    canvas.height = 200;
    const pen = canvas.getContext('2d')!;
    pen.fillStyle = '#cccccc';
    pen.fillRect(0, 0, 390, 200);
    return canvas.toDataURL('image/png').split(',')[1]!;
  });
  const facts = {
    words,
    page: '/sales/orders/[id]',
    steps: [
      { at: '2026-12-30T07:58:00Z', kind: 'opened', label: '/sales/orders' },
      { at: '2026-12-30T07:59:00Z', kind: 'pressed', label: 'common:problemReport.status.new', count: 3 },
      { at: '2026-12-30T07:59:30Z', kind: 'failed', status: 500, reference: '7f3a-91c2' },
    ],
    language: 'en',
    screen: { width: 1280, height: 720 },
  };
  const sent = await page.request.post('/api/v1/me/problem-reports', {
    headers: HEADERS,
    multipart: {
      report: JSON.stringify(facts),
      ...(withPicture ? { picture: { name: 'page.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64') } } : {}),
    },
  });
  expect(sent.status(), await sent.text()).toBe(201);
  return (await sent.json()).data.number as number;
}

for (const withPicture of [true, false]) {
  test(`a report is answered, passed on ${withPicture ? 'with' : 'without'} its picture, and written back to`, async ({ page, browser }) => {
    test.setTimeout(120_000);
    const words = `The code never works and I cannot open the form (${withPicture ? 'one' : 'two'} ${Date.now()}).`;
    const number = await as(browser, userStatePath, (member) => report(member, words, true));
    await speak(page, 'en');

    // The list, from the menu, which says how many are new.
    await page.goto('/dashboard');
    const group = page.locator('[data-slot="app-sidebar-group-toggle"][data-group-id="platform"]');
    await expect(group).toBeVisible();
    if ((await group.getAttribute('aria-expanded')) === 'false') await group.click();
    const entry = page.getByRole('link', { name: /^Problem reports/ });
    await expect(entry).toContainText(/\d/);
    await entry.click();
    await page.getByText(words).click();
    await expect(page).toHaveURL(new RegExp(`/admin/problem-reports/${number}$`));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(`Report P-${number}`);
    await expect(page.getByTestId('report-steps')).toContainText('This failed on Whity’s side · error 500 · 7f3a-91c2');
    await expect.poll(() => page.getByTestId('report-picture').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBe(390);

    await page.getByLabel('Answer', { exact: true }).fill('Use the code in the newest email.');
    await page.getByRole('button', { name: 'Send answer' }).click();
    await expect(page.getByText('Use the code in the newest email.')).toBeVisible();
    await page.getByRole('radio', { name: 'Being looked at' }).click();
    await expect(page.getByRole('radio', { name: 'Being looked at' })).toBeChecked();

    // Nobody who runs the installation has seen it until it is passed on.
    const passedOn = () => as(browser, systemStatePath, async (operator) => {
      const list = await operator.request.get('/api/v1/passed-on-problem-reports');
      expect(list.ok()).toBe(true);
      return ((await list.json()).data as { id: number; words: string; picture: boolean }[]).find((each) => each.words === words);
    });
    expect(await passedOn()).toBeUndefined();

    await page.getByRole('button', { name: `Send it to the people who run ${host()}` }).click();
    const dialog = page.getByRole('dialog');
    const goes = dialog.getByTestId('pass-on-preview');
    await expect(goes).toContainText(words);
    await expect(goes.getByTestId('report-picture')).toBeVisible();
    await expect(goes).not.toContainText('Use the code in the newest email.');
    if (!withPicture) {
      await dialog.getByRole('checkbox', { name: 'Send the picture too' }).click();
      await expect(goes.getByTestId('report-picture')).toHaveCount(0);
    }
    expect(await passedOn(), 'looking at what goes sends nothing').toBeUndefined();
    await dialog.getByRole('button', { name: 'Send it', exact: true }).click();
    await expect(page.getByTestId('passed-on-by')).toContainText(withPicture ? 'with the picture' : 'without a picture');

    const there = await passedOn();
    expect(there?.picture).toBe(withPicture);
    await as(browser, systemStatePath, async (operator) => {
      await operator.goto(`/admin/passed-on-problem-reports/${there!.id}`);
      await expect(operator.getByText(words)).toBeVisible();
      await expect(operator.getByText('Use the code in the newest email.')).toHaveCount(0);
      await expect(operator.getByTestId('report-picture')).toHaveCount(withPicture ? 1 : 0);
      await operator.goto('/admin/passed-on-problem-reports');
      await expect(operator.getByText(words)).toBeVisible();
    });

    // The person reads the answer, writes back, says it works, and deletes it.
    await as(browser, userStatePath, async (member) => {
      await member.goto(`/problem-reports/${number}`);
      await expect(member.getByText('Use the code in the newest email.')).toBeVisible();
      await expect(member.getByTestId('own-passed-on')).toContainText(`Passed on to the people who run ${host()}`);
      await member.getByLabel('Write back').fill('It still says no.');
      await member.getByRole('button', { name: 'Send', exact: true }).click();
      await expect(member.getByText('It still says no.')).toBeVisible();
      await expect(member.getByLabel('Write back')).toHaveValue('');
      await page.reload();
      await expect(page.getByText('It still says no.')).toBeVisible();

      await member.getByRole('button', { name: 'It works now' }).click();
      await expect(member.getByText('Closed', { exact: true })).toBeVisible();
      await member.getByRole('button', { name: 'Delete it' }).click();
      await member.getByRole('button', { name: 'Delete report' }).click();
      await expect(member).toHaveURL(/\/dashboard$/);
    });
    await page.reload();
    await expect(page.getByText('This report is no longer here')).toBeVisible();
  });
}

test('somebody without the permission has no menu entry and no page', async ({ browser }) => {
  await as(browser, userStatePath, async (member) => {
    await member.goto('/dashboard');
    expect((await menu(member)).filter((name) => /Problem reports|Passed-on reports/.test(name))).toEqual([]);
    await member.goto('/admin/problem-reports');
    await expect(member.getByText('You don’t have access to problem reports')).toBeVisible();
    await member.goto('/admin/passed-on-problem-reports');
    await expect(member.getByText(/You don’t have access/)).toBeVisible();
  });
});

test('an administrator of a workspace can’t open what others passed on', async ({ page }) => {
  await page.goto('/admin/passed-on-problem-reports');
  await expect(page.getByText(/You don’t have access/)).toBeVisible();
  await page.goto('/dashboard');
  const entries = await menu(page);
  expect(entries.some((name) => name.startsWith('Problem reports'))).toBe(true);
  expect(entries.some((name) => name.startsWith('Passed-on reports'))).toBe(false);
});
