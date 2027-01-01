'use strict';

const { validateFlowPayload, normaliseFlowDocument } = require('../src/flow/document');
const { validateLabelsPayload } = require('../src/flow/labels');
const { buildFlowHtml } = require('../src/flow/html');

const text = (words) => ({ type: 'paragraph', text: words });
const pair = (first, second) => ({ type: 'columns', columns: [first, second] });
const doc = (content, extra = {}) => ({ direction: 'ltr', page: { preset: 'a4' }, content, ...extra });
const source = (payload) => buildFlowHtml(normaliseFlowDocument(payload)).split('<div id="flow-source" aria-hidden="true">')[1].split('<div id="flow-pages">')[0];
const svg = (inner) => `data:image/svg+xml;base64,${Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg">${inner}</svg>`).toString('base64')}`;

describe('two columns (contract 10)', () => {
  test('stand side by side on A4, the first one first', () => {
    const payload = doc([pair([text('One')], [text('Two')])]);
    expect(validateFlowPayload(payload)).toBeNull();
    expect(source(payload)).toMatch(/flow-columns.*flow-column">.*One.*flow-column">.*Two/s);
  });

  test.each([
    ['a till roll', { page: { widthMm: 80, heightMm: 200, margin: { leftMm: 4, rightMm: 4 } } }, [text('Two')]],
    ['large print on A5', { page: { preset: 'a5', margin: { leftMm: 16, rightMm: 16 } }, theme: { largePrint: true } }, [text('Two')]],
    ['a table with more columns than fit', {}, [{ type: 'table', rows: [['1', '2', '3', '4', '5', '6']] }]],
  ])('go one under the other on %s', (_what, extra, second) => {
    const payload = doc([pair([text('One')], second)], extra);
    expect(validateFlowPayload(payload)).toBeNull();
    expect(source(payload)).not.toContain('flow-columns');
    expect(source(payload)).toBe(source(doc([text('One'), ...second], extra)));
  });

  test('pictures and tables inside are numbered with the rest', () => {
    const figure = { type: 'figure', src: svg('<path/>'), caption: 'A picture' };
    const { index } = normaliseFlowDocument(doc([figure, pair([figure], [figure])]));
    expect(index.figures.map((f) => f.number)).toEqual(['1', '2', '3']);
  });

  test.each([
    ['three columns', { type: 'columns', columns: [[text('1')], [text('2')], [text('3')]] }, /two lists/],
    ['nothing at all', pair([], []), /at least one/],
    ['columns in a column', pair([pair([text('1')], [])], []), /columns\[0\]\[0\].type/],
    ['a page break', pair([text('1')], [{ type: 'pageBreak' }]), /columns\[1\]\[0\].type/],
    ['a picture from outside', pair([text('1')], [text('2'), { type: 'figure', src: 'https://example.com/a.svg' }]), /content\[0\].columns\[1\]\[1\].src/],
    ['a page as a picture', pair([{ type: 'figure', src: 'data:text/html;base64,PHNjcmlwdD4=' }], []), /columns\[0\]\[0\].src/],
  ])('refuses %s', (_what, block, message) => {
    expect(validateFlowPayload(doc([block]))).toMatch(message);
  });

  test('a drawing that holds a script is only ever a picture', () => {
    const src = svg('<script>document.title="x"</script><image href="https://example.com/a.png"/>');
    const html = source(doc([pair([{ type: 'figure', src }], [])]));
    expect(html).toContain(`<img src="${src}"`);
    expect(html).not.toContain('example.com');
  });

  test('a label has none', () => {
    const labels = { direction: 'ltr', sheet: { preset: 'a4' }, grid: { columns: 1, rows: 1, widthMm: 90, heightMm: 60, gapXMm: 0, gapYMm: 0 } };
    expect(validateLabelsPayload({ ...labels, labels: [[text('1')]] })).toBeNull();
    expect(validateLabelsPayload({ ...labels, labels: [[pair([text('1')], [])]] })).not.toBeNull();
  });
});

describe('a code in the letterhead (contract 10)', () => {
  const head = (extra) => doc([{ type: 'letterhead', start: { name: 'Example Bakery' }, end: { title: 'Job order' }, ...extra }]);

  test('prints after the title, with its words', () => {
    const payload = head({ qr: { value: 'https://example.com/1', caption: 'Scan for status' } });
    expect(validateFlowPayload(payload)).toBeNull();
    expect(source(payload)).toMatch(/Job order.*flow-letterhead-code-box"><svg.*Scan for status/s);
  });

  test('refuses an empty or long one, and the other letterheads', () => {
    expect(validateFlowPayload(head({ qr: { value: '' } }))).toMatch(/qr.value/);
    expect(validateFlowPayload(head({ qr: { value: 'x'.repeat(513) } }))).toMatch(/qr.value/);
    expect(validateFlowPayload(head({ qr: { value: 'x', caption: 'x'.repeat(61) } }))).toMatch(/caption/);
    expect(validateFlowPayload(head({ layout: 'centred', qr: { value: 'x' } }))).toMatch(/ordinary letterhead/);
  });
});
