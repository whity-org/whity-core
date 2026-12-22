#!/usr/bin/env node
'use strict';

/**
 * The printed half of the render contract (WHIT-1720): prints every payload of
 * scripts/layout-payloads.js on a running renderer, reads the PDFs back, and
 * compares page counts, page sizes and where every line of text and every
 * drawn shape sits with test/layout-expectations.json.
 *
 *   RENDER_SHARED_SECRET=... node scripts/check-render-layout.js --url http://127.0.0.1:8130
 *   ... --record > test/layout-expectations.json
 *                       print what this renderer prints as the new expectation
 *   ... --pdf <name> > look.pdf
 *                       print one payload's PDF, to look at
 *
 * It never writes a file itself: what a renderer answers is not trusted input.
 *
 * Use the built IMAGE, not a local browser: its fonts are part of the layout.
 *
 * Read from the PDF, never from the page: the PDF is what a person signs and a
 * scanner reads. Positions are millimetres from the page's top left corner.
 * Text is compared by line (where it starts, where it ends, its baseline), so
 * how a PDF happens to cut a line into runs doesn't matter. The words are kept
 * only to name a line that moved.
 *
 * WHEN IT FAILS the renderer would give an existing payload another layout,
 * and an app that trusts this contract would never know. Undo it, or raise the
 * contract (src/Core/Document/Render/RenderContract.php, CURRENT and
 * OLDEST_SERVED) and record again. Chromium is not pinned, so a new browser can
 * be the cause: the message says when it changed. It is still a layout change.
 */

const fs = require('node:fs');
const path = require('node:path');

const { PAYLOADS } = require('./layout-payloads');

const EXPECTED = path.join(__dirname, '..', 'test', 'layout-expectations.json');
const MM = 25.4 / 72;
/** Millimetres. Shapes are read by machines; a line's end also carries its glyph widths. */
const TOLERANCE = { shape: 0.1, text: 0.4 };
/** Baselines closer than this are one line (mm). */
const SAME_LINE = 0.9;
/** Shapes smaller than this both ways are not compared (mm). */
const SPECK = 1;

const round = (n) => Math.round(n * 100) / 100;
const multiply = (m, n) => [
  m[0] * n[0] + m[2] * n[1], m[1] * n[0] + m[3] * n[1],
  m[0] * n[2] + m[2] * n[3], m[1] * n[2] + m[3] * n[3],
  m[0] * n[4] + m[2] * n[5] + m[4], m[1] * n[4] + m[3] * n[5] + m[5],
];

function boxOf(matrix, [x0, y0, x1, y1], pageHeight) {
  const points = [[x0, y0], [x1, y0], [x0, y1], [x1, y1]]
    .map(([x, y]) => [matrix[0] * x + matrix[2] * y + matrix[4], matrix[1] * x + matrix[3] * y + matrix[5]]);
  const xs = points.map((p) => p[0]);
  const ys = points.map((p) => pageHeight - p[1]);
  return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)].map((n) => round(n * MM));
}

/** Every painted path and image as [left, top, right, bottom], in reading order. */
async function shapesOf(page, OPS, pageHeight) {
  const { fnArray, argsArray } = await page.getOperatorList();
  const shapes = [];
  const stack = [];
  let matrix = [1, 0, 0, 1, 0, 0];
  fnArray.forEach((fn, i) => {
    const args = argsArray[i];
    if (fn === OPS.save || fn === OPS.paintFormXObjectBegin) {
      stack.push(matrix);
      if (fn === OPS.paintFormXObjectBegin && args[0]) matrix = multiply(matrix, args[0]);
    } else if (fn === OPS.restore || fn === OPS.paintFormXObjectEnd) {
      matrix = stack.pop() || matrix;
    } else if (fn === OPS.transform) {
      matrix = multiply(matrix, args);
    } else if (fn === OPS.constructPath && args[0] !== OPS.endPath && args[2]) {
      shapes.push(boxOf(matrix, args[2], pageHeight));
    } else if ([OPS.paintImageXObject, OPS.paintInlineImageXObject, OPS.paintImageMaskXObject].includes(fn)) {
      shapes.push(boxOf(matrix, [0, 0, 1, 1], pageHeight));
    }
  });
  // Leader dots and the like: hundreds of specks that say nothing a line doesn't.
  return shapes.filter(([x0, y0, x1, y1]) => x1 - x0 >= SPECK || y1 - y0 >= SPECK).sort((a, b) => a[1] - b[1] || a[0] - b[0] || a[3] - b[3] || a[2] - b[2]);
}

