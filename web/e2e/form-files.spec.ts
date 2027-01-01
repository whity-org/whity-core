import type { APIRequestContext, Browser, BrowserContextOptions, Page, TestInfo } from '@playwright/test';
import { createAuthedApi } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { HEADERS, UPLOADS, box, lineTo, made, pdf, reviewedForm, rows, sentBack, signedIn, speedOf, stranger, type Made } from './support/form-files';
import { PHONE, expectNothingSideways, speak, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-2078: adding files to a form, against the real server. A connection that
 * really drops, an answer that really gets lost, a page that is gone around, and a
 * submission that came back with its files. Example Bakery's invented papers.
 */

const SUFFIX = Date.now().toString(36);
const NOUR: Credentials = { email: `nour-${SUFFIX}@example.com`, password: `Orbit-${SUFFIX}-walk-3` };

const WORDS = {
  en: {
    choose: 'Choose files', one: 'Choose a file', more: 'Add more files', attached: 'Attached', remove: 'Remove', undo: 'Undo', send: 'Send', photo: /^Take a photo/,
    offline: 'No connection. We carry on by ourselves when it is back.', limited: 'The rest go on by themselves at', missing: 'Add at least one file here, then try again.',
    locked: 'This file asks for a password', twice: 'This is the same file as under', again: 'is already here, so we didn’t add it twice', full: 'That’s all 5 files.', noRoom: 'There was no room for these',
    drop: 'Let go to add the files', before: 'Sent before, stays as it is', stuck: 'This one didn’t arrive.', waits: 'We send your answers as soon as your files are in.',
  },
  ar: {
    choose: 'اختر ملفات', one: 'اختر ملفًا', more: 'أضف ملفات أخرى', attached: 'مُرفق', remove: 'إزالة', undo: 'تراجع', send: 'إرسال', photo: /^التقط صورة/,
    offline: 'لا يوجد اتصال. سنكمل تلقائيًا عند عودته.', limited: 'ستُضاف البقية تلقائيًا عند', missing: 'أضف ملفًا واحدًا على الأقل هنا، ثم حاول من جديد.',
    locked: 'يطلب هذا الملف كلمة مرور', twice: 'هذا هو الملف نفسه الموجود في', again: 'موجود هنا، لذلك لم نضفه مرتين', full: 'اكتمل العدد: 5.', noRoom: 'لم يتسع المكان لهذه الملفات',
    drop: 'اترك الملفات هنا لإضافتها', before: 'أُرسل سابقًا ويبقى كما هو', stuck: 'لم يصل هذا الملف.', waits: 'سنرسل إجاباتك فور وصول ملفاتك.',
  },
} as const;

/** A photo with something to see, drawn by the browser. */
async function photo(page: Page, name: string, colour: string): Promise<Made> {
  const url = await page.evaluate((fill) => {
    const canvas = document.createElement('canvas');
    [canvas.width, canvas.height] = [480, 360];
    const pen = canvas.getContext('2d')!;
    pen.fillStyle = fill;
    pen.fillRect(0, 0, 480, 360);
    pen.fillStyle = 'white';
    pen.fillRect(60, 50, 360, 260);
    pen.fillStyle = fill;
    for (let line = 0; line < 5; line++) pen.fillRect(100, 90 + line * 40, 280 - line * 30, 12);
    return canvas.toDataURL('image/jpeg', 0.9);
  }, colour);
  return { name, mimeType: 'image/jpeg', buffer: Buffer.from(url.split(',')[1]!, 'base64') };
}

const FIELDS = [
  ['papers', 'Certificates and diplomas', 'الشهادات والدبلومات', { maxFiles: 5 }],
  ['letter', 'Recommendation letter', 'رسالة التوصية', {}],
] as const;

let api: APIRequestContext;
const forms: number[] = [];

async function form(key: string, { required = true, route = null as number | null } = {}): Promise<number> {
  const id = (await made(await api.post('/api/v1/forms', { data: { form_key: `${key}_${SUFFIX}`, name: { en: 'Scholarship application', ar: 'طلب منحة دراسية' }, ...(route !== null ? { route_template_id: route } : {}) } }))).id as number;
  forms.push(id);
  for (const [field_key, en, ar, validation] of FIELDS) {
    await made(await api.post(`/api/v1/forms/${id}/fields`, { data: { field_key, field_type: 'file', is_required: required && field_key === 'papers', label: { en, ar }, validation } }));
  }
  await made(await api.post(`/api/v1/forms/${id}/fields`, { data: { field_key: 'words', field_type: 'text', label: { en: 'Anything else', ar: 'شيء آخر' } } }));
  await made(await api.post(`/api/v1/forms/${id}/publish`));
  return id;
}

async function link(key: string, options = {}): Promise<string> {
  const id = await form(key, options);
  return (await made(await api.post(`/api/v1/forms/${id}/public-link`, { data: {} }))).public_slug as string;
}

test.beforeAll(async ({ baseURL }) => {
  api = await createAuthedApi(baseURL!);
});
test.afterAll(async () => {
  for (const id of forms) {
    await api.delete(`/api/v1/forms/${id}/public-link`);
    await api.post(`/api/v1/forms/${id}/archive`);
  }
  await api.dispose();
});

for (const noticed of [true, false]) test(`a connection that drops in the middle keeps what has arrived, and the rest goes on by itself, ${noticed ? 'and the browser says so' : 'while the browser says it is online'}`, async ({ browser, baseURL }) => {
  test.setTimeout(150_000);
  const slug = await link(`drop_${noticed}`);
  const line = await lineTo(baseURL!);
  const { context, page } = await stranger(browser, line.address);
  await page.goto(`/f/${slug}`);
  await box(page, 'papers').setInputFiles([pdf('degree.pdf'), pdf('diploma.pdf')]);
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);

  // A slow line, cut while two files are on it and a third waits.
  const speed = await speedOf(context, page, line);
  await speed.slow(200 * 1024);
  await box(page, 'papers').setInputFiles([pdf('course one.pdf', 2000), pdf('course two.pdf', 2000), pdf('course three.pdf')]);
  await expect(rows(page, 'papers', 'sending')).toHaveCount(2);
  await expect(rows(page, 'papers', 'queued')).toContainText('course three.pdf');
  await expect.poll(async () => Number(await page.getByRole('progressbar', { name: 'course one.pdf' }).getAttribute('aria-valuenow'))).toBeGreaterThan(3);
  if (noticed) await speed.gone();
  else speed.cut();
  await expect(page.getByText(WORDS.en.offline)).toBeVisible();
  await expect(rows(page, 'papers', 'held')).toHaveCount(3);
  expect(await page.evaluate(() => navigator.onLine)).toBe(!noticed);
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);

  // They press Send all the same. It goes when the files are in, and nobody presses anything again.
  await page.getByRole('button', { name: WORDS.en.send, exact: true }).click();
  await expect(page.getByTestId('files-on-the-way')).toContainText(WORDS.en.waits);
  const sent = page.waitForResponse((response) => response.url().endsWith('/submissions') && response.request().method() === 'POST', { timeout: 90_000 });
  if (noticed) await speed.back();
  else {
    // Longer than a few quick tries last.
    await page.waitForTimeout(12_000);
    await expect(rows(page, 'papers', 'held')).toHaveCount(3);
    speed.mend();
  }
  expect((await sent).status()).toBe(201);
  expect(line.answers).toHaveLength(1);
  const { papers } = (JSON.parse(line.answers[0]!) as { data: { papers: string[] } }).data;
  expect(papers).toHaveLength(5);
  expect(new Set(papers).size).toBe(5);
  await context.close();
  line.close();
});

