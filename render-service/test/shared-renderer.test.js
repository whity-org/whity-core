'use strict';

/**
 * Several apps on one render service, through its HTTP API (WHIT-1720), with
 * Chromium mocked. The same with a real browser and two real app versions is
 * the render CI job and docs/wiki/Document-Render-Service.md.
 */

const NORTHWIND = 'n'.repeat(32);
const SUNRISE = 's'.repeat(32);

const payload = () => ({ content: [{ type: 'paragraph', text: 'hello' }] });
const done = { pdf: Buffer.from('%PDF-1.4\nfake\n%%EOF'), pagination: { pageCount: 1, frontMatterPages: 0, paginateMs: 1 } };

let logged;

function boot(env = {}, buildInfo = null) {
  jest.resetModules();
  Object.assign(process.env, { RENDER_SHARED_SECRETS: `northwind:${NORTHWIND},sunrise:${SUNRISE}`, ...env });
  const render = jest.fn(async () => done);
  jest.doMock('../src/renderer', () => ({ getBrowser: jest.fn(), shutdown: jest.fn() }));
  jest.doMock('../src/flow/render', () => ({ renderFlowToPdf: render, renderHtmlToPdf: render }));
  if (buildInfo) {
    const fs = require('node:fs');
    const real = fs.readFileSync;
    jest.spyOn(fs, 'readFileSync').mockImplementation((file, ...rest) => (
      String(file).endsWith('build-info.json') ? JSON.stringify(buildInfo) : real(file, ...rest)
    ));
  }
  const request = require('supertest');
  const { app } = require('../src/server');
  const print = (secret, body = payload()) => request(app).post('/render/flow').set('X-Render-Secret', secret).send(body);
  return { app, request, render, print };
}

beforeEach(() => {
  logged = [];
  for (const level of ['log', 'warn', 'error']) {
    jest.spyOn(console, level).mockImplementation((...args) => logged.push(args.join(' ')));
  }
});

afterEach(() => {
  jest.restoreAllMocks();
  for (const key of ['RENDER_SHARED_SECRETS', 'RENDER_RATE_LIMIT_MAX', 'RENDER_MAX_CONCURRENT']) delete process.env[key];
});

test('both apps print, each with its own secret, and a third secret does not', async () => {
  const { app, request, print } = boot();
  expect((await print(NORTHWIND)).status).toBe(200);
  expect((await print(SUNRISE)).status).toBe(200);
  expect((await request(app).get('/auth-check').set('X-Render-Secret', SUNRISE)).status).toBe(204);
  const refused = await print('x'.repeat(32));
  expect(refused.status).toBe(401);
  expect(refused.text).not.toMatch(/northwind|sunrise/i);
});

test('/health and every answer say which contracts this image serves', async () => {
  const { app, request, print } = boot({}, { core_version: '9.9.9', commit: null, render_contract: 5, render_contract_oldest: 3 });
  const health = await request(app).get('/health');
  expect(health.body).toMatchObject({ core_version: '9.9.9', render_contract: 5, render_contract_oldest: 3 });
  expect((await print(NORTHWIND)).headers).toMatchObject({ 'x-render-contract': '3-5', 'x-render-core-version': '9.9.9' });
});

test('/health names neither the apps nor how many there are', async () => {
  const { app, request } = boot();
  const { text } = await request(app).get('/health');
  expect(text).not.toMatch(/northwind|sunrise|caller/i);
});

test('one app\'s budget is its own, and guessing spends nobody\'s', async () => {
  const { print } = boot({ RENDER_RATE_LIMIT_MAX: '1' });
  await print('x'.repeat(32));
  expect((await print('x'.repeat(32))).status).toBe(429);
  expect((await print(NORTHWIND)).status).toBe(200);
  expect((await print(NORTHWIND)).status).toBe(429);
  expect((await print(SUNRISE)).status).toBe(200);
});

test('one app\'s long jobs leave the other a slot, held until the work ends', async () => {
  const { render, print } = boot({ RENDER_MAX_CONCURRENT: '2' });
  let finish;
  const started = new Promise((resolve) => {
    render.mockImplementationOnce(() => {
      resolve();
      return new Promise((r) => { finish = () => r(done); });
    });
  });
  const long = print(NORTHWIND).then((res) => res);
  await started;

  const second = await print(NORTHWIND);
  expect(second.status).toBe(503);
  expect(second.headers['retry-after']).toBe('2');
  expect((await print(SUNRISE)).status).toBe(200);

  finish();
  expect((await long).status).toBe(200);
  expect((await print(NORTHWIND)).status).toBe(200);
});

test('a caller that hangs up stops its render, and only then is the slot free', async () => {
  const { app, print, render } = boot({ RENDER_SHARED_SECRETS: `northwind:${NORTHWIND}`, RENDER_MAX_CONCURRENT: '1' });
  let stop;
  let signal;
  const started = new Promise((resolve) => {
    render.mockImplementationOnce((_body, options) => {
      signal = options.signal;
      resolve();
      return new Promise((_r, reject) => { stop = () => reject(new Error('Target closed')); });
    });
  });
  const server = app.listen(0);
  const gone = new AbortController();
  const call = fetch(`http://127.0.0.1:${server.address().port}/render/flow`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Render-Secret': NORTHWIND },
    body: JSON.stringify(payload()),
    signal: gone.signal,
  }).catch(() => null);
  await started;
  gone.abort();
  await call;
  if (!signal.aborted) await new Promise((r) => { signal.addEventListener('abort', r); });

  // The renderer has been told, but is still working: its slot is still taken.
  expect((await print(NORTHWIND)).status).toBe(503);
  stop();
  await new Promise(setImmediate);
  expect((await print(NORTHWIND)).status).toBe(200);
  await new Promise((r) => { server.close(r); });
});

test('nothing one app sent reaches the log or another app\'s answer', async () => {
  const { app, request, render, print } = boot();
  const broken = await request(app)
    .post('/render/flow')
    .set('X-Render-Secret', NORTHWIND)
    .set('Content-Type', 'application/json')
    .send('{"content": PRIVATE-WORDS');
  expect(broken.status).toBe(400);
  expect(broken.body).toEqual({ error: 'Request body must be valid JSON' });

  render.mockRejectedValueOnce(new Error('Chromium went away'));
  const failed = await print(NORTHWIND);
  expect(failed.body).toEqual({ error: 'Render failed' });

  const log = logged.join('\n');
  expect(log).toContain('northwind');
  for (const secret of ['PRIVATE-WORDS', NORTHWIND, SUNRISE]) expect(log).not.toContain(secret);
});
