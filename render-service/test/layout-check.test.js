'use strict';

/** The layout check must be able to fail (WHIT-1720). Real PDFs are the render CI job's. */

const { differences } = require('../scripts/check-render-layout');
const expected = require('./layout-expectations.json');
const { PAYLOADS } = require('../scripts/layout-payloads');
const { readRenderContract } = require('../scripts/write-build-info');

const copy = () => structuredClone(expected.layouts['form-response']);

test('there is one stored layout for each payload, recorded for this contract', () => {
  expect(Object.keys(expected.layouts).sort()).toEqual(Object.keys(PAYLOADS).sort());
  expect(expected.contract).toBe(readRenderContract().render_contract);
});

test('the same layout has no differences', () => {
  expect(differences(expected.layouts['form-response'], copy())).toEqual([]);
});

test.each([
  ['a line moved down', (pages) => { pages[0].lines[3].y += 0.6; }, /is at x/],
  ['a line grew wider', (pages) => { pages[0].lines[3].x1 += 0.6; }, /is at x/],
  ['a line went', (pages) => { pages[0].lines.pop(); }, /lines of text, expected/],
  ['a shape moved', (pages) => { pages[0].shapes[5][0] += 0.2; }, /a shape is at/],
  ['a shape was added', (pages) => { pages[0].shapes.push([1, 1, 2, 2]); }, /drawn shapes, expected/],
  ['a page was added', (pages) => { pages.push(pages[0]); }, /2 pages, expected 1/],
  ['the page is another size', (pages) => { pages[0].size[1] = 279.4; }, /size/],
])('%s', (_what, change, message) => {
  const pages = copy();
  change(pages);
  expect(differences(expected.layouts['form-response'], pages).join('\n')).toMatch(message);
});
