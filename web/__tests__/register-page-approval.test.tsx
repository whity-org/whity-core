/**
 * WC-235 — Registration "pending approval" confirmation.
 *
 * When ADMIN_APPROVAL_ENFORCED is on, POST /api/v1/register returns 201 with
 * approval_required=true. The page must show a pending-approval confirmation
 * and NOT chain a login (which would be refused for the invited owner).
 */

import React from 'react';
import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import { useRouter } from 'next/navigation';

jest.mock('next/navigation', () => ({
  useRouter: jest.fn(),
}));

const refreshAuth = jest.fn();
let mockSignedIn = false;
const mockIsAuthenticated = () => mockSignedIn;
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ isAuthenticated: mockIsAuthenticated, isLoading: false, refreshAuth }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast }),
}));

jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null }),
  useHomePath: () => '/dashboard',
}));

const mockPost = jest.fn();
const mockGet = jest.fn();
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => mockGet(...a), POST: (...a: unknown[]) => mockPost(...a) },
  apiFetch: (...a: unknown[]) => mockApiFetch(...a),
}));

import RegisterPage from '@/app/register/page';
import { LanguageContext } from '@whity/features/i18n';

const mockRouter = { push: jest.fn() };

beforeEach(() => {
  jest.clearAllMocks();
  mockSignedIn = false;
  mockGet.mockResolvedValue({ data: undefined, response: new Response(null, { status: 404 }) });
  (useRouter as jest.Mock).mockReturnValue(mockRouter);
});

function fillAndSubmit() {
  fireEvent.change(screen.getByPlaceholderText('Acme Inc'), { target: { value: 'Acme Inc' } });
  fireEvent.change(screen.getByPlaceholderText('you@example.com'), {
    target: { value: 'owner@acme.test' },
  });
  fireEvent.change(screen.getByPlaceholderText(/At least .* characters/i), {
    target: { value: 'a-strong-password' },
  });
  fireEvent.click(screen.getByRole('button', { name: /create workspace/i }));
}

test('shows the pending-approval confirmation and does not chain a login', async () => {
  // 201 with approval_required=true (admin approval enforced).
  mockApiFetch.mockResolvedValueOnce(
    new Response(JSON.stringify({ data: { profile_id: 5, tenant_id: 9, approval_required: true } }), { status: 201 })
  );

  render(<RegisterPage />);
  fillAndSubmit();

  await waitFor(() =>
    expect(screen.getByTestId('registration-pending-approval')).toBeInTheDocument()
  );

  // Exactly one request: the register POST. The login endpoint must NOT be called.
  expect(mockApiFetch).toHaveBeenCalledTimes(1);
  expect(mockApiFetch).toHaveBeenCalledWith('/api/v1/register', expect.anything());
  expect(mockPost).not.toHaveBeenCalled();
  expect(mockRouter.push).not.toHaveBeenCalled();
});

test('auto-logs in when approval is not required (approval_required=false)', async () => {
  mockApiFetch.mockResolvedValueOnce(
    new Response(JSON.stringify({ data: { profile_id: 5, tenant_id: 9, approval_required: false } }), { status: 201 })
  );
  mockPost.mockResolvedValueOnce({ data: undefined, error: undefined, response: new Response(null, { status: 200 }) }); // login

  render(<RegisterPage />);
  fillAndSubmit();

  await waitFor(() =>
    expect(mockPost).toHaveBeenCalledWith('/api/v1/login', expect.anything())
  );
  expect(screen.queryByTestId('registration-pending-approval')).not.toBeInTheDocument();
});

