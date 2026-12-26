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
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) },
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

  it('tells a first owner whose account is switched off what to do', async () => {
    GET.mockResolvedValue({ error: { error: 'x', details: { code: 'account_off' } }, response: { ok: false, status: 409 } });
    render(<AcceptInvitationPage />);
    expect(await screen.findByText(/^The account with this address is switched off.*then open the same link again\.$/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument();
  });

  it('tells the first owner what they get, and no role name', async () => {
    GET.mockResolvedValue(ok({ ...preview, inviter_name: null, role_name: 'admin', makes_owner: true }));
    render(<AcceptInvitationPage />);
    expect(await screen.findByText(/Nour Clinic was set up for sara\.h@example\.test, and you will be its owner\./)).toBeInTheDocument();
    expect(screen.getByTestId('invitation-owner')).toBeInTheDocument();
    expect(screen.queryByTestId('invitation-role')).toBeNull();
  });
});
