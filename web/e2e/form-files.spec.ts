import type { APIRequestContext, Browser, BrowserContext, BrowserContextOptions, Page, TestInfo } from '@playwright/test';
import { createServer, request as ask, type IncomingMessage, type ServerResponse } from 'node:http';
import type { AddressInfo } from 'node:net';
import { createAuthedApi, ensureUser, findRoleIdByName } from './support/api';
import type { Credentials } from './support/constants';
import { test, expect } from './support/fixtures';
import { PHONE, expectNothingSideways, speak, type Language } from './support/phone';
import { PICTURES, picture } from './support/pictures';

/**
 * WHIT-2078: adding files to a form, against the real server. A connection that
 * really drops, an answer that really gets lost, a page that is gone around, and a
 * submission that came back with its files. Example Bakery's invented papers.
 */

const SUFFIX = Date.now().toString(36);
const NOUR: Credentials = { email: `nour-${SUFFIX}@example.com`, password: `Orbit-${SUFFIX}-walk-3` };
const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
const UPLOADS = /\/public\/forms\/[^/]+\/uploads$/;

const WORDS = {
  en: {
    choose: 'Choose files', one: 'Choose a file', more: 'Add more files', attached: 'Attached', remove: 'Remove', undo: 'Undo', send: 'Send', photo: /^Take a photo/,
    offline: 'No connection. We carry on by ourselves when it is back.', limited: 'The rest go on by themselves at', missing: 'Add at least one file here, then try again.',
    locked: 'This file asks for a password', twice: 'This is the same file as under', again: 'is already here, so we didn’t add it twice', full: 'That’s all 5 files.', noRoom: 'There was no room for these',
    drop: 'Let go to add the files', before: 'Sent before, stays as it is', stuck: 'This one didn’t arrive.', waits: 'We send your answers as soon as your files are in.',
  },
  ar: {
    choose: 'اختيار ملفات', one: 'اختر ملفًا', more: 'أضف ملفات أخرى', attached: 'مُرفق', remove: 'إزالة', undo: 'تراجع', send: 'إرسال', photo: /^التقط صورة/,
    offline: 'لا يوجد اتصال. سنكمل تلقائيًا عند عودته.', limited: 'ستُضاف البقية تلقائيًا عند', missing: 'أضف ملفًا واحدًا على الأقل هنا، ثم حاول من جديد.',
    locked: 'يطلب هذا الملف كلمة مرور', twice: 'هذا هو الملف نفسه الموجود في', again: 'موجود هنا، لذلك لم نضفه مرتين', full: 'اكتمل العدد: 5.', noRoom: 'لم يتسع المكان لهذه الملفات',
    drop: 'اترك الملفات هنا لإضافتها', before: 'أُرسل سابقًا ويبقى كما هو', stuck: 'لم يصل هذا الملف.', waits: 'سنرسل إجاباتك فور وصول ملفاتك.',
  },
} as const;

type Made = { name: string; mimeType: string; buffer: Buffer };
/** A PDF that is one, as large as asked. */
const pdf = (name: string, kilobytes = 1, inside = ''): Made => ({
  name,
  mimeType: 'application/pdf',
  buffer: Buffer.from(`%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\n% ${name} ${'x'.repeat(kilobytes * 1024)}\ntrailer<</Root 1 0 R${inside}>>\n%%EOF\n`),
});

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

async function made(response: Awaited<ReturnType<APIRequestContext['post']>>): Promise<Record<string, unknown>> {
  expect(response.ok(), `${response.url()}: ${response.status()} ${await response.text()}`).toBe(true);
  return ((await response.json()) as { data: Record<string, unknown> }).data;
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

/** Somebody with no account. */
async function stranger(browser: Browser, baseURL: string, options: BrowserContextOptions = {}): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, ...options });
  return { context, page: await context.newPage() };
}

/** The line between the browser and the site: it can lose an answer, and be cut with files on it. */
async function lineTo(baseURL: string) {
  const to = new URL(baseURL);
  const stored: string[] = [];
  const answers: string[] = [];
  let lose = false;
  let down = false;
  const between = createServer((incoming: IncomingMessage, outgoing: ServerResponse) => {
    const upload = incoming.method === 'POST' && UPLOADS.test(incoming.url ?? '');
    const headers = { ...incoming.headers, host: to.host, ...(incoming.headers.origin !== undefined ? { origin: to.origin } : {}), ...(upload ? { 'accept-encoding': 'identity' } : {}) };
    const onward = ask({ host: to.hostname, port: to.port, path: incoming.url, method: incoming.method, headers }, (answer) => {
      answer.on('error', () => outgoing.destroy());
      if (!upload) {
        outgoing.writeHead(answer.statusCode ?? 502, answer.headers);
        answer.pipe(outgoing);
        return;
      }
      const parts: Buffer[] = [];
      answer.on('data', (part: Buffer) => parts.push(part));
      answer.on('end', () => {
        const words = Buffer.concat(parts).toString();
        const reference = /"reference":\s*"([^"]+)"/.exec(words)?.[1];
        if (reference !== undefined) stored.push(reference);
        if (lose) {
          lose = false;
          incoming.socket.destroy();
          return;
        }
        outgoing.writeHead(answer.statusCode ?? 502, answer.headers);
        outgoing.end(Buffer.concat(parts));
      });
    });
    onward.on('error', () => outgoing.destroy());
    incoming.on('error', () => onward.destroy());
    if (incoming.method === 'POST' && incoming.url?.endsWith('/submissions')) {
      const parts: Buffer[] = [];
      incoming.on('data', (part: Buffer) => parts.push(part));
      incoming.on('end', () => answers.push(Buffer.concat(parts).toString()));
    }
    incoming.pipe(onward);
  });
  between.on('connection', (socket) => {
    if (down) socket.destroy();
  });
  await new Promise<void>((ready) => between.listen(0, 'localhost', ready));
  return {
    address: `http://localhost:${(between.address() as AddressInfo).port}`,
    /** The references the server gave out, also in an answer that was lost. */
    stored,
    /** The answers that were sent. */
    answers,
    loseAnAnswer: () => void (lose = true),
    cut: () => {
      down = true;
      between.closeAllConnections();
    },
    mend: () => void (down = false),
    close: () => {
      between.closeAllConnections();
      between.close();
    },
  };
}