// WHIT-1890: the server words things for them in this language from the start.
test('sends the language the page is in', async () => {
  mockApiFetch.mockResolvedValueOnce(
    new Response(JSON.stringify({ data: { profile_id: 5, tenant_id: 9, approval_required: true } }), { status: 201 })
  );
  const languages = {
    currentLanguage: 'ar', availableLanguages: [], direction: 'rtl', i18nEnabled: true, translations: {}, isLoading: false,
    error: null, setLanguage: jest.fn(), getTranslation: (_d: string, key: string, fallback?: string) => fallback ?? key,
    ensureDomain: () => {}, productName: 'Whity',
  } as unknown as NonNullable<React.ContextType<typeof LanguageContext>>;

  render(<LanguageContext.Provider value={languages}><RegisterPage /></LanguageContext.Provider>);
  fillAndSubmit();

  await waitFor(() => expect(mockApiFetch).toHaveBeenCalled());
  expect(JSON.parse(mockApiFetch.mock.calls[0][1].body)).toMatchObject({ language: 'ar' });
});

// WHIT-1860: "Make it real" in the website's demo.
describe('arriving from the demo', () => {
  const arrive = (name: string) => {
    const setup = Buffer.from(JSON.stringify({ v: 1, kind: 'bakery', name })).toString('base64url');
    window.history.replaceState(null, '', `/register#setup=${setup}`);
    render(<RegisterPage />);
  };

  afterEach(() => {
    window.localStorage.clear();
    window.history.replaceState(null, '', '/');
  });

  test('fills in the company name and says the setup is waiting', async () => {
    arrive('Example Bakery');
    await waitFor(() => expect(screen.getByPlaceholderText('Acme Inc')).toHaveValue('Example Bakery'));
    expect(screen.getByTestId('registration-demo')).toHaveTextContent('Your setup for Example Bakery is waiting.');
    expect(window.location.hash).toBe('');
  });

  test('shows a name with markup as the text it is', async () => {
    arrive('<img src=x onerror=alert(1)> {name}');
    const note = await screen.findByTestId('registration-demo');
    expect(note).toHaveTextContent('<img src=x onerror=alert(1)> {name}');
    expect(note.querySelector('img')).toBeNull();
  });

  test('a link that cannot be read changes nothing', async () => {
    window.history.replaceState(null, '', '/register#setup=oops');
    render(<RegisterPage />);
    await waitFor(() => expect(window.location.hash).toBe(''));
    expect(screen.getByPlaceholderText('Acme Inc')).toHaveValue('');
    expect(screen.queryByTestId('registration-demo')).not.toBeInTheDocument();
    expect(screen.getByTestId('registration-demo-problem')).toHaveTextContent('This link is incomplete or too old');
  });

  test('signed in to a workspace that is already set up: says why nothing changed, once', async () => {
    mockSignedIn = true;
    mockGet.mockResolvedValue({ data: { data: { offerPicker: false, templates: [] } }, response: new Response(null, { status: 200 }) });
    arrive('Example Bakery');
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith('/dashboard'));
    expect(addToast).toHaveBeenCalledTimes(1);
    expect(addToast.mock.calls[0][0]).toContain('nothing changed here');
  });

  test('signed in to a new workspace: opens the ready setups and says nothing', async () => {
    mockSignedIn = true;
    mockGet.mockResolvedValue({ data: { data: { offerPicker: true, templates: [] } }, response: new Response(null, { status: 200 }) });
    arrive('Example Bakery');
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith('/setup/template'));
    expect(addToast).not.toHaveBeenCalled();
  });

  test('one kept too long is said, and the form still works', async () => {
    window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: { v: 1, kind: 'bakery' }, at: Date.now() - 8 * 86_400_000 }));
    render(<RegisterPage />);
    expect(await screen.findByTestId('registration-demo-problem')).toHaveTextContent('kept for 7 days');
    expect(screen.getByRole('button', { name: /create workspace/i })).toBeEnabled();
  });

  test('confirming the address: says what they built is kept in this browser', async () => {
    mockApiFetch.mockResolvedValueOnce(new Response(JSON.stringify({ data: { verification_required: true } }), { status: 201 }));
    arrive('Example Bakery');
    await screen.findByTestId('registration-demo');
    fillAndSubmit();
    expect(await screen.findByTestId('registration-demo-here')).toHaveTextContent('kept in this browser for 7 days');
  });
});