/** Every line of text as {y: baseline, x0, x1, text}. */
async function linesOf(page, pageHeight) {
  const { items } = await page.getTextContent();
  const lines = [];
  const runs = items
    .filter((item) => item.str && item.str.trim() !== '')
    .map((item) => ({ x: item.transform[4] * MM, y: (pageHeight - item.transform[5]) * MM, width: item.width * MM, text: item.str.trim() }))
    .sort((a, b) => a.y - b.y || a.x - b.x);
  for (const run of runs) {
    const last = lines[lines.length - 1];
    if (last && run.y - last.y < SAME_LINE) {
      last.x0 = Math.min(last.x0, run.x);
      last.x1 = Math.max(last.x1, run.x + run.width);
      last.text += ` ${run.text}`;
    } else {
      lines.push({ y: run.y, x0: run.x, x1: run.x + run.width, text: run.text });
    }
  }
  return lines.map((l) => ({ y: round(l.y), x0: round(l.x0), x1: round(l.x1), text: l.text.slice(0, 40) }));
}

async function readLayout(pdf) {
  const pdfjs = await import('pdfjs-dist/legacy/build/pdf.mjs');
  const doc = await pdfjs.getDocument({ data: new Uint8Array(pdf), useSystemFonts: false, isEvalSupported: false, verbosity: 0 }).promise;
  const pages = [];
  for (let n = 1; n <= doc.numPages; n += 1) {
    const page = await doc.getPage(n);
    const [, , width, height] = page.view;
    pages.push({ size: [round(width * MM), round(height * MM)], lines: await linesOf(page, height), shapes: await shapesOf(page, pdfjs.OPS, height) });
  }
  return pages;
}

const far = (a, b, tolerance) => a.some((n, i) => Math.abs(n - b[i]) > tolerance);

/** What differs between two layouts, in words; empty when they are the same. */
function differences(expected, actual) {
  if (expected.length !== actual.length) return [`${actual.length} pages, expected ${expected.length}`];
  const found = [];
  expected.forEach((want, p) => {
    const got = actual[p];
    const at = `page ${p + 1}`;
    if (far(want.size, got.size, TOLERANCE.shape)) found.push(`${at}: size ${got.size.join(' x ')} mm, expected ${want.size.join(' x ')}`);
    if (want.lines.length !== got.lines.length) {
      found.push(`${at}: ${got.lines.length} lines of text, expected ${want.lines.length}`);
    } else {
      want.lines.forEach((line, i) => {
        const now = got.lines[i];
        if (far([line.x0, line.x1, line.y], [now.x0, now.x1, now.y], TOLERANCE.text)) {
          found.push(`${at}: "${now.text}" is at x ${now.x0}-${now.x1}, y ${now.y} mm, expected x ${line.x0}-${line.x1}, y ${line.y}`);
        }
      });
    }
    if (want.shapes.length !== got.shapes.length) {
      found.push(`${at}: ${got.shapes.length} drawn shapes, expected ${want.shapes.length}`);
    } else {
      want.shapes.forEach((shape, i) => {
        if (far(shape, got.shapes[i], TOLERANCE.shape)) found.push(`${at}: a shape is at [${got.shapes[i].join(', ')}] mm, expected [${shape.join(', ')}]`);
      });
    }
  });
  return found;
}

