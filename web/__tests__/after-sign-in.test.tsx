/**
 * The queue for the moment after sign-in (WHIT-1798): one question, then one
 * other thing opens, in order, on home only, and never over somebody who has started to work.
 */

import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';

let pathname = '/dashboard';
jest.mock('next/navigation', () => ({ usePathname: () => pathname }));
let kind = 'staff';
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 7, tenant_id: 3 }, memberships: [{ tenant_id: 3, kind }] }),
}));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
const post = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { POST: (...args: unknown[]) => post(...args) } }));

import {
  AFTER_SIGN_IN_WAIT_MS,
  AfterSignInProvider,
  useAfterSignIn,
  useAfterSignInState,
  type AfterSignInKind,
} from '@/lib/after-sign-in';

function Wants({ id, kind: as, wants }: { id: string; kind: AfterSignInKind; wants: boolean | null }) {
  const place = useAfterSignIn({ id, kind: as, wants });
  return place.active ? <button onClick={place.done}>{id}</button> : null;
}

function State() {
  return <span data-testid="state">{useAfterSignInState()}</span>;
}

const show = async (ui: React.ReactNode, hold = false) => {
  const page = (inside: React.ReactNode, held: boolean) => (
    <AfterSignInProvider hold={held}>
      <State />
      {inside}
    </AfterSignInProvider>
  );
  const view = render(page(ui, hold));
  await act(async () => {});
  return (next: React.ReactNode, held = false) => act(async () => view.rerender(page(next, held)));
};
const state = () => screen.getByTestId('state').textContent;

beforeEach(() => {
  jest.useFakeTimers();
  pathname = '/dashboard';
  kind = 'staff';
  post.mockReset().mockResolvedValue({ data: { data: { turn: true } } });
});
afterEach(() => jest.useRealTimers());

const splash = <Wants key="s" id="splash" kind="splash" wants />;

const open = () => screen.queryAllByRole('button').map((button) => button.textContent);

it('opens one question, then one other thing, and nothing after that', async () => {
  await show(
    <>
      <Wants id="tour" kind="tour" wants />
      {splash}
      <Wants id="easy-mode" kind="question" wants />
      <Wants id="second-question" kind="question" wants />
    </>
  );
  expect(open()).toEqual(['easy-mode']);
  fireEvent.click(screen.getByText('easy-mode'));
  expect(open()).toEqual(['splash']);
  fireEvent.click(screen.getByText('splash'));
  expect(open()).toEqual([]);
  expect(state()).toBe('taken');
});

it('goes on after a question that closes itself, and waits only so long for what follows', async () => {
  const again = await show(<><Wants key="q" id="easy-mode" kind="question" wants /><Wants key="s" id="splash" kind="splash" wants={null} /></>);
  act(() => jest.advanceTimersByTime(10 * AFTER_SIGN_IN_WAIT_MS));
  expect(open()).toEqual(['easy-mode']);
  await again(<><Wants key="s" id="splash" kind="splash" wants={null} /></>);
  act(() => jest.advanceTimersByTime(AFTER_SIGN_IN_WAIT_MS));
  await again(<><Wants key="s" id="splash" kind="splash" wants /></>);
  expect(open()).toEqual([]);
});

it('opens one thing when there is no question', async () => {
  await show(<>{splash}<Wants id="tour" kind="tour" wants /></>);
  fireEvent.click(screen.getByText('splash'));
  expect(open()).toEqual([]);
});

it('waits for one further ahead that does not know yet, then goes on without it', async () => {
  const again = await show(<>{splash}<Wants id="easy-mode" kind="question" wants={null} /></>);
  expect(screen.queryByRole('button')).toBeNull();
  await again(<>{splash}<Wants id="easy-mode" kind="question" wants={false} /></>);
  expect(screen.getByText('splash')).toBeTruthy();
});

it('stops waiting when time is up', async () => {
  await show(<>{splash}<Wants id="easy-mode" kind="question" wants={null} /></>);
  act(() => jest.advanceTimersByTime(AFTER_SIGN_IN_WAIT_MS));
  expect(screen.getByText('splash')).toBeTruthy();
});

it('does not swap what is open for a question that comes later', async () => {
  const again = await show(<>{splash}</>);
  await again(<>{splash}<Wants id="easy-mode" kind="question" wants /></>);
  expect(screen.getByText('splash')).toBeTruthy();
  expect(screen.queryByText('easy-mode')).toBeNull();
});

it.each([
  ['the moment was taken already', () => post.mockResolvedValue({ data: { data: { turn: false } } })],
  ['the call is refused', () => post.mockResolvedValue({ data: undefined, error: {} })],
  ['the call fails', () => post.mockRejectedValue(new Error('offline'))],
])('opens nothing when %s', async (_name, given) => {
  given();
  await show(splash);
  expect(screen.queryByRole('button')).toBeNull();
  expect(state()).toBe('free');
});

it('opens nothing when the call is slow, even when it answers later', async () => {
  let answer: (value: unknown) => void = () => {};
  post.mockReturnValue(new Promise((resolve) => (answer = resolve)));
  await show(splash);
  act(() => jest.advanceTimersByTime(AFTER_SIGN_IN_WAIT_MS));
  await act(async () => answer({ data: { data: { turn: true } } }));
  expect(screen.queryByRole('button')).toBeNull();
});

it.each(['keydown', 'pointerdown'])('opens nothing over somebody who has started to work (%s)', async (event) => {
  const again = await show(null);
  act(() => void window.dispatchEvent(new Event(event)));
  await again(splash);
  expect(screen.queryByRole('button')).toBeNull();
});

it('spends the moment for somebody who followed a link, and for a customer', async () => {
  pathname = '/admin/documents/12';
  await show(splash);
  expect(post).toHaveBeenLastCalledWith('/api/v1/me/after-sign-in', { body: { landed: 'elsewhere' } });
  expect(screen.queryByRole('button')).toBeNull();

  pathname = '/dashboard';
  kind = 'customer';
  await show(null);
  expect(post).toHaveBeenLastCalledWith('/api/v1/me/after-sign-in', { body: { landed: 'elsewhere' } });
});

it('asks nothing while the person must do something first', async () => {
  const again = await show(splash, true);
  expect(post).not.toHaveBeenCalled();
  await again(splash, false);
  expect(post).toHaveBeenCalledTimes(1);
  expect(screen.getByText('splash')).toBeTruthy();
});
