'use strict';

/**
 * WHIT-1708: the blocks, bands and theme keys that print a form response like
 * the organisation's own paper form. A document that uses none of them must
 * come out as it did.
 */

const { validateFlowPayload, normaliseFlowDocument } = require('../src/flow/document');
const { buildFlowHtml } = require('../src/flow/html');

const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
const row = (cells, extra = {}) => ({ type: 'paperRow', cells, ...extra });
const answer = (...paragraphs) => ({ kind: 'answer', paragraphs });
const check = (content, extra = {}) => validateFlowPayload({ content, ...extra });
const body = (content, extra = {}) => {
  const payload = { content, ...extra };
  expect(validateFlowPayload(payload)).toBeNull();
  const html = buildFlowHtml(normaliseFlowDocument(payload));
  return html.slice(html.indexOf('</style>'));
};

describe('paper blocks', () => {
  it('prints a row of cells, its text escaped and isolated', () => {
    const html = body([row([{ kind: 'head', number: '1.1', text: '<b>Name</b>', guidance: 'As registered' }], { keepWithNext: true }), row([answer('Sunrise & Co ' + 'bakes bread '.repeat(60))])]);
    expect(html).toContain('&lt;b&gt;Name&lt;/b&gt;');
    expect(html).toContain('Sunrise &amp; Co');
    expect(html).toContain('data-flow-chain="1"');
    expect(html).toContain('data-flow-splits="1"');
  });

  it('refuses what it cannot draw', () => {
    expect(check([row([])])).toMatch(/cells/);
    expect(check([row([{ kind: 'picture' }])])).not.toBeNull();
    expect(check([row([{ kind: 'box', chosen: 'yes' }])])).not.toBeNull();
    expect(check([{ type: 'paperTable', columns: [{ text: 'A' }, { text: 'B' }], rows: [[answer('x')]] }])).toMatch(/one cell for each column/);
    expect(check([{ type: 'officeBox', label: 'Office use only', rows: [] }])).not.toBeNull();
  });

  it('prints a rich cell: bold, small, an answer and tick boxes in one line', () => {
    const rich = { kind: 'rich', look: 'text', paragraphs: [{ runs: [{ chosen: true }, { text: 'Other: ', bold: true }, { text: '<i>rye</i>', answer: true }] }, { bullet: true, runs: [{ text: 'Keep it dry', small: true }] }] };
    const html = body([row([rich])]);
    expect(html).toContain('class="pf-b"');
    expect(html).toContain('&lt;i&gt;rye&lt;/i&gt;');
    expect(html).toMatch(/class="pf-a" dir="auto"/);
    expect(html).toMatch(/class="pf-li pf-fine"/);
    expect(html).toContain('data-keep-together="1"');
    const long = { kind: 'rich', look: 'answer', paragraphs: [{ runs: [{ text: 'bakes bread '.repeat(60), answer: true }] }] };
    expect(body([row([long])])).toContain('data-flow-splits="1"');
    expect(check([row([{ ...rich, look: 'red' }])])).toMatch(/look/);
    expect(check([row([{ ...rich, paragraphs: [{ runs: [{ text: 'x', chosen: true }] }] }])])).toMatch(/paragraphs/);
  });

  it('prints several rows beside one label, one level deep', () => {
    const stack = { kind: 'stack', width: 70, rows: [[answer('Brand'), answer('Hot')], [answer('Size'), answer('Big')]] };
    const html = body([row([{ kind: 'label', width: 30, text: 'Oven' }, stack])]);
    expect(html.match(/class="pf-in"/g)).toHaveLength(2);
    expect(check([row([{ kind: 'stack', rows: [] }])])).toMatch(/rows/);
    expect(check([row([{ kind: 'stack', rows: [[stack]] }])])).not.toBeNull();
  });

  it('repeats a table\'s heading on the page it goes on to', () => {
    const html = body([{ type: 'paperTable', columns: [{ text: 'Item' }, { text: 'Yes' }], rows: [[{ kind: 'text', paragraphs: ['Flour'] }, { kind: 'box', chosen: true }]] }]);
    expect(html).toMatch(/data-flow-continued="[^"]*Item/);
  });
});

