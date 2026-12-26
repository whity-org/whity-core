/**
 * WHIT-1980: an invited person says what they want to be called, and is in
 * after choosing a password. Only the server says who that is.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

jest.mock('next/navigation', () => ({
  useSearchParams: () => new URLSearchParams('token=abc'),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  usePathname: () => '/accept-invitation',
}));
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, builtOnWhity: true }),
  useHomePath: () => '/dashboard',
}));
jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
jest.mock('@/lib/auth-context', () => ({ useOptionalAuth: () => undefined }));
jest.mock('@/components/sso-login-buttons', () => ({ SsoLoginButtons: () => null }));
jest.mock('@/lib/backup-codes', () => ({ downloadBackupCodes: jest.fn() }));
jest.mock('@/components/TwoFactorSettings', () => ({
  TwoFactorSetupWizard: ({ bearerToken, onComplete }: { bearerToken: string; onComplete: (codes: string[]) => void }) => (
    <button onClick={() => onComplete(['1'])}>set up with {bearerToken}</button>
  ),
}));
const mockOpen = jest.fn();
jest.mock('@/lib/open-page', () => ({ openPage: (path: string) => mockOpen(path) }));

const GET = jest.fn();
const POST = jest.fn();
const OPENED = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => (a[0] === '/api/v1/invitations/opened' ? Promise.resolve(OPENED(...a)) : POST(...a)) },
}));

import AcceptInvitationPage from '@/app/accept-invitation/page';

const ok = (data: unknown) => ({ data: { data }, response: new Response(null, { status: 200 }) });
const preview = {
  email: 'sara.h@example.test',
  tenant_name: 'Nour Clinic',
  requires_password: true,
  password_sign_in: true,
  suggested_name: null as string | null,
  inviter_name: 'Omar',
  role_name: 'user',
};
const PASSWORD = 'a long and unusual passphrase';

async function choose(name?: string) {
  const user = userEvent.setup();
  render(<AcceptInvitationPage />);
  const field = await screen.findByLabelText('What do you want to be called?');
  if (name !== undefined) {
    await user.clear(field);
    if (name !== '') await user.type(field, name);
  }
  await user.type(screen.getByLabelText('Choose a password'), PASSWORD);
  await user.type(screen.getByLabelText('Confirm password'), PASSWORD);
  await user.click(screen.getByRole('button', { name: /Accept invitation|Open my account/ }));
  return user;
}

describe('an invited person’s name and way in', () => {
  beforeEach(() => {
    [GET, POST, mockOpen].forEach((mock) => mock.mockReset());
    GET.mockResolvedValue(ok(preview));
  });

  // The server's sentence is English only, so the page never shows it.
  it.each([
    [{ code: 'password_known' }, 'Many people use this password'],
    [{ code: 'password_long' }, 'too long. Choose a shorter one'],
    [{ code: 'password_short' }, 'choose a stronger password'],
    [{ field: 'name' }, 'Write your name with letters'],
    [undefined, 'choose a stronger password'],
  ])('says in its own words what to change: %j', async (details, words) => {
    POST.mockResolvedValue({ error: { error: 'Server English', details }, response: new Response(null, { status: 422 }) });
    await choose('Sara');
    expect(await screen.findByText((text) => text.includes(words))).toBeInTheDocument();
    expect(screen.queryByText(/Server English/)).toBeNull();
    expect(screen.getByLabelText('Choose a password')).toHaveValue(PASSWORD);
  });

  it('says a password is too long before sending it, counting Arabic as the server does', async () => {
    const user = userEvent.setup();
    render(<AcceptInvitationPage />);
    await user.type(await screen.findByLabelText('What do you want to be called?'), 'Sara');
    for (const label of ['Choose a password', 'Confirm password']) {
      await user.click(screen.getByLabelText(label));
      await user.paste('س'.repeat(37));
    }
    await user.click(screen.getByRole('button', { name: 'Accept invitation' }));
    expect(await screen.findByText(/too long/)).toBeInTheDocument();
    expect(POST).not.toHaveBeenCalled();
  });

  it.each([
    ['suspended', 'Ask one of its administrators'],
    ['seat_limit', 'Ask an administrator to make room'],
    ['invitation_closed', 'Ask the workspace for a new one'],
    ['invitation_withdrawn', 'Ask whoever invited you'],
  ])('says what to do when it stops after the password: %s', async (code, words) => {
    POST.mockResolvedValue({ error: { error: 'Server English', details: { code } }, response: new Response(null, { status: 409 }) });
    await choose('Sara');
    expect(await screen.findByRole('alert')).toHaveTextContent(words);
  });

  it('asks for the name first, and opens the app when the server signed them in', async () => {
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: true }));
    await choose('سارة');

    await waitFor(() => expect(mockOpen).toHaveBeenCalledWith('/dashboard'));
    expect(POST.mock.calls[0]?.[1]).toEqual({ body: { token: 'abc', password: PASSWORD, name: 'سارة' } });
    expect(screen.queryByText('Continue to sign in')).toBeNull();
  });

  it('starts from the inviter’s name and lands on the account the invitation was about', async () => {
    GET.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/v1/invitations/accept' ? ok({ ...preview, suggested_name: 'Mrs Haddad', customer_area_path: '/@nour/home' }) : ok({ workspace: { brand: null } }))
    );
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: true }));
    await choose();

    await waitFor(() => expect(mockOpen).toHaveBeenCalledWith('/@nour/home'));
    expect((POST.mock.calls[0]?.[1] as { body: { name: string } }).body.name).toBe('Mrs Haddad');
  });

  it('sends nothing without a name', async () => {
    await choose('');
    expect(await screen.findByText('Write what you want to be called')).toBeInTheDocument();
    expect(POST).not.toHaveBeenCalled();
  });

  it('sends everybody else to the sign-in page', async () => {
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: false }));
    await choose('Sara');
    expect(await screen.findByRole('link', { name: 'Continue to sign in' })).toHaveAttribute('href', '/login');
    expect(mockOpen).not.toHaveBeenCalled();
  });

  it('sets up the second step before anything is shown', async () => {
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: false, enrollment_token: 'one-time' }));
    const user = await choose('Sara');
    await user.click(await screen.findByRole('button', { name: 'set up with one-time' }));
    expect(await screen.findByRole('link', { name: 'Continue to sign in' })).toBeInTheDocument();
    expect(mockOpen).not.toHaveBeenCalled();
  });

  it('asks nobody with an account for a name', async () => {
    GET.mockResolvedValue(ok({ ...preview, requires_password: false }));
    render(<AcceptInvitationPage />);
    expect(await screen.findByRole('button', { name: 'Accept invitation' })).toBeInTheDocument();
    expect(screen.queryByLabelText('What do you want to be called?')).toBeNull();
  });
});
