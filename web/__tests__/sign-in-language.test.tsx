/**
 * WHIT-1962: a language somebody picks while signed out is saved on their account
 * when they sign in, before the first page asks the server for anything. Never
 * over a saved one (the server's `only_if_unset`), and never for the next person
 * on a shared computer.
 */

import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { AuthProvider, useAuth } from '@/lib/auth-context';
import { rememberLanguageChoice, setRememberedLanguage } from '@whity/features/i18n';

const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock('@/lib/api/client', () => ({
  SESSION_EXPIRED_EVENT: 'whity:session-expired',
  api: {
    GET: (...a: unknown[]) => mockGet(...a),
    POST: (...a: unknown[]) => mockPost(...a),
  },
}));

const reply = (status: number, body?: unknown) => ({
  data: status < 400 ? body : undefined,
  error: status < 400 ? undefined : body,
  response: { ok: status < 400, status },
});
const person = { id: 7, email: 'lina@example.com', role: 'admin', tenant_id: 1 };

const mockFetch = jest.fn();
const saved = () =>
  mockFetch.mock.calls.filter(([url]) => url === '/api/v1/settings/language').map(([, init]) => JSON.parse(init.body));

let auth: ReturnType<typeof useAuth>;
function Who() {
  auth = useAuth();
  return <p>{auth.isLoading ? 'loading' : (auth.user?.email ?? 'nobody')}</p>;
}
const open = () => render(<AuthProvider><Who /></AuthProvider>);

beforeEach(() => {
  sessionStorage.clear();
  localStorage.clear();
  mockGet.mockReset().mockResolvedValue(reply(401));
  mockPost.mockReset().mockResolvedValue(reply(200, { user: person }));
  mockFetch.mockReset().mockResolvedValue({ ok: true, status: 200, json: async () => ({ language_code: 'ar' }) });
  global.fetch = mockFetch as unknown as typeof fetch;
});
afterEach(() => jest.restoreAllMocks());

describe.each(['ar', 'en'])('a language picked on the sign-in page (%s)', (code) => {
  it('is saved once, before the person is on screen', async () => {
    let answer: (value: unknown) => void = () => undefined;
    mockFetch.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
    open();
    await screen.findByText('nobody');
    rememberLanguageChoice(code);

    let done: Promise<void> = Promise.resolve();
    act(() => { done = auth.login('lina@example.com', 'x'); });
    await waitFor(() => expect(saved()).toEqual([{ language_code: code, only_if_unset: true }]));
    expect(auth.user).toBeNull();

    await act(async () => {
      answer({ ok: true, status: 200, json: async () => ({ language_code: code }) });
      await done;
    });
    expect(screen.getByText('lina@example.com')).toBeInTheDocument();

    await act(() => auth.logout());
    await act(() => auth.login('omar@example.com', 'x'));
    expect(saved()).toHaveLength(1);
  });

  it('is saved after a sign-in that left the page and came back', async () => {
    rememberLanguageChoice(code);
    mockGet.mockResolvedValue(reply(200, { user: person }));
    open();
    await screen.findByText('lina@example.com');
    expect(saved()).toEqual([{ language_code: code, only_if_unset: true }]);
  });
});

it('a language this browser only remembers is nobody\'s choice', async () => {
  setRememberedLanguage('ar');
  open();
  await screen.findByText('nobody');
  await act(() => auth.login('lina@example.com', 'x'));
  expect(saved()).toEqual([]);
});

it('a choice left behind is forgotten after a while', async () => {
  rememberLanguageChoice('ar');
  const later = Date.now() + 16 * 60 * 1000;
  jest.spyOn(Date, 'now').mockReturnValue(later);
  open();
  await screen.findByText('nobody');
  await act(() => auth.login('lina@example.com', 'x'));
  expect(saved()).toEqual([]);
});

it('signing out forgets a choice made before it', async () => {
  mockGet.mockResolvedValue(reply(200, { user: person }));
  open();
  await screen.findByText('lina@example.com');
  rememberLanguageChoice('ar');
  await act(() => auth.logout());
  await act(() => auth.login('omar@example.com', 'x'));
  expect(saved()).toEqual([]);
});

it('a refused sign-in keeps the choice for the next try, and a failed save lets the person in', async () => {
  open();
  await screen.findByText('nobody');
  rememberLanguageChoice('ar');
  mockPost.mockResolvedValueOnce(reply(401, { message: 'no' }));
  await act(() => auth.login('lina@example.com', 'wrong').catch(() => undefined));
  expect(saved()).toEqual([]);

  mockFetch.mockRejectedValue(new Error('offline'));
  jest.spyOn(console, 'error').mockImplementation(() => undefined);
  await act(() => auth.login('lina@example.com', 'x'));
  expect(saved()).toHaveLength(1);
  expect(screen.getByText('lina@example.com')).toBeInTheDocument();
});
