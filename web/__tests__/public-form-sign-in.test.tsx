/**
 * #2355 — a form's public link that asks people to sign in starts the sign-in
 * with the form, so a new person joins the form's workspace and comes back to
 * the form, and the page explains what came back when they could not.
 */

import React, { Suspense } from 'react';
import { act, render, screen } from '@testing-library/react';

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en' }),
  LanguageSwitcher: () => null,
}));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/components/auth/turnstile-widget', () => ({
  TurnstileWidget: ({ siteKey }: { siteKey: string }) => <div data-testid="turnstile" data-site-key={siteKey} />,
}));
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Example Bakery', logoWideUrl: null, logoSquareUrl: null }),
}));

import PublicFormPage from '@/app/f/[slug]/page';

const SLUG = 'ab12'.repeat(16);

function json(status: number, body: unknown) {
  return { ok: status >= 200 && status < 300, status, json: async () => body };
}

const SIGN_IN_FORM = {
  data: {
    slug: SLUG,
    name: 'Research application',
    description: null,
    fields: [],
    sections: [],
    accepts_submissions: true,
    opens_at: null,
    closes_at: null,
    sign_in_required: true,
    form_id: 5,
  },
};

async function renderForm() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <PublicFormPage params={Promise.resolve({ slug: SLUG })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  global.fetch = jest.fn().mockResolvedValue(json(200, SIGN_IN_FORM));
  window.history.replaceState(null, '', `/f/${SLUG}`);
});

test('signing in carries the form, and comes back to its signed-in page', async () => {
  await renderForm();

  const link = await screen.findByRole('link', { name: 'Sign in to fill it in' });
  const href = new URL(link.getAttribute('href') ?? '', 'https://app.test');
  expect(href.pathname).toBe('/login');
  expect(href.searchParams.get('form')).toBe(SLUG);
  expect(href.searchParams.get('next')).toBe('/forms/5');
  expect(screen.queryByTestId('form-sso-outcome')).toBeNull();
});

test('a sign-in the workspace could not take is explained on the form', async () => {
  window.history.replaceState(null, '', `/f/${SLUG}?sso=domain`);

  await renderForm();

  expect(await screen.findByTestId('form-sso-outcome')).toHaveTextContent(
    'uses an email address this workspace doesn’t accept'
  );
});

// WHIT-1546: a workspace that takes sign-ups only from some domains.
const DOMAIN_FORM = { data: { ...SIGN_IN_FORM.data, allowed_domains: ['uni.example'] } };

test('the accepted domains are named before anyone signs in', async () => {
  global.fetch = jest.fn().mockResolvedValue(json(200, DOMAIN_FORM));

  await renderForm();

  const rule = await screen.findByTestId('form-sign-in-domains');
  expect(rule).toHaveTextContent('Sign in or create your account with your @uni.example email address.');
  expect(screen.getByRole('link', { name: 'Sign in to fill it in' })).toHaveAccessibleDescription(/@uni\.example/);
  expect(rule.querySelector('strong')).toHaveAttribute('dir', 'ltr');
});

test('several accepted domains are named together', async () => {
  global.fetch = jest
    .fn()
    .mockResolvedValue(json(200, { data: { ...SIGN_IN_FORM.data, allowed_domains: ['uni.example', 'partner.example'] } }));

  await renderForm();

  expect(await screen.findByTestId('form-sign-in-domains')).toHaveTextContent(
    'an email address ending in @uni.example, @partner.example.'
  );
});

test('no domain line when the workspace takes any address', async () => {
  await renderForm();

  await screen.findByRole('link', { name: 'Sign in to fill it in' });
  expect(screen.queryByTestId('form-sign-in-domains')).toBeNull();
});

test('a domain refusal names the domains and signs in again asking which account', async () => {
  global.fetch = jest.fn().mockResolvedValue(json(200, DOMAIN_FORM));
  window.history.replaceState(null, '', `/f/${SLUG}?sso=domain`);

  await renderForm();

  expect(await screen.findByTestId('form-sso-outcome')).toHaveTextContent('It accepts addresses ending in @uni.example');
  const link = screen.getByRole('link', { name: 'Sign in with another account' });
  const href = new URL(link.getAttribute('href') ?? '', 'https://app.test');
  expect(href.searchParams.get('form')).toBe(SLUG);
  expect(href.searchParams.get('choose')).toBe('1');
});

