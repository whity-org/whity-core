import { createHash } from 'node:crypto';
import type { APIRequestContext, Page } from '@playwright/test';
import { createAuthedApi } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { box, lineTo, made, pdf, reviewedForm, rows, sentBack, signedIn, speedOf, storedOf, type Made } from './support/form-files';

/**
 * WHIT-2078: one form from beginning to end over a bad line, and then what the page
 * showed against what the server holds: every name, size, question and byte.
 * Example Bakery's invented papers.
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

/** What the page says is attached: under which question, the name and the size. */
async function shown(page: Page): Promise<Array<{ question: string; name: string; size: string }>> {
  const all = [];
  for (const question of QUESTIONS) {
    for (const words of await rows(page, question, 'attached').allInnerTexts()) {
      const plain = words.replaceAll('\u00a0', ' ');
      all.push({ question, name: plain.split('\n')[0]!.trim(), size: /\d+(\.\d)? [KM]B/.exec(plain)?.[0] ?? '' });
    }
  }
  return all;
}

test('a form that was sent back: one replaced, one added, one kept, one removed, over a slow line that drops while it is sending', async ({ browser, baseURL }, testInfo) => {
  test.setTimeout(240_000);
  const first = { degree: pdf('degree.pdf', 420), diploma: pdf('diploma.pdf', 180), letter: pdf('letter.pdf', 90), licence: pdf('licence.pdf', 60) };
  const submission = await sentBack(api, baseURL!, LINA, formId, { papers: [first.degree, first.diploma], letter: first.letter, photo_id: first.licence });
  const before = await storedOf(submission, QUESTIONS);
  const original = [chosen('papers', first.degree), chosen('papers', first.diploma), chosen('letter', first.letter), chosen('photo_id', first.licence)];
  expect(before.files).toEqual(original);
  expect(before.versions.at(-1)!.files).toEqual(original);

  const line = await lineTo(baseURL!);
  const { context, page } = await signedIn(browser, line.address, LINA);
  await page.goto(`/forms/${formId}?edit=${submission}`);
  const papers = page.getByTestId('field-papers-files');
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);
  const speed = await speedOf(context, page, line);
  await speed.slow(150 * 1024);

  const replacement = pdf('diploma new scan.pdf', 1500);
  const added = pdf('course.pdf', 1200);
  const chooser = page.waitForEvent('filechooser');
  await papers.getByRole('button', { name: 'Replace diploma.pdf' }).click();
  await (await chooser).setFiles(replacement);
  await box(page, 'papers').setInputFiles(added);
  await page.getByRole('button', { name: 'Remove letter.pdf' }).click();
  await expect(rows(page, 'letter', 'attached')).toHaveCount(0);

  // What the page shows at the moment it sends.
  let seen: Awaited<ReturnType<typeof shown>> = [];
  const address = (url: URL) => url.pathname.endsWith(`/form-submissions/${submission}`);
  await page.route(address, async (route) => {
    if (route.request().method() === 'PUT') seen = await shown(page);
    await route.continue();
  });
  const sent = page.waitForResponse((r) => address(new URL(r.url())) && r.request().method() === 'PUT', { timeout: 150_000 });
  await page.locator('main form button[type="submit"]').click();
  await expect(page.getByTestId('files-on-the-way')).toContainText('We send your answers as soon as your files are in.');
  await expect.poll(async () => Number(await page.getByRole('progressbar', { name: 'course.pdf' }).getAttribute('aria-valuenow'))).toBeGreaterThan(5);
  speed.cut();
  await expect(page.getByText('No connection. We carry on by ourselves when it is back.').first()).toBeVisible();
  await page.waitForTimeout(8_000);
  speed.mend();
  expect((await sent).status()).toBe(200);

  const after = await storedOf(submission, QUESTIONS);
  const expected = [chosen('papers', first.degree), chosen('papers', replacement), chosen('papers', added), chosen('photo_id', first.licence)];
  await testInfo.attach('compared', { body: JSON.stringify({ shown: seen, stored: after.files, unused: after.unused, versions: after.versions.map(({ version, files }) => ({ version, files })) }, null, 1), contentType: 'application/json' });
  expect(after.files).toEqual(expected);
  expect(seen).toEqual(after.files.map(({ question, name, size }) => ({ question, name, size: inWords(size) })));
  expect(after.unused).toEqual([]);
  // The version they sent first is as it was, down to the bytes, also of the files that are no longer in the answer.
  expect(after.versions.slice(0, before.versions.length)).toEqual(before.versions);
  expect(after.versions).toHaveLength(before.versions.length + 1);
  expect(after.versions.at(-1)!.files).toEqual(expected);
  const listed = (await (await api.get(`/api/v1/form-submissions/${submission}`)).json()) as { data: { files: { filename: string; byte_size: number }[] } };
  expect(listed.data.files.map((file) => [file.filename, file.byte_size]).sort()).toEqual(expected.map((file) => [file.name, file.size]).sort());
  await context.close();
  line.close();
});
