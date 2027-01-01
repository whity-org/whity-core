#!/usr/bin/env node
'use strict';

/**
 * Draws labels as a 203 dpi label printer does, each dot black or white, and
 * writes them as JSON for scripts/read-label-codes.js. Two scripts because the
 * browser is in the render container and the code reader is a development tool.
 */

const { buildLabelsHtml } = require('../src/flow/labels');

const DPI = 203;
const facts = (n) => ({ type: 'facts', items: Array.from({ length: n }, (_, i) => ({ label: `Line ${i + 1}`, value: `Value ${i + 1}` })) });
const heading = (text) => ({ type: 'heading', level: 3, text });
const text = (value) => ({ type: 'paragraph', text: value });
const qr = (value, reference) => ({ type: 'qr', value, ...(reference ? { reference } : {}) });
const SHORT = 'https://example.com/c/NW-1047';
const LONG = `https://example.com/verify/${'a1b2c3d4'.repeat(8)}`;

/** name, size in mm, blocks, layout */
const CASES = [
  ['band', [80, 50], [heading('Northwind'), heading('NW-1047'), text('Olive bread'), facts(5), qr(SHORT, 'Scan for status'), { type: 'divider' }, text('Due Friday'), text('No try-in')], 'band'],
  ['band, long address', [80, 50], [heading('Northwind'), heading('NW-1047'), facts(4), qr(LONG), { type: 'divider' }, text('Due Friday')], 'band'],
  ['plain', [80, 50], [text('Olive bread'), qr(SHORT)], 'plain'],
  ['plain, far too full', [80, 50], [heading('Northwind'), facts(8), qr(SHORT)], 'plain'],
  ['only a code', [34, 34], [qr(SHORT)], 'plain'],
];

/** Runs in a page: a PNG as rows of 0 and 1. */
async function dots(png) {
  const image = new Image();
  image.src = `data:image/png;base64,${png}`;
  await image.decode();
  const canvas = Object.assign(document.createElement('canvas'), { width: image.width, height: image.height });
  const context = canvas.getContext('2d');
  context.drawImage(image, 0, 0);
  const { data } = context.getImageData(0, 0, image.width, image.height);
  return Array.from({ length: image.height }, (_, y) =>
    Array.from({ length: image.width }, (__, x) => (data[(y * image.width + x) * 4 + 1] < 128 ? '1' : '0')).join('')
  );
}

async function main() {
  const { getBrowser, shutdown } = require('../src/renderer');
  const browser = await getBrowser();
  const pictures = [];
  for (const direction of ['ltr', 'rtl']) {
    for (const [name, [widthMm, heightMm], blocks, layout] of CASES) {
      const page = await browser.newPage();
      await page.setViewport({ width: 800, height: 600, deviceScaleFactor: DPI / 96 });
      const grid = { columns: 1, rows: 1, widthMm, heightMm, gapXMm: 0, gapYMm: 0 };
      // A sheet has a least size; the label is cut out of its middle.
      const sheet = { widthMm: Math.max(50, widthMm), heightMm: Math.max(50, heightMm) };
      await page.setContent(buildLabelsHtml({ direction, sheet, grid, labels: [blocks], layout }), { waitUntil: 'load' });
      await page.waitForFunction('window.__FLOW_READY__ === true');
      const png = await (await page.$('.flow-label')).screenshot({ encoding: 'base64' });
      pictures.push({ name: `[${direction}] ${name}`, value: blocks.find((block) => block.type === 'qr').value, dotsPerMm: DPI / 25.4, rows: await page.evaluate(dots, png) });
      await page.close();
    }
  }
  await shutdown();
  process.stdout.write(JSON.stringify(pictures));
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
