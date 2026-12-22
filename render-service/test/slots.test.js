'use strict';

/** One app's long jobs never leave another app unable to print (WHIT-1720). */

const { RenderSlots } = require('../src/slots');

const take = (slots, caller, n) => Array.from({ length: n }, () => slots.acquire(caller)).filter(Boolean);

test('a single caller may use every slot, as before', () => {
  const slots = new RenderSlots(4, ['default']);
  expect(take(slots, 'default', 6)).toHaveLength(4);
});

test('a busy app leaves a slot for each app that is not printing', () => {
  const slots = new RenderSlots(4, ['northwind', 'sunrise', 'harbour']);
  expect(take(slots, 'northwind', 9)).toHaveLength(2);
  expect(take(slots, 'sunrise', 9)).toHaveLength(1);
  expect(take(slots, 'harbour', 9)).toHaveLength(1);
  expect(slots.acquire('northwind')).toBeNull();
});

test('with more apps than slots the total still holds and every app can get in', () => {
  const slots = new RenderSlots(1, ['northwind', 'sunrise']);
  const [release] = take(slots, 'northwind', 2);
  expect(slots.acquire('sunrise')).toBeNull();
  release();
  expect(slots.acquire('sunrise')).not.toBeNull();
});

test('giving a slot back twice frees it once', () => {
  const slots = new RenderSlots(2, ['default']);
  const [first] = take(slots, 'default', 2);
  first();
  first();
  expect(take(slots, 'default', 3)).toHaveLength(1);
});
