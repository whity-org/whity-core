/**
 * Formatting in team chat (design section 47 §3, WHIT-1492).
 *
 * What would go wrong unnoticed: sums and file names losing their stars and
 * underscores, a web address that swallows the full stop after it, an address
 * that is not a web address becoming a link, and words lost from a message
 * whose marks were never closed.
 */

import { parseChatBlocks, parseChatInline, plainChatText, type ChatInline } from '@/lib/chat-format';

const shape = (nodes: ChatInline[]): unknown[] =>
  nodes.map((n) => ('children' in n ? [n.type, ...shape(n.children)] : n.type === 'text' ? n.text : n.type === 'link' ? ['link', n.href] : [n.type, n.text]));
const inline = (text: string, names?: string[]) => shape(parseChatInline(text, names));

test('bold, italic, struck and code', () => {
  expect(inline('the *oven* is _hot_, ~cold~ and `on`')).toEqual(['the ', ['bold', 'oven'], ' is ', ['italic', 'hot'], ', ', ['strike', 'cold'], ' and ', ['code', 'on']]);
  expect(inline('**both** ways')).toEqual([['bold', 'both'], ' ways']);
  expect(inline('*really _very_ hot*')).toEqual([['bold', 'really ', ['italic', 'very'], ' hot']]);
  expect(inline('الفرن *جاهز* الآن')).toEqual(['الفرن ', ['bold', 'جاهز'], ' الآن']);
});

test.each(['2*3*4', 'order_list_final.xlsx', '5 * 3 * 2', '*not closed', 'a ~ b ~ c', '**', '``', '* one\n* two', '~100 to ~200'])('%s stays as typed', (text) => {
  expect(inline(text)).toEqual([text]);
});

test('marks inside code are not read', () => {
  expect(inline('run `a *b* c`')).toEqual(['run ', ['code', 'a *b* c']]);
});

test('web addresses, without the punctuation around them', () => {
  expect(inline('See https://whity.dev/a_b_c?x=1. Thanks')).toEqual(['See ', ['link', 'https://whity.dev/a_b_c?x=1'], '. Thanks']);
  expect(inline('(https://whity.dev)')).toEqual(['(', ['link', 'https://whity.dev'], ')']);
  expect(inline('https://en.wikipedia.org/wiki/Oven_(tool)')).toEqual([['link', 'https://en.wikipedia.org/wiki/Oven_(tool)']]);
  expect(inline('*https://whity.dev*')).toEqual([['bold', ['link', 'https://whity.dev']]]);
  expect(inline('انظر https://whity.dev، شكرًا')).toEqual(['انظر ', ['link', 'https://whity.dev'], '، شكرًا']);
});

test.each(['javascript:alert(1)', 'data:text/html,x', 'https://', 'ftp://files'])('%s is not a link', (text) => {
  expect(JSON.stringify(inline(text))).not.toContain('"link"');
});

test('a mention keeps its name, inside bold too', () => {
  expect(inline('*ask @Awss Haddad*', ['@Awss Haddad', '@Awss'])).toEqual([['bold', 'ask ', ['mention', '@Awss Haddad']]]);
});

test('quotes, lists and code blocks', () => {
  expect(parseChatBlocks('Hello\n> one\n> two\n- a\n- b\nBye')).toEqual([
    { type: 'text', text: 'Hello' },
    { type: 'quote', text: 'one\ntwo' },
    { type: 'list', items: ['a', 'b'] },
    { type: 'text', text: 'Bye' },
  ]);
  expect(parseChatBlocks('Try\n```\n- not a *list*\n  x\n```\nok')).toEqual([
    { type: 'text', text: 'Try' },
    { type: 'code', text: '- not a *list*\n  x' },
    { type: 'text', text: 'ok' },
  ]);
  expect(parseChatBlocks('a\n\nb')).toEqual([{ type: 'text', text: 'a\n\nb' }]);
});

test('a code block that was never closed loses nothing', () => {
  expect(parseChatBlocks('see ```x')).toEqual([{ type: 'text', text: 'see ```x' }]);
  expect(parseChatBlocks('```a``` and ```b')).toEqual([
    { type: 'code', text: 'a' },
    { type: 'text', text: ' and ```b' },
  ]);
});

test('the words alone, on one line', () => {
  expect(plainChatText('*Oven 2* is fixed\n- `on`\n- see https://whity.dev')).toBe('Oven 2 is fixed on see https://whity.dev');
});
