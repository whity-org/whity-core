/**
 * Opening a form's public link while this browser is still signed in: no new code,
 * the account is named, and nothing opens until the person chooses.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en' }),
  LanguageSwitcher: () => null,
}));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Example Bakery', logoWideUrl: null, logoSquareUrl: null }),
}));
jest.mock('@/lib/open-page', () => ({ openPage: jest.fn() }));

const logout = jest.fn<Promise<void>, [{ confirmed: boolean }?]>(async () => undefined);
let auth: unknown;
jest.mock('@/lib/auth-context', () => ({ useOptionalAuth: () => auth }));

import PublicFormPage from '@/app/f/[slug]/page';
import { openPage } from '@/lib/open-page';

const SLUG = 'ab12'.repeat(16);
const AWSS = { id: 4, tenant_id: 2, email: 'awss@uni.example', display_name: 'Awss Haddad', role: 'member' };
let form: Record<string, unknown>;
let draft: { status: number; body: unknown };
let sent: unknown[];
let asked: string[];

beforeEach(() => {
  jest.clearAllMocks();
  auth = { user: AWSS, isLoading: false, logout };
  form = {
    slug: SLUG, name: 'Research application', description: null, fields: [], sections: [], accepts_submissions: true,
    opens_at: null, closes_at: null, sign_in_required: true, form_id: 5, allowed_domains: [], join_slug: null, email_code: true,
  };
  draft = { status: 200, body: { data: null } };
  sent = [];
  asked = [];
  global.fetch = jest.fn(async (input: unknown) => {
    const url = String(input);
    asked.push(url);
    const answer = url.includes('/draft') ? draft : url.includes('/me/form-submissions') ? { status: 200, body: { data: sent } } : { status: 200, body: { data: form } };
    return { ok: answer.status < 300, status: answer.status, json: async () => answer.body };
  }) as never;
  window.history.replaceState(null, '', `/f/${SLUG}`);
});

const page = () => (
  <Suspense fallback={null}>
    <PublicFormPage params={Promise.resolve({ slug: SLUG })} />
  </Suspense>
);
async function open() {
  let view!: ReturnType<typeof render>;
  await act(async () => {
    view = render(page());
  });
  return view;
}
const codeBox = () => screen.queryByRole('button', { name: 'Email me a code' });

test('an unfinished form is one press away, and nothing opens by itself', async () => {
  draft.body = { data: { step: 3, data: {} } };
  await open();

  const go = await screen.findByRole('button', { name: 'Carry on where you stopped' });
  expect(screen.getByTestId('form-signed-in')).toHaveTextContent('Welcome back, Awss Haddad');
  expect(screen.getByTestId('form-signed-in')).toHaveTextContent('awss@uni.example');
  expect(codeBox()).toBeNull();
  expect(openPage).not.toHaveBeenCalled();
  fireEvent.click(go);
  expect(openPage).toHaveBeenCalledWith('/forms/5');
});

test('somebody who sent it can see where it stands', async () => {
  sent = [{ id: 7 }];
  await open();

  fireEvent.click(await screen.findByRole('button', { name: 'See where it stands' }));
  expect(openPage).toHaveBeenCalledWith('/admin/x/my-form-submissions');
  expect(screen.getByRole('button', { name: 'Fill in a new one' })).toBeInTheDocument();
});

test('somebody new to the form starts it', async () => {
  await open();
  fireEvent.click(await screen.findByRole('button', { name: 'Fill in this form' }));
  expect(openPage).toHaveBeenCalledWith('/forms/5');
});

test('the same on a form without emailed codes', async () => {
  form.email_code = false;
  await open();
  expect(await screen.findByTestId('form-signed-in')).toBeInTheDocument();
  expect(screen.queryByText('Sign in to fill it in')).toBeNull();
});

test('a form that is not theirs to fill in asks for a sign-in, and names nobody', async () => {
  draft = { status: 404, body: { error: 'Form not found' } };
  sent = [{ id: 7 }];
  await open();

  await waitFor(() => expect(codeBox()).toBeInTheDocument());
  expect(screen.queryByTestId('form-signed-in')).toBeNull();
  expect(screen.queryByText(/awss@uni\.example/)).toBeNull();
});

test('"Not you?" signs out and asks for an address', async () => {
  const view = await open();
  await act(async () => {
    fireEvent.click(await screen.findByRole('button', { name: /^Not you\?/ }));
  });
  expect(logout).toHaveBeenCalledTimes(1);

  auth = { user: null, isLoading: false, logout };
  await act(async () => view.rerender(page()));
  await waitFor(() => expect(codeBox()).toBeInTheDocument());
  expect(screen.queryByTestId('form-signed-in')).toBeNull();
});

test('a sign-out that fails says so and still shows whose account it is', async () => {
  logout.mockRejectedValueOnce(new Error('offline'));
  await open();
  await act(async () => {
    fireEvent.click(await screen.findByRole('button', { name: /^Not you\?/ }));
  });
  expect(logout).toHaveBeenCalledWith({ confirmed: true });
  expect(await screen.findByRole('alert')).toHaveTextContent('Signing out did not work, and this account is still signed in here.');
  expect(screen.getByText(AWSS.email)).toBeInTheDocument();
  expect(codeBox()).toBeNull();
});

test.each([
  ['nobody is signed in', () => { auth = { user: null, isLoading: false, logout }; }],
  ['the desk tablet has a session', () => window.history.replaceState(null, '', `/f/${SLUG}?kiosk=1`)],
  ['a sign-in was just refused', () => window.history.replaceState(null, '', `/f/${SLUG}?sso=domain`)],
])('it asks for a code, and nothing about the person, when %s', async (_name, arrange) => {
  arrange();
  await open();
  await waitFor(() => expect(codeBox()).toBeInTheDocument());
  expect(asked.filter((url) => url.includes('/me/'))).toEqual([]);
});

test('an account named after its address is not greeted by half an address', async () => {
  auth = { user: { ...AWSS, display_name: 'awss' }, isLoading: false, logout };
  await open();

  expect(await screen.findByText('Welcome back')).toBeInTheDocument();
  expect(screen.getByTestId('form-signed-in')).toHaveTextContent('awss@uni.example');
});
