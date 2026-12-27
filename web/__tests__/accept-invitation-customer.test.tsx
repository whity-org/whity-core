/**
 * WHIT-1534: an invitation to a customer's own account reads as one, in the
 * workspace's brand, and never as joining its staff with a role. A staff
 * invitation is unchanged.
 */

import React from 'react';

let mockQuery = 'token=abc';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

jest.mock('next/navigation', () => ({
  useSearchParams: () => new URLSearchParams(mockQuery),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  usePathname: () => '/accept-invitation',
}));

jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, builtOnWhity: true }),
  useHomePath: () => '/dashboard',
  WorkspaceBrandProvider: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));
jest.mock('@/components/auth/public-shell', () => ({
  PublicShell: ({ children, brand }: { children: React.ReactNode; brand: unknown }) => (
    <div data-testid="public-shell" data-brand={brand ? 'workspace' : 'host'}>
      {children}
    </div>
  ),
}));
let mockUser: { id: number } | null = null;
jest.mock('@/lib/auth-context', () => ({ useOptionalAuth: () => (mockUser ? { user: mockUser, isLoading: false } : undefined) }));
jest.mock('@/components/sso-login-buttons', () => ({ SsoLoginButtons: () => null }));

const GET = jest.fn();
const POST = jest.fn();
const OPENED = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => (a[0] === '/api/v1/invitations/opened' ? Promise.resolve(OPENED(...a)) : POST(...a)) },
}));

import { LanguageContext } from '@whity/features/i18n';
import AcceptInvitationPage from '@/app/accept-invitation/page';

const ok = (data: unknown) => ({ data: { data }, response: new Response(null, { status: 200 }) });

const preview = {
  email: 'sara.haddad@example.test',
  tenant_name: 'Nour Clinic',
  requires_password: true,
  password_sign_in: true,
  inviter_name: 'admin',
  role_name: 'user',
};