test('an answer that gets lost leaves one copy', async ({ browser, baseURL }) => {
  const slug = await link('lost');
  const line = await lineTo(baseURL!);
  line.loseAnAnswer();
  const { context, page } = await stranger(browser, line.address);
  try {
    await page.goto(`/f/${slug}`);
    await box(page, 'papers').setInputFiles(pdf('degree.pdf'));
    await expect(rows(page, 'papers', 'attached')).toHaveCount(1, { timeout: 20_000 });
    expect(line.stored).toHaveLength(2);
    expect(line.stored[1]).toBe(line.stored[0]);
  } finally {
    await context.close();
    line.close();
  }
});

test('the server refuses what the page would, when somebody goes around the page', async ({ browser, baseURL }) => {
  const slug = await link('around');
  const other = await link('other');
  const { context, page } = await stranger(browser, baseURL!);
  const to = (where: string) => `/api/v1/public/forms/${where}`;
  const give = (file: Made) => page.request.post(`${to(slug)}/uploads`, { headers: HEADERS, multipart: { file } });
  for (const file of [
    { name: 'page.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><body>Example Bakery</body></html>') },
    { name: 'list.xlsx', mimeType: 'application/vnd.ms-excel', buffer: Buffer.from('Example Bakery') },
    pdf('large.pdf', 5 * 1024 + 1),
  ]) {
    const refused = await give(file);
    expect([413, 422], `${file.name}: ${refused.status()}`).toContain(refused.status());
    expect(await refused.text()).not.toContain('reference');
  }
  // A file given to one form is no answer to another.
  const reference = (await made(await give(pdf('degree.pdf')))).reference as string;
  expect((await page.request.post(`${to(other)}/submissions`, { headers: HEADERS, data: { data: { papers: [reference] } } })).status()).toBe(422);
  await context.close();
});

