'use strict';

/** The small credit at the foot of every page (`credit`, WHIT-2156). */

const { validateFlowPayload, normaliseFlowDocument } = require('../src/flow/document');
const { buildFlowHtml } = require('../src/flow/html');

const doc = (extra) => ({ content: [{ type: 'paragraph', text: 'Hello' }], ...extra });

test('is one short piece of text, or left out', () => {
  expect(validateFlowPayload(doc({}))).toBeNull();
  expect(validateFlowPayload(doc({ credit: 'whity.dev' }))).toBeNull();
  for (const wrong of ['', '  ', 7, null, 'a'.repeat(41)]) {
    expect(validateFlowPayload(doc({ credit: wrong }))).toBe('"credit" must be 1-40 characters');
  }
});

test('reaches the page as data, never as markup', () => {
  expect(normaliseFlowDocument(doc({})).credit).toBe('');
  expect(normaliseFlowDocument(doc({ credit: ' whity.dev ' })).credit).toBe('whity.dev');
  expect(buildFlowHtml(normaliseFlowDocument(doc({ credit: 'whity.dev' })))).toContain('"credit":"whity.dev"');
  expect(buildFlowHtml(normaliseFlowDocument(doc({ credit: '</script><b>x</b>' })))).not.toContain('</script><b>');
});