function parseArgs(argv) {
  const args = { url: 'http://127.0.0.1:8130', record: false, pdf: null };
  for (let i = 2; i < argv.length; i += 1) {
    if (argv[i] === '--url') args.url = argv[(i += 1)];
    else if (argv[i] === '--pdf') args.pdf = argv[(i += 1)];
    else if (argv[i] === '--record') args.record = true;
    else throw new Error(`Unknown argument ${argv[i]}`);
  }
  return args;
}

async function print(url, { route, payload }) {
  const res = await fetch(url + route, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Render-Secret': process.env.RENDER_SHARED_SECRET || '' },
    body: JSON.stringify(payload),
  });
  if (res.status !== 200) throw new Error(`POST ${route} answered ${res.status}: ${(await res.text()).slice(0, 300)}`);
  return Buffer.from(await res.arrayBuffer());
}

/** One line and one shape per row, so a moved line is one changed row in a review. */
function serialise(record) {
  return `${JSON.stringify(record, null, 1).replace(/([[{])\s+([^[\]{}]*?)\s+([\]}])/g, (_all, open, inner, close) => open + inner.replace(/\s*\n\s*/g, ' ') + close)}\n`;
}

async function main() {
  const args = parseArgs(process.argv);
  if (args.pdf !== null) {
    if (!Object.hasOwn(PAYLOADS, args.pdf)) throw new Error(`No payload ${args.pdf}; there are ${Object.keys(PAYLOADS).join(', ')}`);
    process.stdout.write(await print(args.url, PAYLOADS[args.pdf]));
    return 0;
  }
  const health = await (await fetch(`${args.url}/health`)).json();
  const contract = health.render_contract ?? null;
  const browser = health.browser?.version ?? null;

  const layouts = {};
  for (const [name, spec] of Object.entries(PAYLOADS)) {
    layouts[name] = await readLayout(await print(args.url, spec));
  }

  // Before reading the stored file: `> layout-expectations.json` has emptied it by now.
  if (args.record) {
    process.stdout.write(serialise({ contract, browser, layouts }));
    console.error(`recorded ${Object.keys(layouts).length} layouts for contract ${contract}, Chromium ${browser}`);
    console.error('If a payload that already existed prints differently (git diff), raise the contract (RenderContract).');
    return 0;
  }

  const stored = JSON.parse(fs.readFileSync(EXPECTED, 'utf8'));
  const problems = [];
  for (const name of new Set([...Object.keys(stored.layouts), ...Object.keys(layouts)])) {
    if (!stored.layouts[name] || !layouts[name]) problems.push(`${name}: ${layouts[name] ? 'has no expectation yet' : 'is no longer printed'}`);
    else {
      const found = differences(stored.layouts[name], layouts[name]);
      problems.push(...found.slice(0, 5).map((line) => `${name}: ${line}`));
      if (found.length > 5) problems.push(`${name}: and ${found.length - 5} more`);
    }
  }

  if (stored.contract !== contract) {
    problems.unshift(`the renderer reports contract ${contract}, the expectations are for ${stored.contract}; record again after raising it`);
  }
  if (problems.length > 0) {
    console.error('What this renderer prints is not what its contract promises:');
    for (const line of problems) console.error(`  ${line}`);
    if (stored.browser !== browser) console.error(`Chromium is ${browser}; the expectations were recorded with ${stored.browser}.`);
    console.error('Undo the change, or raise RenderContract (CURRENT and OLDEST_SERVED) and record the new layout with --record.');
    return 1;
  }
  console.log(`${Object.keys(layouts).length} payloads print as contract ${contract} promises (Chromium ${browser})`);
  return 0;
}

if (require.main === module) {
  main().then((code) => { process.exitCode = code; }).catch((err) => {
    console.error(err && err.message ? err.message : err);
    process.exitCode = 1;
  });
}

module.exports = { readLayout, differences, serialise };
