/**
 * Sign out (WHIT-2343): a button leaves only once the session has ended, and
 * otherwise says the person is still signed in, in the computer's account
 * menu, on the phone's More page and in the customer area.
 */

import React from 'react';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { act, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { useSignOut } from '@/components/use-sign-out';

const logout = jest.fn<Promise<void>, []>();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ logout }) }));

let mockWords: Record<string, string> = {};
jest.mock('@whity/features/i18n', () => ({
  useTranslation: () => (key: string, fallback: string) => mockWords[key] ?? fallback,
}));

const left = jest.fn();

function Screen() {
  const { signOut, signingOut, problem } = useSignOut(left);
  return (
    <>
      <button onClick={signOut} disabled={signingOut}>
        Sign out
      </button>
      {problem}
    </>
  );
}

const press = (name: string) => userEvent.click(screen.getByRole('button', { name }));

beforeEach(() => {
  mockWords = {};
  left.mockReset();
  logout.mockReset();
});

it('leaves once the session has ended, and not before', async () => {
  let done = () => {};
  logout.mockReturnValue(new Promise((resolve) => { done = resolve; }));
  render(<Screen />);
  await press('Sign out');
  expect(screen.getByRole('button', { name: 'Sign out' })).toBeDisabled();
  expect(left).not.toHaveBeenCalled();

  await act(async () => done());
  expect(left).toHaveBeenCalledTimes(1);
  expect(screen.queryByTestId('sign-out-failed')).toBeNull();
});

it('stays and says they are still signed in, then leaves when trying again works', async () => {
  logout.mockRejectedValueOnce(new TypeError('offline')).mockRejectedValueOnce(new Error('503')).mockResolvedValueOnce(undefined);
  render(<Screen />);
  await press('Sign out');
  expect(await screen.findByRole('alertdialog', { name: 'You are still signed in' })).toBeInTheDocument();

  await press('Try again');
  await waitFor(() => expect(logout).toHaveBeenCalledTimes(2));
  expect(await screen.findByRole('button', { name: 'Try again' })).toBeEnabled();
  expect(left).not.toHaveBeenCalled();

  await press('Try again');
  await waitFor(() => expect(left).toHaveBeenCalledTimes(1));
  await waitFor(() => expect(screen.queryByTestId('sign-out-failed')).toBeNull());
});

it('can be closed, which stays signed in', async () => {
  logout.mockRejectedValueOnce(new Error('offline'));
  render(<Screen />);
  await press('Sign out');
  await userEvent.click(await screen.findByRole('button', { name: 'Stay signed in' }));
  await waitFor(() => expect(screen.queryByTestId('sign-out-failed')).toBeNull());
  expect(left).not.toHaveBeenCalled();
  expect(logout).toHaveBeenCalledTimes(1);
});

it('says it in Arabic too', async () => {
  const catalogue = JSON.parse(readFileSync(join(__dirname, '../../database/i18n/ar/common.json'), 'utf8')) as {
    [section: string]: Record<string, string>;
  };
  mockWords = Object.assign({}, ...Object.values(catalogue).filter((part) => typeof part === 'object'));
  logout.mockRejectedValueOnce(new Error('offline'));
  render(<Screen />);
  await press('Sign out');
  const dialog = await screen.findByTestId('sign-out-failed');
  expect(dialog).toHaveTextContent('ما زلت مسجّل الدخول');
  expect(dialog.textContent).not.toMatch(/[A-Za-z]/);
});

it('is the only way a screen signs somebody out, so none leaves too early', () => {
  for (const file of [
    'components/sidebar.tsx',
    'app/(protected)/more/page.tsx',
    'app/w/[handle]/account/page.tsx',
    'components/customer-area/customer-shell.tsx',
  ]) {
    const source = readFileSync(join(__dirname, '..', file), 'utf8');
    expect(source).toContain('useSignOut(');
    expect(source).not.toMatch(/\blogout\(/);
  }
});
