'use strict';

/**
 * A finished PDF as pictures of its pages (WHIT-2155), for a printer that can't
 * read a PDF: an office printer behind Whity Runner, or a till's receipt printer.
 *
 * pdf.js draws the pages on a canvas inside the same locked Chromium page as
 * every render (lockDownPage), so a hostile PDF meets no native reader and no
 * network. It changes nothing about how a PDF is made.
 *
 * The answer is one file ({@link pack}), read by whity-desktop
 * `crates/runner/src/pages.rs`:
 *
 *   "WPG1", dots an inch (2 bytes), number of pages (2 bytes), then for each
 *   page its length (4 bytes) and a PNG. Numbers are big-endian.
 */

const fs = require('node:fs');
const path = require('node:path');

const { getBrowser, lockDownPage } = require('./renderer');

const CONTENT_TYPE = 'application/vnd.whity.pages';
const MIN_DPI = 72;
const MAX_DPI = 300;
const MAX_PAGES = 50;
/** One side of a page in dots. A0 at 300 dpi would take a gigabyte. */
const MAX_SIDE = 8000;
const TIMEOUT_MS = Number(process.env.RENDER_IMAGES_TIMEOUT_MS || 60000);

/** A PDF this service won't draw, in words for the caller. */
class ImagesRefused extends Error {
  constructor(message) {
    super(message);
    this.name = 'ImagesRefused';
  }
}

let cachedHtml = null;

/** The reader and its worker, in one page: nothing is fetched. */
function pageHtml() {
  if (cachedHtml === null) {
    const folder = path.dirname(require.resolve('pdfjs-dist/package.json'));
    const script = (name) =>
      `<script type="module">${fs.readFileSync(path.join(folder, 'legacy', 'build', name), 'utf8').replace(/<\/script/gi, '<\\/script')}</script>`;
    cachedHtml = `<!doctype html><meta charset="utf-8"><body>${script('pdf.worker.min.mjs')}${script('pdf.min.mjs')}</body>`;
  }
  return cachedHtml;
}

/* c8 ignore start: these two run inside Chromium. */
async function openInPage(base64) {
  const bytes = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
  window.pdf = await globalThis.pdfjsLib.getDocument({
    data: bytes,
    isEvalSupported: false,
    enableXfa: false,
    useSystemFonts: true,
  }).promise;
  return window.pdf.numPages;
}

async function drawInPage({ number, dpi, trim, maxSide }) {
  const page = await window.pdf.getPage(number);
  const viewport = page.getViewport({ scale: dpi / 72 });
  const width = Math.round(viewport.width);
  const height = Math.round(viewport.height);
  if (width < 1 || height < 1 || width > maxSide || height > maxSide) return null;
  let canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  await page.render({ canvas, viewport, background: '#fff', intent: 'print' }).promise;
  if (trim) {
    // A roll has no page end: what is below the last mark is not paper.
    const dots = new Uint32Array(canvas.getContext('2d').getImageData(0, 0, width, height).data.buffer);
    let last = dots.length - 1;
    while (last >= 0 && dots[last] === 0xffffffff) last -= 1;
    const cut = document.createElement('canvas');
    cut.width = width;
    cut.height = Math.max(1, Math.floor(last / width) + 1);
    cut.getContext('2d').drawImage(canvas, 0, 0);
    canvas = cut;
  }
  page.cleanup();
  return { png: canvas.toDataURL('image/png').split(',')[1], widthMm: (viewport.width / dpi) * 25.4 };
}
/* c8 ignore stop */

function pack(dpi, pages) {
  const head = Buffer.alloc(8);
  head.write('WPG1', 0, 'latin1');
  head.writeUInt16BE(dpi, 4);
  head.writeUInt16BE(pages.length, 6);
  return Buffer.concat([
    head,
    ...pages.flatMap((page) => {
      const length = Buffer.alloc(4);
      length.writeUInt32BE(page.length);
      return [length, page];
    }),
  ]);
}

/**
 * @param {Buffer} pdf
 * @param {{dpi: number, trim: boolean, signal?: AbortSignal}} options trim: cut the empty end off each page (a roll)
 * @returns {Promise<{file: Buffer, pages: number, widthMm: number}>} widthMm: of the widest page
 */
async function renderPdfToImages(pdf, { dpi, trim, signal }) {
  const browser = await getBrowser();
  const context = await browser.createBrowserContext();
  const close = () => context.close().catch(() => {});
  // A PDF that keeps the reader busy for ever ends with its page.
  const timer = setTimeout(close, TIMEOUT_MS);
  try {
    if (signal) {
      signal.throwIfAborted();
      signal.addEventListener('abort', close, { once: true });
    }
    const page = await context.newPage();
    await lockDownPage(page);
    await page.setContent(pageHtml(), { waitUntil: 'load' });
    let count;
    try {
      count = await page.evaluate(openInPage, pdf.toString('base64'));
    } catch (err) {
      if (/PasswordException|InvalidPDFException|No password|Invalid PDF/i.test(String(err))) {
        throw new ImagesRefused('This PDF cannot be read');
      }
      throw err;
    }
    if (count < 1 || count > MAX_PAGES) {
      throw new ImagesRefused(`This PDF has ${count} pages; at most ${MAX_PAGES} can be printed in one go`);
    }
    const pages = [];
    let widthMm = 0;
    for (let number = 1; number <= count; number += 1) {
      // One after the other: a page at 300 dpi takes 35 MB while it is drawn.
      // eslint-disable-next-line no-await-in-loop
      const drawn = await page.evaluate(drawInPage, { number, dpi, trim, maxSide: MAX_SIDE });
      if (drawn === null) throw new ImagesRefused(`Page ${number} is too large to print`);
      pages.push(Buffer.from(drawn.png, 'base64'));
      widthMm = Math.max(widthMm, drawn.widthMm);
    }
    return { file: pack(dpi, pages), pages: count, widthMm };
  } finally {
    clearTimeout(timer);
    if (signal) signal.removeEventListener('abort', close);
    await close();
  }
}

/** What the query asks for, or null when it makes no sense. */
function readOptions(query) {
  const dpi = Number(query.dpi);
  if (!Number.isInteger(dpi) || dpi < MIN_DPI || dpi > MAX_DPI || !['0', '1', undefined].includes(query.trim)) return null;
  return { dpi, trim: query.trim === '1' };
}

module.exports = { renderPdfToImages, readOptions, pack, ImagesRefused, CONTENT_TYPE };
