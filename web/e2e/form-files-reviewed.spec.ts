import { createHash } from 'node:crypto';
import type { APIRequestContext, BrowserContextOptions, Page, TestInfo } from '@playwright/test';
import { createAuthedApi, ensureUser, findRoleIdByName } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { box, made, pdf, rows, sentBack, signedIn, type Made } from './support/form-files';
import { PHONE, expectNothingSideways, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-2337: an application comes back with one file replaced, one added, one taken out
 * and one kept. Whoever sent it back sees which is which and opens the earlier ones.
 * Example Bakery's invented papers.
 */
test.describe.configure({ mode: 'serial' });

const SUFFIX = Date.now().toString(36);
const person = (name: string): Credentials => ({ email: `${name}-${SUFFIX}@example.com`, password: `Harbour-${name}-${SUFFIX}-4` });
const [RANA, SAMI, DINA] = [person('rana'), person('sami'), person('dina')];

const WORDS = {
  en: { changed: 'What changed since you sent it back', counts: '1 new, 1 replaced, 1 removed, 1 unchanged', tags: ['Replaced', 'Unchanged', 'New', 'Removed'], open: 'Open file', earlier: 'Open earlier file', under: 'Earlier file', replace: 'Replace', stays: 'The earlier file stays with what you sent before. Reviewers can still open it.' },
  ar: { changed: 'ما الذي تغيّر بعد إعادته للتعديل', counts: 'ملف جديد، وملف مستبدل، وملف أُزيل، وملف لم يتغيّر', tags: ['مستبدل', 'كما هو', 'جديد', 'أُزيل'], open: 'فتح الملف', earlier: 'فتح الملف السابق', under: 'الملف السابق', replace: 'استبدال', stays: 'يبقى الملف السابق مع ما أرسلته من قبل، ويمكن للمراجعين فتحه.' },
} as const;

const FIRST = { certificate: pdf('Certificate.pdf', 620), training: pdf('Training.pdf', 90), letter: pdf('Bank letter 2024.pdf', 210) };
const BETTER = pdf('Certificate new scan of both sides for the food safety course in Springfield 2026.pdf', 1400);
const ADDED = pdf('Bank letter 2026.pdf', 240);

let api: APIRequestContext;
let rana: APIRequestContext;
let formId = 0;
let submission = 0;
let unsent = 0;

test.beforeAll(async ({ baseURL }) => {
  api = await createAuthedApi(baseURL!);
  await ensureUser(api, { ...RANA, role: 'admin' });
  rana = await createAuthedApi(baseURL!, RANA);
  const role = await findRoleIdByName(api, 'admin');
  const route = (await made(await api.post('/api/v1/document-route-templates', { data: { name: `Supplier papers ${SUFFIX}` } }))).id as number;
  const step = { rule_kind: 'role', rule_config: { role_id: role } };
  await made(
    await api.put(`/api/v1/document-route-templates/${route}/graph`, {
      data: { steps: [{ ...step, position: 1, label: 'Review', first_act_closes: true }, { ...step, position: 2, label: 'Decision', decision: true }], edges: [] },
    })
  );
  await made(await api.patch(`/api/v1/document-route-templates/${route}`, { data: { guided_review: true } }));
  formId = (await made(await api.post('/api/v1/forms', { data: { form_key: `reviewed_${SUFFIX}`, name: { en: 'Supplier application', ar: 'طلب مورّد' }, route_template_id: route } }))).id as number;
  await made(await api.post(`/api/v1/forms/${formId}/fields`, { data: { field_key: 'papers', field_type: 'file', is_required: true, label: { en: 'Certificates and papers', ar: 'الشهادات والوثائق' }, validation: { maxFiles: 5 } } }));
  await made(await api.post(`/api/v1/forms/${formId}/publish`));
  await made(await api.post(`/api/v1/forms/${formId}/member-access`));
});
test.afterAll(async () => {
  await api.post(`/api/v1/forms/${formId}/archive`);
  await rana.dispose();
  await api.dispose();
});

const device = (phone: boolean, height = phone ? 844 : 900): BrowserContextOptions => (phone ? { ...PHONE, viewport: { width: 390, height }, deviceScaleFactor: 2 } : { viewport: { width: 1280, height } });
const list = (page: Page) => page.locator('[data-slot="changed-files"]').first();
const sha = (bytes: Buffer) => createHash('sha256').update(bytes).digest('hex');

async function replace(page: Page, name: string, by: Made, word: string) {
  const chooser = page.waitForEvent('filechooser');
  await page.getByRole('button', { name: `${word} ${name}` }).click();
  await (await chooser).setFiles(by);
  await expect(rows(page, 'papers', 'attached').first()).toContainText(by.name);
}

test('one is replaced, one added, one taken out, one stays, and the reviewer sees each and opens the earlier ones @pictures', async ({ browser, baseURL }) => {
  test.setTimeout(120_000);
  submission = await sentBack(rana, baseURL!, SAMI, formId, { papers: [FIRST.certificate, FIRST.training, FIRST.letter] });
  const member = await signedIn(browser, baseURL!, SAMI);
  await member.page.goto(`/forms/${formId}?edit=${submission}`);
  await expect(rows(member.page, 'papers', 'attached')).toHaveCount(3);
  await expect(member.page.getByText(WORDS.en.stays)).toHaveCount(0);
  await replace(member.page, 'Certificate.pdf', BETTER, 'Replace');
  await box(member.page, 'papers').setInputFiles(ADDED);
  await member.page.getByRole('button', { name: 'Remove Bank letter 2024.pdf' }).click();
  await expect(rows(member.page, 'papers', 'attached')).toHaveCount(3);
  await expect(member.page.getByText(WORDS.en.stays)).toHaveCount(1);
  const sent = member.page.waitForResponse((r) => r.url().endsWith(`/form-submissions/${submission}`) && r.request().method() === 'PUT');
  await member.page.locator('main form button[type="submit"]').click();
  expect((await sent).status()).toBe(200);
  await member.context.close();

  const { context, page } = await signedIn(browser, baseURL!, RANA, 'en', device(false));
  for (const at of ['?at=changed', '?whole=1']) {
    await page.goto(`/admin/routes/form_submission/${submission}${at}`);
    await expect(list(page)).toContainText(WORDS.en.counts);
    const lines = list(page).getByRole('listitem');
    await expect(lines).toHaveCount(4);
    for (const [n, tag] of WORDS.en.tags.entries()) await expect(lines.nth(n)).toContainText(tag);
    await expect(lines.first()).toContainText(BETTER.name);
    await expect(lines.first()).toContainText('Certificate.pdf');

    for (const [word, file] of [['Open earlier file', FIRST.certificate], ['Open earlier file', FIRST.letter], ['Open file', BETTER], ['Open file', FIRST.training], ['Open file', ADDED]] as const) {
      const answered = page.waitForResponse((r) => /\/routes\/\d+\/files\/\d+$/.test(r.url()));
      const opened = context.waitForEvent('page');
      await list(page).getByRole('button', { name: `${word} ${file.name}`, exact: true }).click();
      const answer = await answered;
      expect(answer.status(), file.name).toBe(200);
      // What was sent first, byte for byte, and only ever handed over as a download.
      expect(sha(await answer.body()), file.name).toBe(sha(file.buffer));
      expect(answer.headers()['content-disposition']).toMatch(/^attachment/);
      await (await opened).close();
    }
    await expect(list(page).getByRole('alert')).toHaveCount(0);
  }

  // Gone from this page's reach: it says so.
  await page.route(/\/routes\/\d+\/files\/\d+$/, (route) => route.fulfill({ status: 404, json: { error: 'File not found' } }));
  await list(page).getByRole('button', { name: 'Open earlier file Certificate.pdf' }).click();
  await expect(list(page).getByRole('alert')).toHaveText('The file did not open. Try again.');
  await context.close();
});

for (const language of ['en', 'ar'] as const) {
  test(`on a phone each action is large enough and nothing runs off the side, ${language}`, async ({ browser, baseURL }) => {
    const { context, page } = await signedIn(browser, baseURL!, RANA, language, device(true));
    for (const at of ['?at=changed', '?whole=1']) {
      await page.goto(`/admin/routes/form_submission/${submission}${at}`);
      await expect(list(page)).toContainText(WORDS[language].counts);
      for (const width of [360, 390]) {
        await page.setViewportSize({ width, height: 800 });
        const buttons = list(page).getByRole('button');
        await expect(buttons).toHaveCount(5);
        for (const { wide, height } of await buttons.evaluateAll((all) => all.map((one) => one.getBoundingClientRect()).map((place) => ({ wide: place.width, height: place.height })))) {
          expect(Math.min(wide, height), `${at} at ${width}`).toBeGreaterThanOrEqual(48);
        }
        // Each word is whole, also in the easy page's larger text.
        expect(await list(page).locator('[data-slot="badge"]').evaluateAll((all) => all.filter((one) => one.scrollHeight > one.clientHeight + 1).map((one) => one.textContent)), `${at} at ${width}`).toEqual([]);
        await expectNothingSideways(page);
      }
    }
    await context.close();
  });
}

const shoot = async (page: Page, testInfo: TestInfo, name: string) => {
  if (PICTURES) await picture(page, testInfo, `review-${name}`);
};

for (const [language, phone, theme] of [['en', false, 'light'], ['ar', false, 'light'], ['en', true, 'light'], ['ar', true, 'light'], ['ar', true, 'dark']] as [Language, boolean, 'light' | 'dark'][]) {
  const which = `${phone ? 'phone' : 'computer'}-${language}-${theme}`;
  test(`both review pages read the same, ${which} @pictures`, async ({ browser, baseURL }, testInfo) => {
    const { context, page } = await signedIn(browser, baseURL!, RANA, language, { ...device(phone, phone ? 1500 : 1000), colorScheme: theme });
    await page.goto(`/admin/routes/form_submission/${submission}?at=changed`);
    await expect(page.getByRole('heading', { level: 1, name: WORDS[language].changed })).toBeVisible();
    await expect(list(page)).toContainText(WORDS[language].under);
    await shoot(page, testInfo, `easy-${which}`);
    await page.goto(`/admin/routes/form_submission/${submission}?whole=1`);
    await expect(list(page)).toContainText(WORDS[language].counts);
    await list(page).evaluate((one) => one.scrollIntoView({ block: 'center' }));
    await shoot(page, testInfo, `full-${which}`);
    await context.close();
  });
}

for (const language of ['en', 'ar'] as const) {
  test(`the applicant reads once that the earlier file stays, also after coming back, ${language} @pictures`, async ({ browser, baseURL }, testInfo) => {
    if (unsent === 0) unsent = await sentBack(rana, baseURL!, DINA, formId, { papers: [FIRST.certificate, FIRST.training, FIRST.letter] });
    const { context, page } = await signedIn(browser, baseURL!, DINA, language, device(true));
    await page.goto(`/forms/${formId}?edit=${unsent}`);
    await expect(rows(page, 'papers', 'attached')).toHaveCount(3);
    if (language === 'en') {
      const saved = page.waitForResponse((r) => r.url().includes('/changes') && r.request().method() === 'PUT' && r.ok());
      // The sheet a phone shows first.
      await page.getByRole('button', { name: 'Replace Certificate.pdf' }).click();
      const chooser = page.waitForEvent('filechooser');
      await page.getByRole('button', { name: /^Choose files/ }).click();
      await (await chooser).setFiles(BETTER);
      await saved;
    }
    await expect(rows(page, 'papers', 'attached').first()).toContainText(BETTER.name);
    await expect(page.getByText(WORDS[language].stays)).toHaveCount(1);
    await expectNothingSideways(page);
    await page.getByText(WORDS[language].stays).evaluate((one) => one.scrollIntoView({ block: 'center' }));
    await shoot(page, testInfo, `applicant-phone-${language}-light`);
    await context.close();
  });
}