/**
 * How fast this page's line is, in bytes a second. The browser's own "offline" only stops
 * what starts after it, and lets go of the speed: so the line is cut first, and then it says so.
 */
async function speedOf(context: BrowserContext, page: Page, line: { cut: () => void; mend: () => void }) {
  const session = await context.newCDPSession(page);
  await session.send('Network.enable');
  const set = (offline: boolean, uploadThroughput: number) => session.send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: -1, uploadThroughput });
  return {
    slow: (bytes: number) => set(false, bytes),
    gone: () => {
      line.cut();
      return set(true, -1);
    },
    back: () => {
      line.mend();
      return set(false, -1);
    },
  };
}

const box = (page: Page, key: string) => page.getByTestId(`field-${key}-input`);
const rows = (page: Page, key: string, state: string) => page.getByTestId(`field-${key}-${state}`);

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

test('a connection that drops in the middle keeps what has arrived, and the rest goes on by itself', async ({ browser, baseURL }) => {
  test.setTimeout(120_000);
  const slug = await link('drop');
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
  await speed.gone();
  await expect(page.getByText(WORDS.en.offline)).toBeVisible();
  await expect(rows(page, 'papers', 'held')).toHaveCount(3);
  await expect(rows(page, 'papers', 'attached')).toHaveCount(2);

  // They press Send all the same. It goes when the files are in, and nobody presses anything again.
  await page.getByRole('button', { name: WORDS.en.send, exact: true }).click();
  await expect(page.getByTestId('files-on-the-way')).toContainText(WORDS.en.waits);
  const sent = page.waitForResponse((response) => response.url().endsWith('/submissions') && response.request().method() === 'POST', { timeout: 60_000 });
  await speed.back();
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

  async function nour(browser: Browser, baseURL: string, language: Language, options: BrowserContextOptions = {}) {
    const { context, page } = await stranger(browser, baseURL, options);
    expect((await page.request.post('/api/v1/login', { data: NOUR, headers: HEADERS })).status()).toBe(200);
    expect((await speak(page, language)).ok()).toBe(true);
    return { context, page };
  }

  test.beforeAll(async ({ baseURL }) => {
    await ensureUser(api, { ...NOUR, role: 'user' });
    const role = await findRoleIdByName(api, 'admin');
    const route = (await made(await api.post('/api/v1/document-route-templates', { data: { name: `Scholarship review ${SUFFIX}` } }))).id as number;
    await made(await api.put(`/api/v1/document-route-templates/${route}/graph`, { data: { steps: [{ position: 1, rule_kind: 'role', rule_config: { role_id: role }, label: 'Review' }], edges: [] } }));
    formId = await form('back', { route });
    await made(await api.post(`/api/v1/forms/${formId}/member-access`));
    const member = await createAuthedApi(baseURL!, NOUR);
    const give = async (file: Made) => (await made(await member.post(`/api/v1/me/forms/${formId}/uploads`, { multipart: { file } }))).reference;
    const data = { papers: [await give(pdf('degree.pdf', 420)), await give(pdf('diploma.pdf', 180))], letter: await give(pdf('letter.pdf', 90)) };
    await made(await member.post(`/api/v1/me/forms/${formId}/submissions`, { data: { data } }));
    submission = ((await (await member.get(`/api/v1/me/form-submissions?form_id=${formId}`)).json()) as { data: { id: number }[] }).data[0]!.id;
    const routes = (await (await api.get(`/api/v1/routes?subject_type=form_submission&subject_id=${submission}`)).json()) as { data: { routes: { id: number }[] } };
    const back = await api.post(`/api/v1/routes/${routes.data.routes[0]!.id}/actions`, { data: { action: 'sent_back', note: 'The diploma is not readable. Please add a new scan.' } });
    expect(back.ok(), await back.text()).toBe(true);
    await member.dispose();
  });

  for (const [language, device, theme] of [['en', 'computer', 'light'], ['ar', 'phone', 'light'], ['ar', 'computer', 'light'], ['en', 'phone', 'dark']] as const) {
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
