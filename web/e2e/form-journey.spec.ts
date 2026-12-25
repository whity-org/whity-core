import type { APIRequestContext, Browser, BrowserContext, Page } from '@playwright/test';
import { createAuthedApi, ensureUser, findRoleIdByName } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { PHONE, expectNothingSideways, speak, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-1873 to WHIT-1875 against the real server: somebody attaches the files for
 * several questions together, sends the form, and reads who has it and what comes
 * next; and an admin turns the daily email on and off again. The email itself is
 * proven by the server's own tests.
 */

const SUFFIX = Date.now().toString(36);
const LINA: Credentials = { email: `lina-${SUFFIX}@example.com`, password: `Orbit-${SUFFIX}-walk-8` };
const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const MINE = '/admin/x/my-form-submissions';
const SWITCH = 'Email people once a day about what waits for them';

const pdf = (name: string) => ({ name, mimeType: 'application/pdf', buffer: Buffer.from(`%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n% ${name}\n`) });

async function made(response: Awaited<ReturnType<APIRequestContext['post']>>): Promise<Record<string, unknown>> {
  expect(response.ok(), `${response.url()}: ${response.status()} ${await response.text()}`).toBe(true);
  return ((await response.json()) as { data: Record<string, unknown> }).data;
}

async function lina(browser: Browser, baseURL: string, language: Language, phone: boolean): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, ...(phone ? PHONE : {}) });
  const page = await context.newPage();
  expect((await page.request.post('/api/v1/login', { data: LINA, headers: HEADERS })).status()).toBe(200);
  expect((await speak(page, language)).ok()).toBe(true);
  return { context, page };
}

