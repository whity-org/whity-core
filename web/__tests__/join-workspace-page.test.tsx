/**
 * WHIT-915 — a workspace's own customer sign-up pages: /join/[workspace] and
 * /join/confirm.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

let mockToken: string | null = null;
let mockFormId: string | null = null;
let mockLang: string | null = null;
jest.mock('next/navigation', () => ({
  useSearchParams: () => ({ get: (key: string) => (key === 'token' ? mockToken : key === 'form_id' ? mockFormId : key === 'lang' ? mockLang : null) }),
}));

jest.mock('@/components/auth/public-shell', () => ({
  // The brand the page hands its frame (WHIT-1044), readable in the tests.
  PublicShell: ({ children, brand }: { children: React.ReactNode; brand?: { name: string } | null }) => (
    <main data-testid="public-shell" data-brand={brand?.name ?? ''}>
      {children}
    </main>
  ),
}));

jest.mock('@/lib/theme-mode-context', () => ({
  useThemeMode: () => ({ resolved: 'light' }),
}));

jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en' }),
}));

jest.mock('@/components/auth/turnstile-widget', () => ({
  TurnstileWidget: () => <div data-testid="signup-bot-check" />,
}));

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());

import { LanguageContext } from '@whity/features/i18n';
import JoinWorkspacePage from '@/app/join/[workspace]/page';
import JoinConfirmPage from '@/app/join/confirm/page';

function json(status: number, body: unknown) {
  return { ok: status >= 200 && status < 300, status, json: async () => body };
}

const OPEN_INFO = {
  data: {
    workspace_name: 'Example Bakery',
    workspace_slug: 'example-bakery',
    approval_required: true,
    allowed_domains: ['example-bakery.com'],
    bot_check: null,
  },
};

async function renderJoin(slug = 'example-bakery') {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <JoinWorkspacePage params={Promise.resolve({ workspace: slug })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  mockToken = null;
  mockFormId = null;
  mockLang = null;
  global.fetch = jest.fn();
});

test('an unknown workspace, or one with sign-up off, shows that sign-up is not open', async () => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(json(404, { error: 'Sign-up is not open for this workspace' }));

  await renderJoin('no-such-place');

  expect(await screen.findByTestId('join-closed')).toBeInTheDocument();
  expect(global.fetch).toHaveBeenCalledWith('/api/v1/public/signup/workspaces/no-such-place', expect.anything());
});

test('the form names the workspace and its domains, and always ends at "check your email"', async () => {
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(json(200, OPEN_INFO))
    .mockResolvedValueOnce(json(202, { data: { status: 'check_email', message: '' } }));

  await renderJoin();

  expect(await screen.findByText('Join Example Bakery')).toBeInTheDocument();
  // WHIT-1611: the rule comes before the email box, and the box points at it.
  const rule = screen.getByTestId('join-domains');
  const email = screen.getByLabelText('Email');
  expect(rule).toHaveTextContent('Only @example-bakery.com email addresses can join.');
  expect(rule.querySelector('strong')).toHaveAttribute('dir', 'ltr');
  expect(rule.compareDocumentPosition(email) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  expect(email).toHaveAccessibleDescription('Only @example-bakery.com email addresses can join.');
  expect(email).toHaveAttribute('placeholder', 'name@example-bakery.com');

  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Layla Haddad' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'layla@example-bakery.com' } });
  fireEvent.click(screen.getByTestId('join-submit'));

  expect(await screen.findByTestId('join-sent')).toBeInTheDocument();
  const [, init] = (global.fetch as jest.Mock).mock.calls[1];
  expect(JSON.parse(init.body)).toEqual({
    email: 'layla@example-bakery.com',
    display_name: 'Layla Haddad',
    bot_token: '',
    // WHIT-1984: the confirmation email is in the language of this page.
    language: 'en',
  });
});

test('several domains are named together (WHIT-1611)', async () => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, allowed_domains: ['uni.example', 'partner.example'] } })
  );
  await renderJoin();
  expect(await screen.findByTestId('join-domains')).toHaveTextContent('Only addresses ending in @uni.example, @partner.example can join.');
});

test('with any address accepted there is no rule and no example address', async () => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(json(200, { data: { ...OPEN_INFO.data, allowed_domains: [] } }));
  await renderJoin();
  const email = await screen.findByLabelText('Email');
  expect(screen.queryByTestId('join-domains')).not.toBeInTheDocument();
  expect(email).not.toHaveAttribute('placeholder');
  expect(email).not.toHaveAttribute('aria-describedby');
});

test('a domain the workspace does not accept is explained on the form', async () => {
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(json(200, OPEN_INFO))
    .mockResolvedValueOnce(json(422, { error: 'x', details: { email: 'domain' } }));

  await renderJoin();
  await screen.findByText('Join Example Bakery');

  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Outsider' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'someone@gmail.example' } });
  fireEvent.click(screen.getByTestId('join-submit'));

  expect(await screen.findByText(/only accepts sign-ups from the email domains/)).toBeInTheDocument();
});

test('the confirm page asks a new address for a password, then says it waits for approval', async () => {
  mockToken = 'a'.repeat(64);
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(
      json(200, { data: { workspace_name: 'Example Bakery', email: 'layla@example-bakery.com', requires_password: true } })
    )
    .mockResolvedValueOnce(json(200, { data: { status: 'pending_approval', message: '' } }));

  render(<JoinConfirmPage />);

  await screen.findByTestId('join-confirm-form');
  fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'bakery-pass-1' } });
  fireEvent.change(screen.getByLabelText('Confirm password'), { target: { value: 'bakery-pass-1' } });
  fireEvent.click(screen.getByTestId('join-confirm-submit'));

  expect(await screen.findByTestId('join-confirm-pending')).toBeInTheDocument();
});

// WHIT-1984: the emailed link says which language the email was in.
test('the confirm page opens in the language of the email, and the new account starts in the one on screen', async () => {
  mockToken = 'd'.repeat(64);
  mockLang = 'ar';
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(json(200, { data: { workspace_name: 'Example Bakery', email: 'layla@example-bakery.com', requires_password: false } }))
    .mockResolvedValueOnce(json(200, { data: { status: 'joined', message: '' } }));
  const setLanguage = jest.fn().mockResolvedValue(undefined);
  const page = (currentLanguage: string) => (
    <LanguageContext.Provider
      value={{ currentLanguage, availableLanguages: [{ code: 'en' }, { code: 'ar' }], isLoading: false, setLanguage } as unknown as React.ContextType<typeof LanguageContext>}
    >
      <JoinConfirmPage />
    </LanguageContext.Provider>
  );

  const { rerender } = render(page('en'));
  await waitFor(() => expect(setLanguage).toHaveBeenCalledWith('ar'));
  rerender(page('ar'));

  fireEvent.click(await screen.findByTestId('join-confirm-submit'));
  await screen.findByTestId('join-confirm-joined');
  const [, init] = (global.fetch as jest.Mock).mock.calls[1];
  expect(JSON.parse(init.body)).toEqual({ token: mockToken, language: 'ar' });
});

test('an existing account is asked for nothing, and a refusal is shown as such', async () => {
  mockToken = 'b'.repeat(64);
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(
      json(200, { data: { workspace_name: 'Example Bakery', email: 'bob@example.com', requires_password: false } })
    )
    .mockResolvedValueOnce(json(409, { error: 'x', details: { reason: 'refused' } }));

  render(<JoinConfirmPage />);

  await screen.findByTestId('join-confirm-form');
  expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
  fireEvent.click(screen.getByTestId('join-confirm-submit'));

  await waitFor(() => expect(screen.getByTestId('join-confirm-refused')).toBeInTheDocument());
});

test('with no bot check and no provider, the page says up front it isn’t taking sign-ups yet (WHIT-917)', async () => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, email_signup: false, email_signup_reason: 'bot_check_unavailable', providers: [] } })
  );

  await renderJoin();

  expect(await screen.findByTestId('join-not-ready')).toHaveTextContent('isn’t taking sign-ups yet');
  expect(screen.queryByTestId('join-form')).not.toBeInTheDocument();
});

test('a provider is offered to join with, and is the only way in when email sign-up can’t work', async () => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, {
      data: {
        ...OPEN_INFO.data,
        email_signup: false,
        email_signup_reason: 'bot_check_unavailable',
        providers: [{ provider_key: 'whity_id', display_name: 'Whity ID' }],
      },
    })
  );

  await renderJoin();

  const link = (await screen.findByTestId('join-provider-whity_id')) as HTMLAnchorElement;
  expect(link).toHaveTextContent('Continue with Whity ID');
  expect(screen.getByTestId('join-domains')).toHaveTextContent('Only @example-bakery.com email addresses can join.');
  expect(link.getAttribute('href')).toBe('/api/v1/auth/sso/whity_id/start?join=example-bakery');
  expect(screen.queryByTestId('join-form')).not.toBeInTheDocument();
});

test('coming back from the provider shows what happened', async () => {
  window.history.pushState({}, '', '/join/example-bakery?sso=pending');
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, providers: [{ provider_key: 'whity_id', display_name: 'Whity ID' }] } })
  );
  await renderJoin();
  expect(await screen.findByTestId('join-sso-pending')).toBeInTheDocument();
  window.history.pushState({}, '', '/');
});

test('a refusal from the provider round trip is explained on the form', async () => {
  window.history.pushState({}, '', '/join/example-bakery?sso=domain');
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, providers: [{ provider_key: 'whity_id', display_name: 'Whity ID' }] } })
  );
  await renderJoin();
  expect(await screen.findByTestId('join-sso-outcome')).toHaveTextContent('uses an email address this workspace doesn’t accept');
  expect(screen.getByTestId('join-form')).toBeInTheDocument();
  window.history.pushState({}, '', '/');
});

// WHIT-2344: several services, in the order the server sends, the first filled only without the email form.
test.each([
  [false, ['default', 'outline']],
  [true, ['outline', 'outline']],
])('two services with the email form %s are drawn %j, with the line and link', async (emailSignup, looks) => {
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, {
      data: {
        ...OPEN_INFO.data,
        email_signup: emailSignup,
        providers: [
          { provider_key: 'whity_id', display_name: 'Orbit' },
          { provider_key: 'google', display_name: 'Google' },
        ],
        sign_in_note: { en: 'Used Orbit before? Use it again.' },
        sign_in_link: { url: '/f/help', text: { en: 'Get help' } },
      },
    })
  );
  await renderJoin();

  const buttons = await screen.findAllByRole('link', { name: /^Continue with/ });
  expect(buttons.map((b) => b.textContent)).toEqual(['Continue with Orbit', 'Continue with Google']);
  expect(buttons.map((b) => b.getAttribute('data-variant'))).toEqual(looks);
  expect(screen.getByTestId('sign-in-note')).toHaveTextContent('Used Orbit before? Use it again. Get help');
  expect(screen.getByRole('link', { name: 'Get help' })).toHaveAttribute('href', '/f/help');
});

test('a refusal stays on the page but is not in the address for the next load', async () => {
  window.history.pushState({}, '', '/join/example-bakery?sso=domain&add=1&next=/forms/5');
  (global.fetch as jest.Mock).mockResolvedValueOnce(json(200, { data: { ...OPEN_INFO.data, providers: [] } }));
  await renderJoin();

  expect(await screen.findByRole('alert')).toHaveTextContent('uses an email address this workspace doesn’t accept');
  expect(window.location.search).toBe('?next=%2Fforms%2F5');
  window.history.pushState({}, '', '/');
});

// WHIT-1549: said only when the sign-in service can hold another address.
test.each([
  ['sso=domain&add=1', true],
  ['sso=domain', false],
])('after %s the link to add an address is shown: %s', async (query, shown) => {
  window.history.pushState({}, '', `/join/example-bakery?${query}`);
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, providers: [{ provider_key: 'whity_id', display_name: 'Whity ID' }] } })
  );
  await renderJoin();
  expect(await screen.findByTestId('join-sso-outcome')).toBeInTheDocument();
  const link = screen.queryByTestId('join-add-address');
  expect(link?.getAttribute('href') ?? null).toBe(shown ? '/api/v1/auth/sso/email-addresses' : null);
  window.history.pushState({}, '', '/');
});

// WHIT-1546: the refusal names the domains, and trying again asks which account.
test('a domain refusal names the domains and continues again asking which account', async () => {
  window.history.pushState({}, '', '/join/example-bakery?sso=domain');
  (global.fetch as jest.Mock).mockResolvedValueOnce(
    json(200, { data: { ...OPEN_INFO.data, allowed_domains: ['uni.example'], providers: [{ provider_key: 'whity_id', display_name: 'Whity ID' }] } })
  );
  await renderJoin();
  expect(await screen.findByTestId('join-sso-outcome')).toHaveTextContent('It accepts addresses ending in @uni.example');
  expect(screen.getByTestId('join-provider-whity_id').getAttribute('href')).toBe(
    '/api/v1/auth/sso/whity_id/start?join=example-bakery&choose=1'
  );
  window.history.pushState({}, '', '/');
});

test('a 409 from the email form means not taking sign-ups yet, not "try later"', async () => {
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(json(200, OPEN_INFO))
    .mockResolvedValueOnce(json(409, { error: 'x', details: { code: 'email_signup_unavailable' } }));

  await renderJoin();
  await screen.findByText('Join Example Bakery');
  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Layla' } });
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'layla@example-bakery.com' } });
  fireEvent.click(screen.getByTestId('join-submit'));

  expect(await screen.findByTestId('join-not-ready')).toBeInTheDocument();
});

test('a missing or bad link says so', async () => {
  render(<JoinConfirmPage />);
  expect(await screen.findByTestId('join-confirm-invalid')).toBeInTheDocument();
});

test('both pages wear the workspace brand the API sends, and an unknown workspace wears none (WHIT-1044)', async () => {
  const brand = { name: 'Example Bakery', logo_wide_url: null, logo_square_url: null, main_color: '#b54708', theme: null };
  (global.fetch as jest.Mock).mockResolvedValueOnce(json(200, { data: { ...OPEN_INFO.data, brand } }));
  await renderJoin();
  await screen.findByText('Join Example Bakery');
  expect(screen.getByTestId('public-shell')).toHaveAttribute('data-brand', 'Example Bakery');
  expect(screen.getByTestId('join-submit')).toHaveTextContent('Join');
});

test('the confirm page wears the brand too, and its outcome names the next step', async () => {
  mockToken = 'c'.repeat(64);
  const brand = { name: 'Example Bakery', logo_wide_url: null, logo_square_url: null, main_color: '#b54708', theme: null };
  (global.fetch as jest.Mock)
    .mockResolvedValueOnce(
      json(200, { data: { workspace_name: 'Example Bakery', email: 'ibrahim@example.com', requires_password: false, brand } })
    )
    .mockResolvedValueOnce(json(200, { data: { status: 'joined', message: '' } }));

  render(<JoinConfirmPage />);

  await screen.findByTestId('join-confirm-form');
  expect(screen.getByTestId('public-shell')).toHaveAttribute('data-brand', 'Example Bakery');
  expect(screen.getByTestId('join-confirm-submit')).toHaveTextContent('Join Example Bakery');
  fireEvent.click(screen.getByTestId('join-confirm-submit'));

  const joined = await screen.findByTestId('join-confirm-joined');
  expect(joined).toHaveTextContent('You’ve joined Example Bakery');
  expect(screen.getByRole('link', { name: 'Open Example Bakery' })).toHaveAttribute('href', '/login');
});

// WHIT-1616: somebody who came from a form is led back to it.
describe('from a form', () => {
  const SLUG = 'ab12'.repeat(16);
  afterEach(() => window.history.replaceState(null, '', '/'));

  test('the sign-up, the provider and the sign-in link all carry the form', async () => {
    window.history.replaceState(null, '', `/join/example-bakery?form=${SLUG}&next=/forms/5`);
    (global.fetch as jest.Mock)
      .mockResolvedValueOnce(
        json(200, { data: { ...OPEN_INFO.data, providers: [{ provider_key: 'google', display_name: 'Google' }] } })
      )
      .mockResolvedValueOnce(json(202, { data: { status: 'check_email', message: '' } }));
    await renderJoin();

    expect((await screen.findByTestId('join-provider-google')).getAttribute('href') ?? screen.getByTestId('join-provider-google').innerHTML).toContain(`form=${SLUG}`);
    const signIn = document.querySelector('a[href^="/login"]');
    expect(signIn?.getAttribute('href')).toBe(`/login?form=${SLUG}&next=%2Fforms%2F5&join=example-bakery`);

    fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Nadia' } });
    fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'n@example-bakery.com' } });
    fireEvent.submit(screen.getByTestId('join-form'));
    await screen.findByTestId('join-sent');
    const sent = JSON.parse((global.fetch as jest.Mock).mock.calls[1][1].body as string);
    expect(sent.form_id).toBe(5);
  });

  test.each([
    ['5', '/login?next=%2Fforms%2F5', 'Sign in and fill in the form'],
    ['5&next=//evil.test', '/login', 'Open Example Bakery'],
  ])('after confirming with form_id=%s, signing in goes to %s', async (formId, href, label) => {
    mockToken = 'a'.repeat(64);
    mockFormId = formId;
    (global.fetch as jest.Mock)
      .mockResolvedValueOnce(
        json(200, { data: { workspace_name: 'Example Bakery', email: 'n@example-bakery.com', requires_password: false } })
      )
      .mockResolvedValueOnce(json(200, { data: { status: 'joined', message: '' } }));
    await act(async () => {
      render(<JoinConfirmPage />);
    });
    fireEvent.submit(await screen.findByTestId('join-confirm-form'));

    expect(await screen.findByRole('link', { name: label })).toHaveAttribute('href', href);
  });
});
