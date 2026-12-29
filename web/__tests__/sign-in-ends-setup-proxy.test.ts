/**
 * @jest-environment node
 *
 * WHIT-2136: opening the sign-in page afresh ends a code app set-up somebody left.
 */
import { NextRequest } from 'next/server';
import { proxy } from '@/proxy';
import { resetHiddenIdsCache } from '@/lib/routes/hidden-cache';

const realFetch = global.fetch;

beforeEach(() => {
  resetHiddenIdsCache();
  global.fetch = jest.fn(async () => ({ ok: true, status: 200, json: async () => ({ data: { nav: [], settings: [] } }) })) as unknown as typeof fetch;
});
afterAll(() => {
  global.fetch = realFetch;
});

const cookies = async (path: string, headers: Record<string, string> = { 'sec-fetch-dest': 'document' }) =>
  (await proxy(new NextRequest(new URL(path, 'https://whity.test'), { headers }))).headers.getSetCookie();

it.each(['/login', '/login?next=%2Fdocuments', '/login?sso=select', '/login?sso_error=denied'])('%s ends it', async (path) => {
  const [cookie, ...others] = await cookies(path);
  expect(others).toEqual([]);
  expect(cookie).toMatch(/^two_factor_enrollment_token=;/);
  // The address it was set for, or the browser keeps the old one.
  expect(cookie).toMatch(/Path=\/api(;|$)/);
  expect(cookie).toMatch(/Max-Age=0/);
});

it('the return from the provider goes on with it', async () => {
  expect(await cookies('/login?sso=enroll')).toEqual([]);
});

it.each([
  ['a page asked for in the background', { 'sec-fetch-dest': 'empty' }],
  ['a page loaded ahead', { 'sec-fetch-dest': 'document', 'sec-purpose': 'prefetch;prerender' }],
  ['a browser that does not say', {}],
])('%s leaves it', async (_what, headers) => {
  expect(await cookies('/login', headers as Record<string, string>)).toEqual([]);
});

it('no other page touches it', async () => {
  expect(await cookies('/documents')).toEqual([]);
});
