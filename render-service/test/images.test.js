'use strict';

/**
 * `POST /render/images` (WHIT-2155): what it takes and answers, with the
 * drawing mocked. The drawing itself runs in scripts/check-images.js against
 * real Chromium, in the render-tier CI job.
 */

const SECRET = 'a'.repeat(32);
const PDF = Buffer.from('%PDF-1.4\n%%EOF');

describe('whity_render images route', () => {
  let request;
  let app;
  let renderPdfToImages;
  let images;

  beforeEach(() => {
    jest.resetModules();
    process.env.RENDER_SHARED_SECRET = SECRET;
    jest.doMock('../src/renderer', () => ({ getBrowser: jest.fn(), shutdown: jest.fn(async () => {}) }));
    jest.doMock('../src/images', () => ({
      ...jest.requireActual('../src/images'),
      renderPdfToImages: jest.fn(async () => ({ file: Buffer.from('WPG1'), pages: 2, widthMm: 80.02 })),
    }));
    /* eslint-disable global-require */
    request = require('supertest');
    ({ app } = require('../src/server'));
    images = require('../src/images');
    ({ renderPdfToImages } = images);
    /* eslint-enable global-require */
  });

  afterEach(() => {
    jest.resetModules();
    delete process.env.RENDER_SHARED_SECRET;
  });

  const send = (query, body = PDF, type = 'application/pdf', secret = SECRET) =>
    request(app).post(`/render/images${query}`).set('X-Render-Secret', secret).set('Content-Type', type).send(body);

  test('hands a PDF over and says what came of it', async () => {
    const res = await send('?dpi=203&trim=1').buffer(true).parse((r, done) => {
      const parts = [];
      r.on('data', (d) => parts.push(d)).on('end', () => done(null, Buffer.concat(parts)));
    });
    expect(res.status).toBe(200);
    expect(res.body.toString()).toBe('WPG1');
    expect(res.headers['content-type']).toBe('application/vnd.whity.pages');
    expect(res.headers['x-render-page-count']).toBe('2');
    expect(res.headers['x-render-width-mm']).toBe('80');
    expect(renderPdfToImages.mock.calls[0][0].equals(PDF)).toBe(true);
    expect(renderPdfToImages.mock.calls[0][1]).toMatchObject({ dpi: 203, trim: true });
  });

  test.each([
    ['', PDF, 'application/pdf'],
    ['?dpi=20', PDF, 'application/pdf'],
    ['?dpi=1200', PDF, 'application/pdf'],
    ['?dpi=203.5', PDF, 'application/pdf'],
    ['?dpi=203&trim=yes', PDF, 'application/pdf'],
    ['?dpi=203', Buffer.from('<html>'), 'application/pdf'],
    ['?dpi=203', PDF, 'text/plain'],
  ])('refuses %s (%#)', async (query, body, type) => {
    expect((await send(query, body, type)).status).toBe(422);
    expect(renderPdfToImages).not.toHaveBeenCalled();
  });

  test('needs the secret', async () => {
    expect((await send('?dpi=203', PDF, 'application/pdf', 'b'.repeat(32))).status).toBe(401);
  });

  test('says why a PDF is refused, and nothing about a failure of its own', async () => {
    renderPdfToImages.mockRejectedValueOnce(new images.ImagesRefused('This PDF cannot be read'));
    expect((await send('?dpi=203')).body).toEqual({ error: 'This PDF cannot be read' });
    jest.spyOn(console, 'error').mockImplementation(() => {});
    renderPdfToImages.mockRejectedValueOnce(new Error('secret detail'));
    const res = await send('?dpi=203');
    expect([res.status, res.body]).toEqual([500, { error: 'Render failed' }]);
  });

  test('GET /health says it can, so an app can ask first', async () => {
    expect((await request(app).get('/health')).body.features).toEqual(['images']);
  });

  test('packs pages so that each can be found again', () => {
    const file = images.pack(203, [Buffer.from('one'), Buffer.from('second')]);
    expect(file.toString('latin1')).toBe('WPG1\x00\xcb\x00\x02\x00\x00\x00\x03one\x00\x00\x00\x06second');
  });
});