// WHIT-1549: said only when the sign-in service can hold another address.
test('a domain refusal leads to adding an address when the server says it helps', async () => {
  window.history.replaceState(null, '', `/f/${SLUG}?sso=domain&add=1`);
  await renderForm();
  const link = await screen.findByRole('link', { name: 'Add an address to your Whity ID' });
  expect(link).toHaveAttribute('href', '/api/v1/auth/sso/email-addresses');
  expect(link).toHaveAttribute('target', '_blank');
});

test.each(['sso=domain', 'sso=refused&add=1'])('no such link after %s', async (query) => {
  window.history.replaceState(null, '', `/f/${SLUG}?${query}`);
  await renderForm();
  expect(await screen.findByTestId('form-sso-outcome')).toBeInTheDocument();
  expect(screen.queryByTestId('form-add-address')).toBeNull();
});

test('waiting for approval is not a refusal: the usual sign-in, no account chooser', async () => {
  window.history.replaceState(null, '', `/f/${SLUG}?sso=pending`);

  await renderForm();

  await screen.findByTestId('form-sso-outcome');
  const link = screen.getByRole('link', { name: 'Sign in to fill it in' });
  expect(new URL(link.getAttribute('href') ?? '', 'https://app.test').searchParams.get('choose')).toBeNull();
});

test('an unknown outcome in the address says nothing', async () => {
  window.history.replaceState(null, '', `/f/${SLUG}?sso=<b>hi</b>`);

  await renderForm();

  await screen.findByRole('link', { name: 'Sign in to fill it in' });
  expect(screen.queryByTestId('form-sso-outcome')).toBeNull();
});

// WHIT-1616: with no sign-in provider, signing in never makes an account.
test('a newcomer can make an account, and the way back to the form goes along', async () => {
  global.fetch = jest.fn().mockResolvedValue(json(200, { data: { ...SIGN_IN_FORM.data, join_slug: 'uni' } }));

  await renderForm();

  const create = new URL((await screen.findByRole('link', { name: 'Create your account' })).getAttribute('href') ?? '', 'https://app.test');
  expect(create.pathname).toBe('/join/uni');
  expect(create.searchParams.get('form')).toBe(SLUG);
  expect(create.searchParams.get('next')).toBe('/forms/5');
  const signIn = new URL(screen.getByRole('link', { name: 'Sign in to fill it in' }).getAttribute('href') ?? '', 'https://app.test');
  expect(signIn.searchParams.get('join')).toBe('uni');
});

test('no account button when the workspace takes no sign-ups, or one waits for approval', async () => {
  await renderForm();
  await screen.findByRole('link', { name: 'Sign in to fill it in' });
  expect(screen.queryByTestId('form-create-account')).toBeNull();
});

const OPEN_FORM = {
  data: { ...SIGN_IN_FORM.data, sign_in_required: false, form_id: null, fields: [{ field_key: 'name', field_type: 'text', label: 'Name', help_text: null, is_required: false, options: [], multi_valued: false, position: 1 }] },
};

test('the bot check shows beside the send button when the server asks for it (TM-20)', async () => {
  global.fetch = jest.fn().mockResolvedValue(json(200, { data: { ...OPEN_FORM.data, bot_check: { provider: 'turnstile', site_key: 'site-key-1' } } }));

  await renderForm();

  expect(await screen.findByTestId('turnstile')).toHaveAttribute('data-site-key', 'site-key-1');
});

test('no bot check is shown when the server sets none', async () => {
  global.fetch = jest.fn().mockResolvedValue(json(200, { data: { ...OPEN_FORM.data, bot_check: null } }));

  await renderForm();

  await screen.findByRole('button', { name: /send/i });
  expect(screen.queryByTestId('turnstile')).toBeNull();
});
