import { execFile } from 'node:child_process';
import { createServer, request as ask, type IncomingMessage, type ServerResponse } from 'node:http';
import type { AddressInfo } from 'node:net';
import { promisify } from 'node:util';
import type { APIRequestContext, Browser, BrowserContext, BrowserContextOptions, Page } from '@playwright/test';
import { createAuthedApi, ensureUser, findRoleIdByName } from './api';
import type { Credentials } from './constants';
import { expect } from './fixtures';
import { speak, type Language } from './phone';

/** WHIT-2078: files on a form, a line that can fail, and what the server really stored. */

export const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };
export const UPLOADS = /\/(public|me)\/forms\/[^/]+\/uploads$/;

export type Made = { name: string; mimeType: string; buffer: Buffer };
/** A PDF that is one, as large as asked. */
export const pdf = (name: string, kilobytes = 1, inside = ''): Made => ({
  name,
  mimeType: 'application/pdf',
  buffer: Buffer.from(`%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\n% ${name} ${'x'.repeat(kilobytes * 1024)}\ntrailer<</Root 1 0 R${inside}>>\n%%EOF\n`),
});

export async function made(response: Awaited<ReturnType<APIRequestContext['post']>>): Promise<Record<string, unknown>> {
  expect(response.ok(), `${response.url()}: ${response.status()} ${await response.text()}`).toBe(true);
  return ((await response.json()) as { data: Record<string, unknown> }).data;
}

/** Somebody with no account. */
export async function stranger(browser: Browser, baseURL: string, options: BrowserContextOptions = {}): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, ...options });
  return { context, page: await context.newPage() };
}

