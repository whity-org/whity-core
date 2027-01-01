'use strict';

const { judge } = require('../scripts/check-across-contracts');

const expected = { certificate: 'c', band: 'b' };
const same = (want, got) => (want === got ? [] : ['moved']);
const older = { app: 9, ordinary: 8, service: 8, ready: true };
const certificate = { name: 'certificate', needs: 8, layout: 'c' };
const band = { name: 'band', needs: 9, refused: 'Too old', reason: 'print_layout_unsupported' };

test('an older service prints the ordinary document and refuses only the new one', () => {
  expect(judge(older, [certificate, band], expected, same)).toEqual([]);
});

test('a document sent in older words prints as those words do', () => {
  const columns = { name: 'columns', needs: 10, simplified: true, layout: 's' };
  const stacked = { name: 'columns-older', needs: 8, layout: 's' };
  const both = { columns: 'c', 'columns-older': 's' };
  expect(judge(older, [columns, stacked], both, same)).toEqual([]);
  expect(judge(older, [{ ...columns, layout: 'c' }, stacked], both, same).join()).toMatch(/the older way: moved/);
  expect(judge({ ...older, service: 10 }, [columns, stacked], both, same).join()).toMatch(/though 10 is enough/);
  expect(judge(older, [columns], { columns: 'c' }, same).join()).toMatch(/no "columns-older"/);
});

test.each([
  ['an app that refuses the service altogether', { ...older, ready: false, why: 'too old' }, [certificate, band], /EVERY document/],
  ['an ordinary document that moved', older, [{ ...certificate, layout: 'x' }, band], /certificate: moved/],
  ['an ordinary document that is refused', older, [{ name: 'certificate', needs: 8, refused: 'no' }, band], /8 is enough/],
  ['an ordinary document that failed', older, [{ name: 'certificate', needs: 8, failed: 'HTTP 500' }, band], /HTTP 500/],
  ['a document that was never printed', older, [band], /certificate: was never printed/],
  ['a new kind of document an older service printed wrongly', older, [certificate, { name: 'band', needs: 9, layout: 'b' }], /was taken from a service on 8/],
  ['a refusal with no reason', older, [certificate, { ...band, reason: 'print_rejected' }], /without a reason/],
])('catches %s', (_what, sides, prints, message) => {
  expect(judge(sides, prints, expected, same).join('\n')).toMatch(message);
});