// WHIT-1956: what is said, and to whom.
describe('the language of what is said', () => {
  const inLanguage = (more: object) => ({
    currentLanguage: 'ar', availableLanguages: [{ code: 'en' }, { code: 'ar' }], direction: 'rtl', i18nEnabled: true, translations: {}, isLoading: false,
    error: null, setLanguage: jest.fn(async () => {}), ensureDomain: () => {}, productName: 'Whity',
    getTranslation: (_d: string, key: string, fallback?: string) => fallback ?? key, ...more,
  }) as unknown as NonNullable<React.ContextType<typeof LanguageContext>>;
  const show = (value: NonNullable<React.ContextType<typeof LanguageContext>>) => (
    <LanguageContext.Provider value={value}><RegisterPage /></LanguageContext.Provider>
  );

  test('signed in: waits for the texts, and a link never changes the account’s language', async () => {
    mockSignedIn = true;
    mockGet.mockResolvedValue({ data: { data: { offerPicker: false, templates: [] } }, response: new Response(null, { status: 200 }) });
    window.history.replaceState(null, '', `/register#setup=${Buffer.from(JSON.stringify({ v: 1, kind: 'bakery', lang: 'en' })).toString('base64url')}`);
    const waiting = inLanguage({});
    const { rerender } = render(show(waiting));
    await waitFor(() => expect(window.location.hash).toBe(''));
    expect(addToast).not.toHaveBeenCalled();

    const said = inLanguage({ translations: { auth: {} }, getTranslation: (_d: string, key: string, fallback?: string) => (key === 'register.demo.forNewWorkspace' ? 'بالعربية' : (fallback ?? key)) });
    rerender(show(said));
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith('/dashboard'));
    expect(addToast).toHaveBeenCalledWith('بالعربية', 'info', 10000);
    expect(waiting.setLanguage).not.toHaveBeenCalled();
    expect(said.setLanguage).not.toHaveBeenCalled();
    window.localStorage.clear();
  });

  test('too many tries is said in the page’s words, with the wait', async () => {
    mockApiFetch.mockResolvedValueOnce(new Response(JSON.stringify({ error: 'Too many attempts. Try again in 52 minutes.' }), { status: 429, headers: { 'Retry-After': '3100' } }));
    render(<RegisterPage />);
    fillAndSubmit();
    expect(await screen.findByText(/You can try again in about 52 min/)).toBeInTheDocument();
    expect(screen.queryByText(/Too many attempts/)).toBeNull();
  });
});

// WHIT-1956: the sign-up may have worked although the answer never came.
describe('when the connection drops', () => {
  test('a second try that finds the account offers signing in', async () => {
    mockApiFetch
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockResolvedValueOnce(new Response(JSON.stringify({ error: 'Registration could not be completed with the provided details' }), { status: 409 }));
    render(<RegisterPage />);
    fillAndSubmit();
    expect(await screen.findByText(/don’t know if your workspace was made/)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /create workspace/i }));
    const said = await screen.findByText(/If you signed up a moment ago, it worked/);
    expect(said.querySelector('a[href="/login"]')).not.toBeNull();
    expect(screen.queryByText(/could not be completed/)).toBeNull();
  });

  test('after the workspace was made, it leads to sign-in and not to a failure', async () => {
    mockApiFetch.mockResolvedValueOnce(new Response(JSON.stringify({ data: {} }), { status: 201 }));
    mockPost.mockRejectedValueOnce(new TypeError('Failed to fetch'));
    render(<RegisterPage />);
    fillAndSubmit();
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith('/login'));
    expect(addToast).toHaveBeenCalledWith('Account created. Please sign in to continue.', 'success');
  });
});
