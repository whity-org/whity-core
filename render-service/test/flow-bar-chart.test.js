'use strict';

/**
 * The `barChart` block (#2864): a chart on paper, as the decision register
 * says one prints. Grey bars, the one that matters in ink, the value on every
 * bar, no legend, and no colour the caller can choose.
 */

const { validateFlowPayload, normaliseFlowDocument } = require('../src/flow/document');
const { buildFlowHtml } = require('../src/flow/html');
const { MAX_BARS } = require('../src/flow/chart');

const doc = (content, extra = {}) => ({ content, ...extra });
const chart = (extra = {}) => ({
  type: 'barChart',
  title: 'Orders by branch',
  valueLabel: 'Orders',
  bars: [
    { label: 'Example Bakery Downtown', value: 40 },
    { label: 'Example Bakery Harbour', value: 10, display: '10 orders' },
    { label: 'Closed', value: 0 },
  ],
  highlight: 0,
  ...extra,
});

function body(payload) {
  const out = buildFlowHtml(normaliseFlowDocument(payload));
  return out.slice(out.indexOf('<div id="flow-source"'), out.indexOf('<div id="flow-pages">'));
}

describe('barChart validation', () => {
  test('accepts a chart with a highlighted bar', () => {
    expect(validateFlowPayload(doc([chart()]))).toBeNull();
  });

  test('accepts a chart with no highlight and no title', () => {
    expect(validateFlowPayload(doc([chart({ highlight: undefined, title: undefined })]))).toBeNull();
  });

  test.each([
    ['no bars', { bars: [] }, /must list 1-/],
    ['too many bars', { bars: Array.from({ length: MAX_BARS + 1 }, (_, i) => ({ label: `B${i}`, value: i })) }, /must list 1-/],
    ['a value that is not a number', { bars: [{ label: 'A', value: '3' }] }, /finite number/],
    ['an infinite value', { bars: [{ label: 'A', value: Infinity }] }, /finite number/],
    ['a bar with no label', { bars: [{ value: 3 }] }, /finite number/],
    ['a highlight past the last bar', { highlight: 3 }, /index of one of its bars/],
    ['a fractional highlight', { highlight: 0.5 }, /index of one of its bars/],
    ['a title that is not a string', { title: 7 }, /must be strings/],
  ])('refuses %s', (_name, extra, message) => {
    expect(validateFlowPayload(doc([chart(extra)]))).toMatch(message);
  });

  test('takes no colour: an unknown key is ignored, and nothing the caller sends reaches a style but the width', () => {
    const html = body(doc([chart({ colour: '#ff0000' })]));
    expect(html).not.toContain('#ff0000');
  });
});

describe('barChart printing', () => {
  test('is one unit the paginator keeps together, with a row per bar', () => {
    const html = body(doc([chart()]));
    expect(html).toContain('data-flow-unit="barChart" data-keep-together="1"');
    expect(html.match(/class="flow-bar-row"/g)).toHaveLength(3);
  });

  test('draws the highlighted bar in ink and every other bar grey', () => {
    const html = body(doc([chart({ highlight: 1 })]));
    expect(html.match(/flow-bar flow-bar-ink/g)).toHaveLength(1);
    const rows = html.split('class="flow-bar-row"').slice(1);
    expect(rows[1]).toContain('flow-bar-ink');
    expect(rows[0]).not.toContain('flow-bar-ink');
  });

  test('measures bars against the largest, leaving room for the value', () => {
    const html = body(doc([chart()]));
    expect(html).toContain('inline-size:80.00%');
    expect(html).toContain('inline-size:20.00%');
    expect(html).toContain('inline-size:0.00%');
  });

  test('puts the value on every bar, the caller\'s own text when given', () => {
    const html = body(doc([chart()]));
    expect(html).toContain('>40<');
    expect(html).toContain('10 orders');
    expect(html).toContain('>0<');
  });

  test('a negative value draws no bar and still prints its value', () => {
    const html = body(doc([chart({ bars: [{ label: 'Loss', value: -5 }, { label: 'Gain', value: 5 }] })]));
    expect(html).toContain('inline-size:0.00%');
    expect(html).toContain('>-5<');
  });

  test('escapes every caller string', () => {
    const html = body(doc([chart({ title: '<script>x</script>', bars: [{ label: '<b>A</b>', value: 1, display: '<i>1</i>' }] })]));
    expect(html).not.toContain('<script>');
    expect(html).not.toContain('<b>A</b>');
    expect(html).not.toContain('<i>1</i>');
  });

  test('keeps the value left to right on an Arabic page', () => {
    const html = body(doc([chart({ bars: [{ label: 'الفرع', value: 12, display: 'JOD 12.000' }] })], { direction: 'rtl' }));
    expect(html).toContain('<bdi dir="ltr">');
    expect(html).toContain('JOD 12.000');
  });

  test('ships its stylesheet, with no colour of its own', () => {
    const out = buildFlowHtml(normaliseFlowDocument(doc([chart()])));
    expect(out).toContain('.flow-bar-ink');
    const css = out.slice(out.indexOf('.flow-bar-chart {'), out.indexOf('.flow-bar-value {') + 200);
    expect(css).not.toMatch(/#[0-9a-fA-F]{3,6}\b/);
  });
});
