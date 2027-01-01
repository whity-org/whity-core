#!/usr/bin/env node
'use strict';

/**
 * Checks, in a REAL Chromium, that a label never loses its code (WHIT-2317).
 *
 * Jest has no layout, so only a browser can prove it. For labels that fit, are
 * too full, and are far too full, in both directions, it asserts that every
 * code lies whole inside its label, that no text is under 8.5pt, that a label
 * which fits is left as it was, and that one which loses lines is counted.
 *
 * Usage: node scripts/check-labels-fit.js
 */

const { buildLabelsHtml } = require('../src/flow/labels');
const { MIN_TEXT_PT } = require('../src/flow/label-fit');

const facts = (n) => ({ type: 'facts', items: Array.from({ length: n }, (_, i) => ({ label: `Line ${i + 1}`, value: `Value ${i + 1}` })) });
const text = (value) => ({ type: 'paragraph', text: value });
const qr = { type: 'qr', value: 'https://example.com/c/NW-1047' };
const bar = (value) => ({ type: 'barcode', symbology: 'code128', value });

const band = (foot) => [{ type: 'heading', level: 3, text: 'Northwind' }, { type: 'heading', level: 3, text: 'NW-1047' }, foot];

/** name, size, blocks, whether it is made to fit, how many lose something, the layout, words that must stay */
const CASES = [
  ['fits', [63.5, 38.1], [text('Example Bakery'), bar('SKU-1')], false, 0],
  ['tight', [80, 50], [{ type: 'heading', level: 3, text: 'Northwind NW-1047' }, text('Crown 24'), facts(4), qr, text('Due Friday')], true, 0],
  ['too wide', [80, 50], [facts(6), qr], true, 0],
  ['far too full', [80, 50], [{ type: 'heading', level: 3, text: 'Northwind NW-1047' }, facts(6), facts(6), qr], true, 1],
  ['band', [80, 50], [...band(text('Olive bread')), facts(4), qr, { type: 'divider' }, text('Due Friday'), text('No try-in')], true, 0, 'band', ['Northwind', 'NW-1047', 'Value 4', 'Due Friday', 'No try-in']],
  ['band, far too full', [80, 50], [...band(facts(6)), facts(6), qr, { type: 'divider' }, text('Due Friday')], true, 1, 'band', ['Northwind', 'NW-1047', 'Due Friday']],
  ['band, barcode', [63.5, 50], [...band(facts(2)), bar('NW-1047')], false, 0, 'band', ['NW-1047', 'Value 2']],
  ['code last, small label', [50, 25], [text('Example Bakery'), text('$12.00'), bar('NW-1047')], true, 0],
];

/** Runs in the page. */
function measure() {
  const body = document.querySelector('.flow-label-body');
  const box = body.getBoundingClientRect();
  const sizes = [];
  const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT, null);
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    if (n.data.trim() !== '' && n.parentElement.getClientRects().length > 0) sizes.push(parseFloat(getComputedStyle(n.parentElement).fontSize) * 0.75);
  }
  return {
    lost: window.__FLOW_RESULT__.clipped,
    fitted: body.classList.contains('flow-fit'),
    smallest: Math.min(...sizes),
    // What a person can read: words drawn inside the label, not only in the page.
    words: Array.from(body.querySelectorAll('*'))
      .filter((el) => el.children.length === 0 && el.textContent.trim() !== '')
      .filter((el) => { const r = el.getBoundingClientRect(); return r.height > 0 && r.bottom <= box.bottom + 1 && r.right <= box.right + 1 && r.left >= box.left - 1; })
      .map((el) => el.textContent.trim()),
    codes: Array.from(body.querySelectorAll('.flow-qr-code svg, .flow-barcode-code svg'), (svg) => {
      const r = svg.getBoundingClientRect();
      return r.width > 20 && r.height > 20 && r.left >= box.left - 1 && r.right <= box.right + 1 && r.top >= box.top - 1 && r.bottom <= box.bottom + 1;
    }),
  };
}

async function main() {
  const { getBrowser, shutdown } = require('../src/renderer');
  const browser = await getBrowser();
  const failures = [];
  for (const direction of ['ltr', 'rtl']) {
    for (const [name, [widthMm, heightMm], blocks, fitted, lost, layout, words = []] of CASES) {
      const page = await browser.newPage();
      await page.setContent(
        buildLabelsHtml({ direction, sheet: { widthMm: 100, heightMm: 60 }, grid: { columns: 1, rows: 1, widthMm, heightMm, gapXMm: 0, gapYMm: 0 }, labels: [blocks], ...(layout ? { layout } : {}) }),
        { waitUntil: 'load' }
      );
      await page.waitForFunction('window.__FLOW_READY__ === true');
      const got = await page.evaluate(measure);
      await page.close();
      const tag = `[${direction}] ${name}`;
      if (got.codes.length === 0 || got.codes.includes(false)) failures.push(`${tag}: a code is missing, cut or too small`);
      if (got.smallest < MIN_TEXT_PT - 0.05) failures.push(`${tag}: text of ${got.smallest.toFixed(1)}pt`);
      if (got.fitted !== fitted) failures.push(`${tag}: ${got.fitted ? 'was changed though it fits' : 'was not made to fit'}`);
      for (const word of words) if (!got.words.some((seen) => seen.includes(word))) failures.push(`${tag}: "${word}" can't be read`);
      if (got.lost !== lost) failures.push(`${tag}: ${got.lost} counted as too full, expected ${lost}`);
    }
  }
  await shutdown();
  if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
  }
  console.log(`labels: ${CASES.length * 2} checked, every code whole`);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
