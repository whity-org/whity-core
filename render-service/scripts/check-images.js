'use strict';

/**
 * Real Chromium: a PDF this service makes, and the pictures it makes of it
 * (src/images.js, WHIT-2155). Run inside the render image:
 *
 *   node scripts/check-images.js [folder to keep the pictures in]
 */

const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { getBrowser, shutdown } = require('../src/renderer');
const { renderPdfToImages, ImagesRefused } = require('../src/images');

async function pdf(html, size) {
  const browser = await getBrowser();
  const page = await browser.newPage();
  await page.setContent(html);
  const bytes = Buffer.from(await page.pdf({ ...size, printBackground: true, margin: { top: 0, right: 0, bottom: 0, left: 0 } }));
  await page.close();
  return bytes;
}

/** The PNGs in a packed file, with the size each names. */
function unpack(file) {
  assert.strictEqual(file.toString('latin1', 0, 4), 'WPG1');
  const pages = [];
  let at = 8;
  for (let n = file.readUInt16BE(6); n > 0; n -= 1) {
    const length = file.readUInt32BE(at);
    const png = file.subarray(at + 4, at + 4 + length);
    assert.strictEqual(png.toString('latin1', 1, 4), 'PNG');
    pages.push({ png, width: png.readUInt32BE(16), height: png.readUInt32BE(20) });
    at += 4 + length;
  }
  assert.strictEqual(at, file.length);
  return pages;
}

async function main() {
  const keep = process.argv[2];
  const save = (name, png) => keep && fs.writeFileSync(path.join(keep, name), png);

  const roll = await pdf('<body style="margin:4mm;font:14px sans-serif"><p>Example Bakery</p><p dir="rtl">مخبز المثال</p><div style="height:20mm;background:#000"></div>', { width: '80mm', height: '600mm' });
  const receipt = await renderPdfToImages(roll, { dpi: 203, trim: true });
  const [slip] = unpack(receipt.file);
  save('receipt.png', slip.png);
  assert.strictEqual(Math.round(receipt.widthMm), 80);
  assert.ok(Math.abs(slip.width - 639) <= 2, `width ${slip.width}`);
  assert.ok(slip.height > 200 && slip.height < 500, `the empty end is cut off: ${slip.height}`);

  const pages = await pdf('<h1>One</h1><h1 style="break-before:page;color:#c00">Two</h1>', { format: 'A4' });
  const office = await renderPdfToImages(pages, { dpi: 300, trim: false });
  const sheets = unpack(office.file);
  assert.strictEqual(sheets.length, 2);
  assert.ok(sheets.every((s) => Math.abs(s.width - 2480) <= 8 && Math.abs(s.height - 3508) <= 8), sheets.map((s) => `${s.width}x${s.height}`).join());
  save('page.png', sheets[1].png);

  await assert.rejects(renderPdfToImages(Buffer.from('%PDF-1.4 nothing'), { dpi: 203, trim: false }), ImagesRefused);
  const many = await pdf('<p style="break-after:page">x</p>'.repeat(60), { format: 'A4' });
  await assert.rejects(renderPdfToImages(many, { dpi: 72, trim: false }), /at most 50/);
  const huge = await pdf('x', { width: '3000mm', height: '3000mm' });
  await assert.rejects(renderPdfToImages(huge, { dpi: 300, trim: false }), /too large/);
  // eslint-disable-next-line no-console
  console.log('images: a receipt, an office document and three refusals are right');
}

main().then(shutdown, async (error) => {
  // eslint-disable-next-line no-console
  console.error(error);
  await shutdown();
  process.exitCode = 1;
});
