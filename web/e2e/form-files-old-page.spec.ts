import { createHash } from 'node:crypto';
import type { APIRequestContext, Page } from '@playwright/test';
import { createAuthedApi } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { lineTo, made, pdf, reviewedForm, sentBack, signedIn, storedOf, stranger, type Made } from './support/form-files';

/**
 * WHIT-2078: a page opened BEFORE the change and sent AFTER it. The page is built from
 * develop without the change and really served; then the same address leads to the new
 * site, as after an update. Invented papers.
 */

const SUFFIX = Date.now().toString(36);
const LINA: Credentials = { email: `lina-${SUFFIX}@example.com`, password: `Lantern-${SUFFIX}-walk-5` };
const QUESTIONS = ['papers', 'letter', 'photo_id'];

let api: APIRequestContext;
let formId = 0;

test.beforeAll(async ({ baseURL }) => {
  api = await createAuthedApi(baseURL!);
  formId = await reviewedForm(api, `Supplier review ${SUFFIX}`, async (route) => {
    const id = (await made(await api.post('/api/v1/forms', { data: { form_key: `stored_${SUFFIX}`, name: { en: 'Supplier papers' }, route_template_id: route } }))).id as number;
    for (const [field_key, en, is_required, validation] of [['papers', 'Certificates', true, { maxFiles: 5 }], ['letter', 'Letter', false, {}], ['photo_id', 'Licence', false, {}]] as const) {
      await made(await api.post(`/api/v1/forms/${id}/fields`, { data: { field_key, field_type: 'file', is_required, label: { en }, validation } }));
    }
    await made(await api.post(`/api/v1/forms/${id}/publish`));
    return id;
  });
});
test.afterAll(async () => {
  await api.post(`/api/v1/forms/${formId}/archive`);
  await api.dispose();
});

const chosen = (question: string, file: Made) => ({ question, name: file.name, size: file.buffer.length, sha256: createHash('sha256').update(file.buffer).digest('hex') });
const inWords = (bytes: number) => (bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1).replace('.0', '')} MB` : `${Math.round(bytes / 1024)} KB`);


const OLD = process.env.E2E_OLD_PAGE!;

/** The old page says "Attached: name (size)". */
const says = async (page: Page): Promise<string[]> => [...(await page.locator('main').innerText()).replaceAll('\u00a0', ' ').matchAll(/Attached: (.+ \(.+\))/g)].map((one) => one[1]!);

test('a sent-back form, opened before and sent after', async ({ browser, baseURL }) => {
  test.setTimeout(120_000);
  const first = { degree: pdf('degree.pdf', 420), diploma: pdf('diploma.pdf', 180), letter: pdf('letter.pdf', 90), licence: pdf('licence.pdf', 60) };
  const submission = await sentBack(api, baseURL!, LINA, formId, { papers: [first.degree, first.diploma], letter: first.letter, photo_id: first.licence });
  const before = await storedOf(submission, QUESTIONS);
  const line = await lineTo(OLD);
  const { context, page } = await signedIn(browser, line.address, LINA);
  await page.goto(`/forms/${formId}?edit=${submission}`);
  // It is the old page: one line for all the files of a question.
  await expect(page.getByText('Attached earlier. It stays as it is.')).toHaveCount(3);
  await expect(page.getByTestId('field-papers-files')).toHaveCount(0);
  await page.getByRole('button', { name: 'Attach another instead' }).first().click();
  const one = pdf('degree new.pdf', 300);
  const two = pdf('course.pdf', 200);
  await page.locator('#field-papers').setInputFiles(one);
  await expect(page.getByText(/Attached: degree new\.pdf/)).toBeVisible();
  line.leadTo(baseURL!);
  await page.locator('#field-papers').setInputFiles(two);
  await expect(page.getByText(/Attached: course\.pdf/)).toBeVisible();
  const seen = await says(page);
  const sent = page.waitForResponse((r) => r.url().endsWith(`/form-submissions/${submission}`) && r.request().method() === 'PUT');
  await page.locator('main form button[type="submit"]').click();
  const answer = await sent;
  expect(answer.status()).toBe(200);
  const after = await storedOf(submission, QUESTIONS);
  console.log('OLD PAGE, SENT BACK', JSON.stringify({ request: line.answers.map((one) => JSON.parse(one) as unknown), shown: seen, stored: after.files, unused: after.unused, versions: after.versions.map(({ version, files }) => [version, files.map((file) => file.name)]) }, null, 1));
  // What the old page has always meant: new files take the place of that question's files, the others stay.
  expect(after.files).toEqual([chosen('papers', one), chosen('papers', two), chosen('letter', first.letter), chosen('photo_id', first.licence)]);
  expect(seen).toEqual([one, two].map((file) => `${file.name} (${inWords(file.buffer.length)})`));
  expect(after.unused).toEqual([]);
  expect(after.versions.slice(0, before.versions.length)).toEqual(before.versions);
  expect(after.versions).toHaveLength(before.versions.length + 1);
  await context.close();
  line.close();
});

test('a new form, opened before and sent after', async ({ browser, baseURL }) => {
  test.setTimeout(120_000);
  const slug = (await made(await api.post(`/api/v1/forms/${formId}/public-link`, { data: {} }))).public_slug as string;
  const line = await lineTo(OLD);
  const { context, page } = await stranger(browser, line.address);
  await page.goto(`/f/${slug}`);
  await expect(page.locator('#field-papers')).toBeVisible();
  await expect(page.getByTestId('field-papers-files')).toHaveCount(0);
  const files = { degree: pdf('degree.pdf', 400), course: pdf('course.pdf', 700), letter: pdf('letter.pdf', 120) };
  await page.locator('#field-papers').setInputFiles(files.degree);
  await expect(page.getByText(/Attached: degree\.pdf/)).toBeVisible();
  line.leadTo(baseURL!);
  await page.locator('#field-papers').setInputFiles(files.course);
  await expect(page.getByText(/Attached: course\.pdf/)).toBeVisible();
  await page.locator('#field-letter').setInputFiles(files.letter);
  await expect(page.getByText(/Attached: letter\.pdf/)).toBeVisible();
  const seen = await says(page);
  const sent = page.waitForResponse((r) => r.url().endsWith('/submissions') && r.request().method() === 'POST');
  await page.locator('form button[type="submit"]').click();
  const answer = await sent;
  expect(answer.status()).toBe(201);
  const all = (await (await api.get(`/api/v1/form-submissions?form_id=${formId}`)).json()) as { data: { id: number; form_id?: number }[] };
  const after = await storedOf(Math.max(...all.data.filter((one) => (one.form_id ?? formId) === formId).map((one) => one.id)), QUESTIONS);
  console.log('OLD PAGE, NEW FORM', JSON.stringify({ request: line.answers.map((one) => JSON.parse(one) as unknown), shown: seen, stored: after.files }, null, 1));
  expect(after.files).toEqual([chosen('papers', files.degree), chosen('papers', files.course), chosen('letter', files.letter)]);
  expect(seen).toEqual([files.degree, files.course, files.letter].map((file) => `${file.name} (${inWords(file.buffer.length)})`));
  await api.delete(`/api/v1/forms/${formId}/public-link`);
  await context.close();
  line.close();
});