test.describe('a form with files, from filling in to waiting', () => {
  test.describe.configure({ mode: 'serial' });
  let formId = 0;
  let routeId = 0;

  test.beforeAll(async ({ baseURL }) => {
    const api = await createAuthedApi(baseURL!);
    await ensureUser(api, { ...LINA, role: 'user' });
    const role = await findRoleIdByName(api, 'admin');
    routeId = (await made(await api.post('/api/v1/document-route-templates', { data: { name: `Grant review ${SUFFIX}` } }))).id as number;
    await made(
      await api.put(`/api/v1/document-route-templates/${routeId}/graph`, {
        data: {
          steps: [
            { position: 1, rule_kind: 'role', rule_config: { role_id: role }, label: 'Coordination' },
            { position: 2, rule_kind: 'role', rule_config: { role_id: role }, label: 'Final decision', decision: true },
          ],
          edges: [],
        },
      })
    );
    formId = (await made(await api.post('/api/v1/forms', { data: { form_key: `journey_${SUFFIX}`, name: { en: 'Grant with files', ar: 'منحة مع ملفات' }, route_template_id: routeId } }))).id as number;
    for (const [key, en, ar] of [['budget', 'The budget', 'الميزانية'], ['plan', 'The research plan', 'خطة البحث'], ['room', 'A picture of the room', 'صورة القاعة']]) {
      await made(await api.post(`/api/v1/forms/${formId}/fields`, { data: { field_key: key, field_type: 'file', required: true, label: { en, ar } } }));
    }
    await made(await api.post(`/api/v1/forms/${formId}/publish`));
    await made(await api.post(`/api/v1/forms/${formId}/member-access`));
    await api.dispose();
  });

  test.afterAll(async ({ baseURL }) => {
    const api = await createAuthedApi(baseURL!);
    await api.post(`/api/v1/forms/${formId}/archive`);
    await api.dispose();
  });

  test('the files go to their questions together, and one stays out until somebody says where it goes @pictures', async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(90_000);
    const { context, page } = await lina(browser, baseURL!, 'en', true);
    await page.goto(`/forms/${formId}`);
    const together = page.getByTestId('files-at-once');
    await expect(together).toBeVisible();
    await page.getByTestId('files-at-once-input').setInputFiles([pdf('budget 2027.pdf'), pdf('research plan.pdf'), pdf('scan 04.pdf')]);
    await expect(together.getByLabel('Question for budget 2027.pdf')).toContainText('The budget');
    await expect(together.getByLabel('Question for research plan.pdf')).toContainText('The research plan');
    await expect(together.getByLabel('Question for scan 04.pdf')).toContainText('Choose a question');
    await expectNothingSideways(page);
    if (PICTURES) {
      await together.scrollIntoViewIfNeeded();
      await picture(page, testInfo, 'form-files-en-phone');
    }

    await together.getByRole('button', { name: 'Attach to these questions (2)' }).click();
    await expect(together.getByRole('status')).toContainText('Files attached: 2');
    await together.getByLabel('Question for scan 04.pdf').click();
    // An answered question is not offered again.
    await expect(page.getByRole('option', { name: 'The budget' })).toHaveCount(0);
    await page.getByRole('option', { name: 'A picture of the room' }).click();
    await together.getByRole('button', { name: 'Attach to these questions (1)' }).click();
    await expect(together.getByRole('status')).toContainText('Files attached: 1');

    // WHIT-1941: after coming back, each question names its file and the browser's own
    // "no file chosen" box is out of sight.
    await expect(page.getByTestId('field-room-attached')).toContainText('scan 04.pdf');
    await page.waitForResponse((r) => r.url().endsWith(`/me/forms/${formId}/draft`) && r.request().method() === 'PUT' && r.ok());
    await page.reload();
    for (const [key, name] of [['budget', 'budget 2027.pdf'], ['plan', 'research plan.pdf'], ['room', 'scan 04.pdf']]) {
      await expect(page.getByTestId(`field-${key}-attached`)).toContainText(name);
      await expect(page.locator(`#field-${key}`)).toHaveClass('sr-only');
    }
    await expect(page.getByRole('button', { name: 'Attach another instead' })).toHaveCount(3);
    await expectNothingSideways(page);
    if (PICTURES) {
      await page.getByTestId('field-budget-attached').scrollIntoViewIfNeeded();
      await picture(page, testInfo, 'form-attached-en-phone');
    }

    const sent = page.waitForResponse((r) => r.url().endsWith(`/me/forms/${formId}/submissions`) && r.request().method() === 'POST');
    await page.locator('main form button[type="submit"]').click();
    expect((await sent).status()).toBe(201);
    await context.close();
  });

  for (const [language, phone] of [['en', false], ['en', true], ['ar', false], ['ar', true]] as const) {
    test(`the status page says who has it, since when and what comes next, ${language} ${phone ? 'phone' : 'computer'} @pictures`, async ({ browser, baseURL }, testInfo) => {
      const { context, page } = await lina(browser, baseURL!, language, phone);
      const mine = (await (await page.request.get(`/api/v1/me/form-submissions?form_id=${formId}&limit=1`)).json()) as { data: { id: number }[] };
      expect(mine.data.length, 'the form was sent').toBe(1);
      await page.goto(MINE);
      await page.locator('main').first().getByText(language === 'ar' ? 'منحة مع ملفات' : 'Grant with files').first().click();
      const now = page.getByTestId('progress-now');
      await expect(now).toContainText('Coordination');
      await expect(now).toContainText('Final decision');
      await expect(now).toContainText(/20\d\d|٢٠/);
      if (language === 'en') await expect(now).toContainText(/With Coordination since .+Next: Final decision.*Nothing is needed from you now/);
      else await expect(now).not.toContainText(/With|Next|Nothing/);
      await expectNothingSideways(page);
      if (PICTURES) await picture(page, testInfo, `form-status-${language}-${phone ? 'phone' : 'computer'}`);
      await context.close();
    });
  }
});

test('the daily email is off until an admin turns it on, and can be turned off again @pictures', async ({ page, adminApi }, testInfo) => {
  const reset = () => adminApi.patch('/api/v1/settings', { data: { settings: { 'documents.waiting_email': '' } } });
  await reset();
  try {
    await page.goto('/admin/settings');
    const control = page.getByRole('switch', { name: SWITCH }).or(page.getByRole('checkbox', { name: SWITCH }));
    await expect(control).not.toBeChecked();
    if (PICTURES) {
      await control.scrollIntoViewIfNeeded();
      await picture(page, testInfo, 'form-daily-email-setting');
    }
    for (const on of [true, false]) {
      const saved = page.waitForResponse((r) => /\/api\/v1\/settings$/.test(new URL(r.url()).pathname) && r.request().method() === 'PATCH' && r.ok());
      await control.click();
      const save = page.getByRole('button', { name: /^Save/ }).first();
      if (await save.isVisible().catch(() => false)) await save.click();
      await saved;
      await page.reload();
      await expect(control).toBeChecked({ checked: on });
    }
  } finally {
    await reset();
  }
});
