/**
 * A friend's invite link, `/@handle/r/CODE` (WHIT-1551): the code is kept for
 * that workspace only, for 30 days, the open is counted, and the friend lands
 * on the area's front door. Anything that is not a code is dropped.
 */

import React from 'react';
import { act, render } from '@testing-library/react';

const replace = jest.fn();
let pathname = '/@example-bakery/r/k7q2mx9d';
jest.mock('next/navigation', () => ({
  usePathname: () => pathname,
  useRouter: () => ({ replace, push: jest.fn() }),
}));
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { POST: (...a: unknown[]) => POST(...a) } }));

import { codeInPath, FriendLink } from '@/components/customer-area/friend-link';
import { forgetFriendCode, friendCode, rememberFriendCode, tidyFriendCode } from '@/lib/loyalty/friend-code';

beforeEach(() => {
  window.localStorage.clear();
  replace.mockReset();
  POST.mockReset();
  POST.mockResolvedValue({ data: { data: { ok: true } }, response: new Response(null, { status: 200 }) });
});

it('keeps the code, counts the open and goes to the front door', async () => {
  await act(async () => {
    render(<FriendLink handle="example-bakery" />);
  });
  expect(friendCode('example-bakery')).toBe('K7Q2MX9D');
  expect(friendCode('other-bakery')).toBeNull();
  expect(POST).toHaveBeenCalledWith('/api/v1/customer-area/{handle}/referral/open', { params: { path: { handle: 'example-bakery' } }, body: { code: 'K7Q2MX9D' } });
  expect(replace).toHaveBeenCalledWith('/@example-bakery');
});

it('does nothing on any other page of the area', async () => {
  pathname = '/@example-bakery/bills';
  await act(async () => {
    render(<FriendLink handle="example-bakery" />);
  });
  expect(POST).not.toHaveBeenCalled();
  expect(replace).not.toHaveBeenCalled();
  pathname = '/@example-bakery/r/k7q2mx9d';
});

it('reads a code only from this workspace’s address', () => {
  expect(codeInPath('/w/example-bakery/r/ABCD2345', 'example-bakery')).toBe('ABCD2345');
  expect(codeInPath('/@other-bakery/r/ABCD2345', 'example-bakery')).toBeNull();
  expect(codeInPath('/@example-bakery/r/ABCD2345/more', 'example-bakery')).toBeNull();
  expect(codeInPath(null, 'example-bakery')).toBeNull();
});

it('drops what is not a code and forgets a code after 30 days', () => {
  expect(tidyFriendCode('<script>')).toBeNull();
  expect(tidyFriendCode(' abcd-2345 ')).toBe('ABCD-2345');
  expect(rememberFriendCode('example-bakery', '"; drop')).toBeNull();
  const then = Date.UTC(2026, 11, 1);
  rememberFriendCode('example-bakery', 'ABCD2345', then);
  expect(friendCode('example-bakery', then + 29 * 86_400_000)).toBe('ABCD2345');
  expect(friendCode('example-bakery', then + 31 * 86_400_000)).toBeNull();
  rememberFriendCode('example-bakery', 'ABCD2345');
  forgetFriendCode('example-bakery');
  expect(friendCode('example-bakery')).toBeNull();
});