describe('official bands', () => {
  const header = { layout: 'official', startName: 'Northwind', endName: 'نورث ويند', department: 'Purchasing', logo: { src: PNG, alt: 'Logo' } };
  const footer = { layout: 'official', lines: ['F-1, Rev. b'], page: '{{page}}-{{pages}}', marks: [{ src: PNG, alt: 'ISO' }], qr: { value: 'https://app.example/verify/abc', caption: 'Scan to verify' }, stamp: { src: PNG, alt: 'Stamp' } };

  it('carries the names, the control lines, the code and the stamp', () => {
    const html = body([row([answer('x')])], { header, footer });
    for (const part of ['Northwind', 'Purchasing', 'F-1, Rev. b', 'Scan to verify', '{{page}}-{{pages}}', 'pf-stamp']) expect(html).toContain(part);
  });

  it('embeds its images and never fetches one', () => {
    expect(check([row([answer('x')])], { header: { ...header, logo: { src: 'https://example.com/a.png' } } })).not.toBeNull();
    expect(check([row([answer('x')])], { footer: { ...footer, stamp: { src: 'https://example.com/a.png' } } })).not.toBeNull();
    expect(check([row([answer('x')])], { footer: { ...footer, lines: ['a', 'b', 'c', 'd'] } })).not.toBeNull();
  });
});

describe('the theme and the cover', () => {
  it('takes a serif face and the answers\' own colour and style', () => {
    const html = body([row([answer('x')])], { theme: { face: 'serif', answerStyle: 'italic', answerColor: '#0070C0', fillColor: '#DFDFDF' } });
    expect(html).toMatch(/class="[^"]*flow-serif/);
    expect(html).toContain('flow-answers-italic');
    expect(check([row([answer('x')])], { theme: { face: 'comic' } })).not.toBeNull();
    expect(check([row([answer('x')])], { theme: { answerColor: 'blue' } })).not.toBeNull();
  });

  it('draws a document that is no form as a grid', () => {
    const html = body([{ type: 'table', columns: ['Item'], rows: [['Flour']] }], { theme: { grid: true } });
    expect(html).toMatch(/class="[^"]*flow-grid/);
    expect(check([{ type: 'paragraph', text: 'x' }], { theme: { grid: 'yes' } })).toMatch(/grid/);
  });

  it('gives a cover official bands of its own', () => {
    const content = [{ type: 'paragraph', text: 'x' }, { type: 'pageBreak' }, { type: 'paragraph', text: 'y' }];
    const bands = { coverHeader: { layout: 'official', startName: 'Northwind' }, coverFooter: { layout: 'official', lines: ['C-1'], page: '{{page}}-{{pages}}' } };
    expect(body(content, { coverPages: 1, ...bands })).toContain('C-1');
    expect(normaliseFlowDocument({ content, ...bands }).coverHeader).toBeNull();
    expect(check(content, { coverPages: 1, coverHeader: { start: 'Northwind' } })).toMatch(/coverHeader/);
    expect(check(content, { coverPages: 1, coverFooter: { ...bands.coverFooter, lines: ['a', 'b', 'c', 'd'] } })).toMatch(/coverFooter/);
  });

  it('leaves a document without them as it was', () => {
    const html = body([{ type: 'paragraph', text: 'Hello' }]);
    expect(html).not.toMatch(/<(body|div|html)[^>]*(flow-serif|flow-answers|pf-)/);
    expect(html).toContain('"coverMargin":null');
  });

  it('gives a cover its own margins only when there is a cover', () => {
    const cover = { coverMargin: { topMm: 22, bottomMm: 22 } };
    expect(normaliseFlowDocument({ content: [{ type: 'paragraph', text: 'x' }], ...cover }).coverMargin).toBeNull();
    expect(normaliseFlowDocument({ content: [{ type: 'paragraph', text: 'x' }], coverPages: 1, ...cover }).coverMargin).toEqual({ top: 22, bottom: 22 });
    expect(check([{ type: 'paragraph', text: 'x' }], { coverMargin: { topMm: 1 } })).toMatch(/coverMargin/);
  });
});
