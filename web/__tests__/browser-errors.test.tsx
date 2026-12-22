/** WHIT-1765: what a browser error sends, and what it must never send. */
import { act, render } from '@testing-library/react';

const post = jest.fn().mockResolvedValue({});
jest.mock('@/lib/api/client', () => ({ api: { POST: (...args: unknown[]) => post(...args) } }));
const mockPath = '/forms/12/fill';
const mockParams: Record<string, string | string[]> = { id: '12' };
jest.mock('next/navigation', () => ({ usePathname: () => mockPath, useParams: () => mockParams }));

import { BrowserErrors } from '@/components/browser-errors';
import { pagePattern } from '@/lib/browser-errors';

function broken(name: string, message: string, stack: string): Error {
  const error = new Error(message);
  error.name = name;
  error.stack = `${name}: ${message}\n${stack}`;
  return error;
}

const OURS = `    at x (${window.location.origin}/_next/static/chunks/a1.js?v=secret:3:40)`;

async function fail(error: unknown) {
  await act(async () => {
    window.dispatchEvent(new ErrorEvent('error', { error }));
  });
}

beforeEach(() => post.mockClear());

it('names the changing parts of an address instead of showing them', () => {
  expect(pagePattern('/forms/12', { id: '12' })).toBe('/forms/[id]');
  expect(pagePattern('/verify/ab%20c', { token: 'ab%20c' })).toBe('/verify/[token]');
  expect(pagePattern('/p/a/b/c', { slug: ['a', 'b', 'c'] })).toBe('/p/[...slug]');
  expect(pagePattern('/forms', {})).toBe('/forms');
});

it('sends the kind, the place and the page, once, and never the message', async () => {
  render(<BrowserErrors />);
  const error = broken('TypeError', 'Unexpected token in "my private answer"', OURS);
  await fail(error);
  await fail(error);
  expect(post).toHaveBeenCalledTimes(1);
  const [path, init] = post.mock.calls[0];
  expect(path).toBe('/api/v1/public/browser-errors');
  expect(init.body).toEqual({ kind: 'TypeError', page: '/forms/[id]/fill', calls: ['/_next/static/chunks/a1.js:3:40'] });
  expect(init.credentials).toBe('omit');
  expect(JSON.stringify(post.mock.calls)).not.toMatch(/private|secret|12\//);
});

it('leaves out what is not ours or not a fault', async () => {
  render(<BrowserErrors />);
  await fail(broken('TypeError', 'x', '    at y (chrome-extension://abc/content.js:1:1)'));
  await fail(broken('TypeError', 'x', '    at y (https://elsewhere.test/a.js:1:1)'));
  await fail(broken('AbortError', 'x', OURS));
  await fail('just words');
  expect(post).not.toHaveBeenCalled();
});

it('stops after a few in one visit', async () => {
  render(<BrowserErrors />);
  for (let i = 0; i < 9; i++) {
    await fail(broken('RangeError', 'x', OURS.replace(':3:40', `:9:${i + 1}`)));
  }
  expect(post.mock.calls.length).toBeLessThanOrEqual(5);
});
