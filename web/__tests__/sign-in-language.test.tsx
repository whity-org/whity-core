/**
 * WHIT-1962: a language somebody picks while signed out is saved on their account
 * when they sign in, before the first page asks the server for anything. Never
 * over a saved one (the server's `only_if_unset`), and never for the next person
 * on a shared computer.
 */

import React, { useLayoutEffect } from 'react';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { AuthProvider, useAuth } from '@/lib/auth-context';
import { LanguageProvider, LanguageSwitcher, rememberLanguageChoice, setRememberedLanguage } from '@whity/features/i18n';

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
  mockFetch.mock.calls
    .filter(([url, init]) => url === '/api/v1/settings/language' && init?.method === 'PATCH')
    .map(([, init]) => JSON.parse(init.body));

let auth: ReturnType<typeof useAuth>;
function Who() {
  const current = useAuth();
  useLayoutEffect(() => { auth = current; });
  return <p>{current.isLoading ? 'loading' : (current.user?.email ?? 'nobody')}</p>;
}
const open = () => render(<AuthProvider><Who /></AuthProvider>);

/** The app as it is: the language list beside whoever is signed in. */
function Shell() {
  const { user } = useAuth();
  return (
    <LanguageProvider identityKey={user?.id ?? null}>
      <Who />
      <LanguageSwitcher variant="dropdown" />
    </LanguageProvider>
  );
}
const openApp = () => render(<AuthProvider><Shell /></AuthProvider>);
const other = { id: 8, email: 'omar@example.com', role: 'admin', tenant_id: 1 };
const languages = [
  { code: 'en', name: 'English', direction: 'ltr' },
  { code: 'ar', name: 'العربية', direction: 'rtl' },
];
/** The server: accounts without a language, and `patch` as the answer to saving one. */
const serve = (patch: { ok: boolean; status: number }) =>
  mockFetch.mockImplementation(async (url: string, init?: RequestInit) => {
    if (init?.method === 'PATCH') return { ...patch, json: async () => ({ language_code: JSON.parse(String(init.body)).language_code }) };
    if (url === '/api/v1/languages') return { ok: true, status: 200, json: async () => ({ languages, i18n_enabled: true }) };
    if (url === '/api/v1/settings/language') return { ok: true, status: 200, json: async () => ({ language_code: null, available_languages: languages }) };
    return { ok: true, status: 200, json: async () => ({ translations: {} }) };
  });
const firstLanguages = () => saved().filter((body) => body?.only_if_unset);
const pick = async (code: string) => {
  fireEvent.change(await screen.findByRole('combobox'), { target: { value: code } });
  await waitFor(() => expect(screen.getByRole('combobox')).toHaveValue(code));
};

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

/**
 * A pick made while signed in is that person's, saved by the picking itself. The
 * second answer is an access token that ran out: still signed in, though the
 * server says it knows nobody.
 */
describe.each([
  ['saved', { ok: true, status: 200 }],
  ['refused, the token ran out', { ok: false, status: 401 }],
])('a language picked while signed in (%s)', (_, patch) => {
  beforeEach(async () => {
    serve(patch);
    mockGet.mockResolvedValue(reply(200, { user: person }));
    openApp();
    await screen.findByText('lina@example.com');
    await pick('ar');
    mockGet.mockResolvedValue(reply(200, { user: other }));
  });

  it('never reaches the account switched to on another page', async () => {
    cleanup();
    openApp();
    await screen.findByText('omar@example.com');
    expect(firstLanguages()).toEqual([]);
  });

  it('never reaches the account switched to in the page', async () => {
    await act(() => auth.refreshAuth());
    await screen.findByText('omar@example.com');
    cleanup();
    openApp();
    await screen.findByText('omar@example.com');
    expect(firstLanguages()).toEqual([]);
  });
});

it('any change of person forgets a waiting choice', async () => {
  mockGet.mockResolvedValue(reply(200, { user: person }));
  open();
  await screen.findByText('lina@example.com');
  rememberLanguageChoice('ar');
  mockGet.mockResolvedValue(reply(200, { user: other }));
  await act(() => auth.refreshAuth());
  await screen.findByText('omar@example.com');
  cleanup();
  open();
  await screen.findByText('omar@example.com');
  expect(saved()).toEqual([]);
});

it('a language picked from the list while signed out reaches the account', async () => {
  serve({ ok: false, status: 403 });
  openApp();
  await screen.findByText('nobody');
  await pick('ar');
  await act(() => auth.login('lina@example.com', 'x'));
  expect(firstLanguages()).toEqual([{ language_code: 'ar', only_if_unset: true }]);
});