test('it can be done by keyboard alone', async ({ browser, baseURL }) => {
  const slug = await link('keys');
  const { context, page } = await stranger(browser, baseURL!);
  // Listened for from the start: a key is quicker than the browser learning that somebody waits for its window.
  page.on('filechooser', () => undefined);
  await page.goto(`/f/${slug}`);
  const papers = page.getByTestId('field-papers-files');
  const choose = papers.getByRole('button', { name: WORDS.en.choose });
  await expect(choose).toBeVisible();

  // Sending with nothing here leads to the button, and from there on no mouse is needed.
  await page.getByRole('button', { name: WORDS.en.send, exact: true }).press('Enter');
  await expect(papers.getByText(WORDS.en.missing)).toBeVisible();
  await expect(choose).toBeFocused();
  const chooser = page.waitForEvent('filechooser');
  await page.keyboard.press('Enter');
  await (await chooser).setFiles([pdf('degree.pdf'), pdf('diploma.pdf')]);
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);

  await papers.getByRole('button', { name: 'Open degree.pdf' }).focus();
  await page.keyboard.press('Tab');
  await expect(papers.getByRole('button', { name: 'Remove degree.pdf' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(rows(page, 'papers', 'attached')).toHaveCount(1);
  await expect(papers).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(papers.getByRole('button', { name: WORDS.en.undo })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(rows(page, 'papers', 'attached').first()).toContainText('degree.pdf');
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);
  await context.close();
});

test.describe('a submission that came back', () => {
  test.describe.configure({ mode: 'serial' });
  let formId = 0;
  let submission = 0;

  const nour = (browser: Browser, baseURL: string, language: Language, options: BrowserContextOptions = {}) => signedIn(browser, baseURL, NOUR, language, options);

  test.beforeAll(async ({ baseURL }) => {
    formId = await reviewedForm(api, `Scholarship review ${SUFFIX}`, (route) => form('back', { route }));
    submission = await sentBack(api, baseURL!, NOUR, formId, { papers: [pdf('degree.pdf', 420), pdf('diploma.pdf', 180)], letter: pdf('letter.pdf', 90) });
  });

  for (const [language, device, theme] of [['en', 'computer', 'light'], ['ar', 'phone', 'light'], ['ar', 'computer', 'light'], ['en', 'phone', 'light'], ['en', 'phone', 'dark']] as const) {
    test(`its files are still there, ${language} ${device} ${theme} @pictures`, async ({ browser, baseURL }, testInfo) => {
      const { context, page } = await nour(browser, baseURL!, language, { colorScheme: theme, ...(device === 'phone' ? PHONE : {}) });
      await page.goto(`/forms/${formId}?edit=${submission}`);
      await expect(rows(page, 'papers', 'attached')).toHaveCount(2);
      await expect(rows(page, 'papers', 'attached').first()).toContainText(WORDS[language].before);
      await expectNothingSideways(page);
      await shoot(page, testInfo, 'kept', language, device, theme);
      await speak(page, 'en');
      await context.close();
    });
  }

  for (const language of ['en', 'ar'] as const) {
    test(`on a phone its buttons stand on one line, each large enough, ${language}`, async ({ browser, baseURL }) => {
      const { context, page } = await nour(browser, baseURL!, language, PHONE);
      for (const width of [360, 390]) {
        await page.setViewportSize({ width, height: 800 });
        await page.goto(`/forms/${formId}?edit=${submission}`);
        const buttons = rows(page, 'papers', 'attached').first().getByRole('button');
        await expect(buttons).toHaveCount(3);
        const places = await buttons.evaluateAll((all) => all.map((one) => one.getBoundingClientRect()).map(({ top, width: wide, height }) => ({ top: Math.round(top), wide, height })));
        expect(new Set(places.map((place) => place.top)).size, `${width}: ${JSON.stringify(places)}`).toBe(1);
        for (const place of places) expect(Math.min(place.wide, place.height), `${width}: ${JSON.stringify(places)}`).toBeGreaterThanOrEqual(48);
        await expectNothingSideways(page);
      }
      await speak(page, 'en');
      await context.close();
    });
  }

  test('one is opened, one replaced, one taken out, and the rest stays', async ({ browser, baseURL }) => {
    const { context, page } = await nour(browser, baseURL!, 'en');
    await page.goto(`/forms/${formId}?edit=${submission}`);
    const papers = page.getByTestId('field-papers-files');
    const opened = context.waitForEvent('page');
    await papers.getByRole('button', { name: 'Open degree.pdf' }).click();
    await (await opened).close();
    await expect(papers.getByText('The file did not open.')).toHaveCount(0);

    const chooser = page.waitForEvent('filechooser');
    await papers.getByRole('button', { name: 'Replace diploma.pdf' }).click();
    await (await chooser).setFiles(pdf('diploma new scan.pdf'));
    await expect(rows(page, 'papers', 'attached').nth(1)).toContainText('diploma new scan.pdf');
    const saved = page.waitForResponse((r) => r.url().includes('/changes') && r.request().method() === 'PUT' && r.ok());
    await page.getByRole('button', { name: 'Remove letter.pdf' }).click();
    await saved;

    // Coming back to it later: the changes are there, and nothing was sent yet.
    await page.reload();
    await expect(rows(page, 'papers', 'attached').nth(1)).toContainText('diploma new scan.pdf');
    await expect(rows(page, 'letter', 'attached')).toHaveCount(0);
    const before = (await (await api.get(`/api/v1/form-submissions/${submission}`)).json()) as { data: { files: { filename: string }[] } };
    expect(before.data.files.map((file) => file.filename).sort()).toEqual(['degree.pdf', 'diploma.pdf', 'letter.pdf']);

    const sent = page.waitForResponse((r) => r.url().endsWith(`/form-submissions/${submission}`) && r.request().method() === 'PUT');
    await page.locator('main form button[type="submit"]').click();
    expect((await sent).status()).toBe(200);
    const after = (await (await api.get(`/api/v1/form-submissions/${submission}`)).json()) as { data: { files: { filename: string }[] } };
    expect(after.data.files.map((file) => file.filename).sort()).toEqual(['degree.pdf', 'diploma new scan.pdf']);
    await context.close();
  });
});

async function shoot(page: Page, testInfo: TestInfo, state: string, language: Language, device: string, theme: string, key = 'papers'): Promise<void> {
  if (!PICTURES) return;
  await page.evaluate((id) => document.querySelector(`[data-testid="field-${id}-files"]`)?.scrollIntoView({ block: 'start' }), key);
  // Away from the edge, and from a bar that stays at the top.
  await page.evaluate(() => window.scrollBy(0, -96));
  await picture(page, testInfo, `files-${state}-${device}-${language}-${theme}`);
}

for (const [language, device, theme] of [
  ['en', 'computer', 'light'],
  ['ar', 'computer', 'light'],
  ['en', 'phone', 'light'],
  ['ar', 'phone', 'light'],
  ['en', 'computer', 'dark'],
  ['ar', 'phone', 'dark'],
] as const) {
  test(`every state reads and fits, ${language} ${device} ${theme} @pictures`, async ({ browser, baseURL }, testInfo) => {
    test.setTimeout(180_000);
    const words = WORDS[language];
    const slug = await link(`states_${language}_${device}_${theme}`);
    const line = await lineTo(baseURL!);
    const { context, page } = await stranger(browser, line.address, {
      colorScheme: theme,
      reducedMotion: 'reduce',
      ...(device === 'phone' ? { ...PHONE, deviceScaleFactor: 2 } : { viewport: { width: 1280, height: 900 } }),
    });
    // The language they chose at the foot of the page on an earlier visit.
    await page.addInitScript((code) => window.localStorage.setItem('i18n_language', code), language);
    const papers = page.getByTestId('field-papers-files');
    const letter = page.getByTestId('field-letter-files');
    const state = async (name: string, key = 'papers') => {
      await expectNothingSideways(page);
      await shoot(page, testInfo, name, language, device, theme, key);
    };
    const fresh = async () => {
      await page.goto(`/f/${slug}`);
      await expect(papers.getByRole('button', { name: words.choose })).toBeVisible();
      await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
    };

    await fresh();
    await state('before');

    if (device === 'phone') {
      await papers.getByRole('button', { name: words.choose }).click();
      await expect(page.getByRole('button', { name: words.photo })).toBeVisible();
      if (PICTURES) await picture(page, testInfo, `files-choose-${device}-${language}-${theme}`);
      await page.keyboard.press('Escape');
      await expect(page.getByRole('button', { name: words.photo })).toHaveCount(0);
    } else {
      const files = await page.evaluateHandle(() => {
        const carried = new DataTransfer();
        carried.items.add(new File(['x'], 'a.pdf'));
        return carried;
      });
      await papers.dispatchEvent('dragover', { dataTransfer: files });
      await expect(papers.getByText(words.drop)).toBeVisible();
      await state('choose');
      await papers.dispatchEvent('dragleave');
    }

    await page.getByRole('button', { name: words.send, exact: true }).click();
    await expect(papers.getByText(words.missing)).toBeVisible();
    await state('missing');

    // A slow line shows files on their way, then no line at all.
    const speed = await speedOf(context, page, line);
    await box(page, 'papers').setInputFiles([await photo(page, 'Certificate.jpg', 'rgb(15, 118, 110)')]);
    await expect(rows(page, 'papers', 'attached')).toHaveCount(1);
    await speed.slow(350 * 1024);
    await box(page, 'papers').setInputFiles([pdf('Training 2025.pdf', 2400), pdf('Training 2026.pdf', 1800), await photo(page, 'Diploma.jpg', 'rgb(154, 52, 18)')]);
    await expect.poll(async () => Number(await page.getByRole('progressbar', { name: 'Training 2025.pdf' }).getAttribute('aria-valuenow'))).toBeGreaterThan(15);
    await state('sending');
    await speed.gone();
    await expect(papers.getByText(words.offline)).toBeVisible();
    await expect(rows(page, 'papers', 'held')).toHaveCount(3);
    await state('offline');
    await speed.back();
    await expect(rows(page, 'papers', 'attached')).toHaveCount(4, { timeout: 30_000 });
    await state('attached');

    await papers.getByRole('button', { name: `${words.remove} Training 2026.pdf` }).click();
    await expect(papers.getByRole('button', { name: words.undo })).toBeVisible();
    await state('removed');
    await papers.getByRole('button', { name: words.undo }).click();
    await expect(rows(page, 'papers', 'attached')).toHaveCount(4);

    await box(page, 'papers').setInputFiles([pdf('Course A.pdf'), pdf('Course B.pdf'), pdf('Course C.pdf')]);
    await expect(papers.getByText(words.noRoom)).toContainText('Course C.pdf');
    await expect(papers.getByText(words.full)).toBeVisible();
    await expect(rows(page, 'papers', 'attached')).toHaveCount(5);
    await state('full');

    await fresh();
    await box(page, 'papers').setInputFiles(pdf('Degree.pdf', 300));
    await expect(rows(page, 'papers', 'attached')).toHaveCount(1);
    await box(page, 'papers').setInputFiles(pdf('Degree.pdf', 300));
    await expect(papers.getByText(words.again)).toBeVisible();
    await box(page, 'letter').setInputFiles(pdf('Degree.pdf', 300));
    await expect(letter.getByText(words.twice)).toBeVisible();
    await state('same');

    await fresh();
    await box(page, 'papers').setInputFiles([
      pdf('Bank letter.pdf', 200, '/Encrypt 5 0 R'),
      { name: 'IMG_2050.heic', mimeType: 'image/heic', buffer: Buffer.alloc(900 * 1024, 1) },
      { name: 'Insurance.pdf', mimeType: 'application/pdf', buffer: Buffer.alloc(300 * 1024, 1) },
      { name: 'Marks.xlsx', mimeType: 'application/vnd.ms-excel', buffer: Buffer.alloc(40 * 1024, 1) },
      pdf('All papers.pdf', 7 * 1024),
    ]);
    await expect(papers.getByText(words.locked)).toBeVisible();
    await expect(rows(page, 'papers', 'refused')).toHaveCount(4);
    await state('problems');

    // The limit, then a file that does not arrive. Both are played: no limit is used up for it.
    await fresh();
    let answer = 429;
    await page.route(UPLOADS, (route) => (answer === 429 ? route.fulfill({ status: 429, json: { error: 'Too many', details: { code: 'rate_limited', retry_after: 1500 } } }) : route.fulfill({ status: 503, body: '{}' })));
    await box(page, 'papers').setInputFiles([pdf('Training 2025.pdf', 400), pdf('Training 2026.pdf', 300)]);
    await expect(papers.getByText(words.limited)).toBeVisible();
    await expect(rows(page, 'papers', 'held')).toHaveCount(2);
    await state('limited');
    answer = 503;
    await fresh();
    await box(page, 'papers').setInputFiles(pdf('Training 2025.pdf', 400));
    await expect(papers.getByText(words.stuck)).toBeVisible({ timeout: 20_000 });
    await state('failed');
    await context.close();
    line.close();
  });
}
