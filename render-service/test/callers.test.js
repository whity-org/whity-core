'use strict';

/** Several apps on one renderer: whose secret is whose (WHIT-1720). */

const { readCallers } = require('../src/callers');

const A = 'a'.repeat(32);
const B = 'b'.repeat(40);
const C = 'c'.repeat(64);

test('one RENDER_SHARED_SECRET works as before, under the name default', () => {
  const callers = readCallers({ RENDER_SHARED_SECRET: A });
  expect(callers.names).toEqual(['default']);
  expect(callers.identify(A)).toBe('default');
  expect(callers.identify(B)).toBeNull();
  expect(callers.problems).toEqual([]);
});

test('each app is known by its own secret, beside the single one or without it', () => {
  const callers = readCallers({ RENDER_SHARED_SECRET: A, RENDER_SHARED_SECRETS: `northwind:${B},\n sunrise:${C}\n` });
  expect(callers.names).toEqual(['default', 'northwind', 'sunrise']);
  expect(callers.identify(B)).toBe('northwind');
  expect(callers.identify(C)).toBe('sunrise');
  expect(readCallers({ RENDER_SHARED_SECRETS: `sunrise:${C}` }).identify(A)).toBeNull();
});

test('a name listed twice accepts its old and new secret while one is changed', () => {
  const callers = readCallers({ RENDER_SHARED_SECRETS: `northwind:${A},northwind:${B},sunrise:${C}` });
  expect(callers.names).toEqual(['northwind', 'sunrise']);
  expect([callers.identify(A), callers.identify(B)]).toEqual(['northwind', 'northwind']);
});

test('nothing, or nothing usable, accepts nobody', () => {
  for (const env of [{}, { RENDER_SHARED_SECRET: 'short' }, { RENDER_SHARED_SECRETS: 'northwind:short' }, { RENDER_SHARED_SECRETS: ' , \n' }]) {
    const callers = readCallers(env);
    expect(callers.names).toEqual([]);
    for (const guess of ['', 'short', undefined, null, [], A]) expect(callers.identify(guess)).toBeNull();
  }
});

test('an entry that cannot be used is reported without its secret, and spoils no other', () => {
  const callers = readCallers({
    RENDER_SHARED_SECRET: A,
    // No name; a secret where the name belongs; too short; the same as another app's.
    RENDER_SHARED_SECRETS: `${B},${C}:northwind,harbour:tooshort,twin:${A},sunrise:${C}`,
  });
  expect(callers.names).toEqual(['default', 'sunrise']);
  expect(callers.problems).toHaveLength(4);
  const said = callers.problems.join('\n');
  for (const secret of [A, B, C, 'tooshort']) expect(said).not.toContain(secret);
  expect(said).toContain('harbour');
});