/** The line between the browser and the site: it can lose an answer, and be cut with files on it. */
export async function lineTo(baseURL: string) {
  let to = new URL(baseURL);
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
    if ((incoming.method === 'POST' && incoming.url?.endsWith('/submissions')) || (incoming.method === 'PUT' && /\/form-submissions\/\d+$/.test(incoming.url ?? ''))) {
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
    /** From now on everything goes to another address, as after an update of the site. */
    leadTo: (address: string) => void (to = new URL(address)),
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
export async function speedOf(context: BrowserContext, page: Page, line: { cut: () => void; mend: () => void }) {
  const session = await context.newCDPSession(page);
  await session.send('Network.enable');
  const set = (offline: boolean, uploadThroughput: number) => session.send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: -1, uploadThroughput });
  return {
    slow: (bytes: number) => set(false, bytes),
    /** No line, and the browser still says it is online. */
    cut: () => line.cut(),
    mend: () => line.mend(),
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

export const box = (page: Page, key: string) => page.getByTestId(`field-${key}-input`);
export const rows = (page: Page, key: string, state: string) => page.getByTestId(`field-${key}-${state}`);

/** A form for members whose answers an administrator looks at first, so they can be sent back. */
export async function reviewedForm(api: APIRequestContext, name: string, make: (route: number) => Promise<number>): Promise<number> {
  const role = await findRoleIdByName(api, 'admin');
  const route = (await made(await api.post('/api/v1/document-route-templates', { data: { name } }))).id as number;
  await made(await api.put(`/api/v1/document-route-templates/${route}/graph`, { data: { steps: [{ position: 1, rule_kind: 'role', rule_config: { role_id: role }, label: 'Review' }], edges: [] } }));
  const id = await make(route);
  await made(await api.post(`/api/v1/forms/${id}/member-access`));

  return id;
}

/** A member answers with these files, and it is sent back. */
export async function sentBack(api: APIRequestContext, baseURL: string, who: Credentials, formId: number, files: Record<string, Made | Made[]>): Promise<number> {
  await ensureUser(api, { ...who, role: 'user' });
  const member = await createAuthedApi(baseURL, who);
  const give = async (file: Made) => (await made(await member.post(`/api/v1/me/forms/${formId}/uploads`, { multipart: { file } }))).reference;
  const data: Record<string, unknown> = {};
  for (const [question, one] of Object.entries(files)) {
    if (!Array.isArray(one)) data[question] = await give(one);
    else {
      const references: unknown[] = [];
      for (const file of one) references.push(await give(file));
      data[question] = references;
    }
  }
  await made(await member.post(`/api/v1/me/forms/${formId}/submissions`, { data: { data } }));
  const submission = Math.max(...((await (await member.get(`/api/v1/me/form-submissions?form_id=${formId}`)).json()) as { data: { id: number }[] }).data.map((one) => one.id));
  const routes = (await (await api.get(`/api/v1/routes?subject_type=form_submission&subject_id=${submission}`)).json()) as { data: { routes: { id: number }[] } };
  const back = await api.post(`/api/v1/routes/${routes.data.routes[0]!.id}/actions`, { data: { action: 'sent_back', note: 'The diploma is not readable. Please add a new scan.' } });
  expect(back.ok(), await back.text()).toBe(true);
  await member.dispose();

  return submission;
}

export async function signedIn(browser: Browser, address: string, who: Credentials, language: Language = 'en', options: BrowserContextOptions = {}): Promise<{ context: BrowserContext; page: Page }> {
  const { context, page } = await stranger(browser, address, options);
  expect((await page.request.post('/api/v1/login', { data: who, headers: HEADERS })).status()).toBe(200);
  expect((await speak(page, language)).ok()).toBe(true);

  return { context, page };
}

const run = promisify(execFile);
const inside = async (container: string, ...command: string[]): Promise<string> => (await run('docker', ['exec', container, ...command], { maxBuffer: 16 * 1024 * 1024 })).stdout.trim();

async function table<T>(sql: string): Promise<T[]> {
  const out = await inside(process.env.E2E_DB_CONTAINER ?? 'whity_postgres', 'psql', '-U', process.env.E2E_DB_USER ?? 'whity', '-d', process.env.E2E_DB_NAME ?? 'whity_core', '-tAc', `SELECT coalesce(json_agg(r), '[]') FROM (${sql}) r`);

  return JSON.parse(out) as T[];
}

export interface Stored {
  question: string;
  name: string;
  size: number;
  /** Of the bytes that are in the storage now, not the number noted when they came. */
  sha256: string;
}

interface Row {
  key: string;
  name: string;
  size: number;
  noted: string;
}

/** The files a set of answers names, read from the storage itself, in the order of the answer. */
async function filesIn(answers: Record<string, unknown>, questions: readonly string[]): Promise<Stored[]> {
  const files: Stored[] = [];
  for (const question of questions) {
    for (const key of [answers[question]].flat().filter((one): one is string => typeof one === 'string' && one !== '')) {
      const [row] = await table<Row>(`SELECT storage_key AS key, filename AS name, byte_size AS size, checksum_sha256 AS noted FROM stored_files WHERE storage_key = '${key.replaceAll("'", "''")}'`);
      expect(row, `${question} names a file that is stored`).toBeDefined();
      const path = `/app/storage/${key}`;
      const sha256 = (await inside(process.env.E2E_BACKEND_CONTAINER ?? 'whity_frankenphp', 'sha256sum', path)).split(' ')[0]!;
      const size = Number(await inside(process.env.E2E_BACKEND_CONTAINER ?? 'whity_frankenphp', 'stat', '-c', '%s', path));
      expect({ size, sha256 }, `${row!.name}: what is noted is what is there`).toEqual({ size: row!.size, sha256: row!.noted });
      files.push({ question, name: row!.name, size, sha256 });
    }
  }

  return files;
}

/** Everything the server holds of one submission: its answers and files, each earlier version, and files of the form that no answer names. */
export async function storedOf(submission: number, questions: readonly string[]) {
  const [row] = await table<{ form: number; data: Record<string, unknown> }>(`SELECT form_id AS form, data FROM form_submissions WHERE id = ${submission}`);
  const versions = await table<{ version: number; hash: string; data: string }>(`SELECT version, content_hash AS hash, data FROM route_subject_versions WHERE subject_type = 'form_submission' AND subject_id = ${submission} ORDER BY version`);
  const given = await table<{ key: string; name: string }>(`SELECT f.storage_key AS key, f.filename AS name FROM form_uploads u JOIN stored_files f ON f.id = u.stored_file_id WHERE u.form_id = ${row!.form} ORDER BY u.id`);
  const everywhere = JSON.stringify([row!.data, ...versions.map((one) => JSON.parse(one.data) as unknown)]);

  return {
    answers: row!.data,
    files: await filesIn(row!.data, questions),
    versions: await Promise.all(versions.map(async (one) => ({ version: one.version, hash: one.hash, data: one.data, files: await filesIn((JSON.parse(one.data) as { values: Record<string, unknown> }).values, questions) }))),
    /** Arrived, but in no answer: a second copy, or one that was forgotten. */
    unused: given.filter((one) => !everywhere.includes(one.key)).map((one) => one.name),
  };
}