describe('the invitation page (WHIT-1534)', () => {
  beforeEach(() => GET.mockReset());

  it('names the workspace in the reader’s language (WHIT-1779)', async () => {
    GET.mockImplementation((path: string) =>
      path === '/api/v1/invitations/accept'
        ? Promise.resolve(ok({ ...preview, tenant_names: { en: 'Nour Clinic', ar: 'عيادة نور' }, customer_account: true, customer_area_path: '/@nour-clinic/home' }))
        : Promise.resolve(ok({ workspace: { name: 'Nour Clinic', handle: 'nour-clinic', brand: { siteName: 'Nour Clinic' } } }))
    );
    const value = { currentLanguage: 'ar', availableLanguages: [], isLoading: false, getTranslation: (_d: string, _k: string, fallback: string) => fallback, ensureDomain: jest.fn() } as never;
    render(<LanguageContext.Provider value={value}><AcceptInvitationPage /></LanguageContext.Provider>);
    expect(await screen.findByText('Your account with عيادة نور')).toBeInTheDocument();
  });

  it('reads as the customer’s own account, in the workspace’s brand', async () => {
    GET.mockImplementation((path: string) =>
      path === '/api/v1/invitations/accept'
        ? Promise.resolve(ok({ ...preview, customer_account: true, customer_area_path: '/@nour-clinic/home' }))
        : Promise.resolve(ok({ workspace: { name: 'Nour Clinic', handle: 'nour-clinic', brand: { siteName: 'Nour Clinic' } } }))
    );
    render(<AcceptInvitationPage />);

    expect(await screen.findByText('Your account with Nour Clinic')).toBeInTheDocument();
    expect(screen.getByTestId('invitation-customer-summary')).toHaveTextContent('sara.haddad@example.test');
    expect(screen.queryByTestId('invitation-role')).toBeNull();
    expect(screen.queryByText('You have been invited to join a workspace')).toBeNull();
    expect(screen.getByRole('button', { name: 'Open my account' })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByTestId('public-shell')).toHaveAttribute('data-brand', 'workspace'));
    expect(GET).toHaveBeenCalledWith('/api/v1/customer-area/{handle}', { params: { path: { handle: 'nour-clinic' } } });
  });

  it('keeps a staff invitation as it was', async () => {
    GET.mockResolvedValue(ok({ ...preview, customer_account: false, customer_area_path: null }));
    render(<AcceptInvitationPage />);

    expect(await screen.findByTestId('invitation-role')).toHaveTextContent('Your role: Member.');
    expect(screen.getByText('Accept your invitation')).toBeInTheDocument();
    expect(screen.queryByTestId('public-shell')).toBeNull();
  });

  const no = (status: number, code?: string) => Promise.resolve({ error: { error: 'x', details: code ? { code } : undefined }, response: new Response(null, { status }) });

  // WHIT-1749: a link that is too old and a busy server were one sentence.
  it.each([
    [404, 'invitation_unknown', 'isn’t an invitation link we know'],
    [404, 'invitation_used', 'already been accepted'],
    [404, 'invitation_expired', 'has expired'],
    [404, 'invitation_replaced', 'newer invitation'],
    [404, 'invitation_withdrawn', 'withdrawn or declined'],
    [404, 'invitation_closed', 'can’t be used any more. Ask the workspace'],
    [404, undefined, 'isn’t an invitation link we know'],
    [429, undefined, 'wasn’t checked'],
    [500, undefined, 'not in your link'],
  ])('says why a link stops: %s %s', async (status, code, words) => {
    GET.mockReturnValue(no(status, code));
    render(<AcceptInvitationPage />);
    expect(await screen.findByRole('alert')).toHaveTextContent(words);
    expect(screen.queryByRole('button', { name: 'Try again' }) !== null).toBe(status === 429 || status === 500);
  });

  it('speaks of messages to somebody on a list, not of bookings and bills', async () => {
    GET.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/v1/invitations/accept' ? ok({ ...preview, customer_account: true, customer_area_path: '/@learnco/home', for_chats: true }) : ok({ workspace: { brand: null } }))
    );
    render(<AcceptInvitationPage />);
    expect(await screen.findByText('Read announcements and get messages in one place.')).toBeInTheDocument();
    expect(screen.queryByText(/bookings/)).toBeNull();
  });

  it('opens in the email’s language for a visitor, and leaves a signed-in person’s own alone', async () => {
    GET.mockResolvedValue(ok(preview));
    const setLanguage = jest.fn(() => Promise.resolve());
    const words = { currentLanguage: 'en', availableLanguages: [{ code: 'en' }, { code: 'ar' }], isLoading: false, setLanguage, ensureDomain: jest.fn(), getTranslation: (_: string, __: string, english: string) => english };
    const page = () => render(<LanguageContext.Provider value={words as never}><AcceptInvitationPage /></LanguageContext.Provider>);
    mockQuery = 'token=abc&lang=ar';
    const first = page();
    await waitFor(() => expect(setLanguage).toHaveBeenCalledWith('ar'));
    first.unmount();
    setLanguage.mockClear();
    mockUser = { id: 7 };
    page();
    await screen.findByText('Accept your invitation');
    expect(setLanguage).not.toHaveBeenCalled();
    mockUser = null;
    mockQuery = 'token=abc';
  });

  it('sends the language the page was read in, for the new account (WHIT-1840)', async () => {
    GET.mockImplementation((path: string) =>
      path === '/api/v1/invitations/accept'
        ? Promise.resolve(ok({ ...preview, tenant_names: { en: 'CS 201', ar: 'هياكل البيانات CS 201' }, customer_account: true, customer_area_path: '/@nour-clinic/home' }))
        : Promise.resolve(ok({}))
    );
    POST.mockReset().mockResolvedValue(ok({ status: 'joined' }));
    const value = { currentLanguage: 'ar', availableLanguages: [], isLoading: false, getTranslation: (_d: string, _k: string, fallback: string) => fallback, ensureDomain: jest.fn() } as never;
    render(<LanguageContext.Provider value={value}><AcceptInvitationPage /></LanguageContext.Provider>);
    await userEvent.type(await screen.findByLabelText('What do you want to be called?'), 'سارة');
    await userEvent.type(screen.getByLabelText('Choose a password'), 'a-long-enough-password');
    await userEvent.type(screen.getByLabelText('Confirm password'), 'a-long-enough-password');
    await userEvent.click(screen.getByRole('button', { name: 'Open my account' }));
    await waitFor(() => expect(POST).toHaveBeenCalledWith('/api/v1/invitations/accept', { body: { token: 'abc', password: 'a-long-enough-password', name: 'سارة', language: 'ar' } }));
  });

  it('keeps the form when there were too many tries, and says when it was the seats', async () => {
    GET.mockResolvedValue(ok({ ...preview, requires_password: false, customer_account: false, customer_area_path: null }));
    POST.mockReturnValueOnce(no(429)).mockReturnValueOnce(no(409, 'seat_limit'));
    render(<AcceptInvitationPage />);
    const go = await screen.findByRole('button', { name: 'Accept invitation' });
    await userEvent.click(go);
    expect(await screen.findByText(/too many tries/)).toBeInTheDocument();
    await userEvent.click(go);
    expect(await screen.findByText(/reached its staff limit/)).toBeInTheDocument();
  });
});
