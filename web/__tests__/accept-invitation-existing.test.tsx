/**
 * The invitation page for somebody who already has an account: it says who is
 * signed in here, what accepting changes, and where to go next.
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
jest.mock('@/components/sso-login-buttons', () => ({ SsoLoginButtons: () => null }));
jest.mock('@/components/TwoFactorSettings', () => ({ TwoFactorSetupWizard: () => null }));
const mockOpen = jest.fn();
jest.mock('@/lib/open-page', () => ({ openPage: (path: string) => mockOpen(path) }));

const switchTenant = jest.fn();
const logout = jest.fn();
let mockAuth: Record<string, unknown> | undefined;
jest.mock('@/lib/auth-context', () => ({ useOptionalAuth: () => mockAuth }));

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
  requires_password: false,
  existing_account: true,
  password_sign_in: true,
  suggested_name: null as string | null,
  inviter_name: 'Omar',
  role_name: 'editor',
  reader: null as string | null,
  tenant_id: null as number | null,
};
const signedIn = (name: string, memberships: unknown[] = []) => {
  mockAuth = {
    user: { id: 5, email: 'private@example.test', display_name: name, role: 'user', tenant_id: 1 },
    memberships,
    isLoading: false,
    sessionChanged: jest.fn().mockResolvedValue(undefined),
    switchTenant,
    logout,
  };
};
const accept = async () => userEvent.click(await screen.findByRole('button', { name: 'Accept invitation' }));

describe('an invited person who already has an account', () => {
  beforeEach(() => {
    [GET, POST, OPENED, mockOpen, switchTenant, logout].forEach((mock) => mock.mockReset());
    mockAuth = undefined;
    GET.mockResolvedValue(ok(preview));
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: false }));
  });

  it('tells once that the link was opened, and not when somebody else is signed in', async () => {
    const { unmount } = render(<AcceptInvitationPage />);
    await screen.findByRole('button', { name: 'Accept invitation' });
    await waitFor(() => expect(OPENED).toHaveBeenCalledTimes(1));
    expect(OPENED).toHaveBeenCalledWith('/api/v1/invitations/opened', { body: { token: 'abc' } });
    unmount();

    signedIn('Omar');
    GET.mockResolvedValue(ok({ ...preview, reader: 'other' }));
    render(<AcceptInvitationPage />);
    await screen.findByText(/Omar is signed in on this browser/);
    expect(OPENED).toHaveBeenCalledTimes(1);
  });

  it('opens the workspace they joined when they are signed in themselves', async () => {
    signedIn('Sara', [{ tenant_id: 7, tenant_name: 'Nour Clinic', role: 'viewer' }]);
    GET.mockResolvedValue(ok({ ...preview, reader: 'invitee', tenant_id: 7 }));
    render(<AcceptInvitationPage />);
    await accept();

    expect(await screen.findByText('You’ve joined Nour Clinic.')).toBeInTheDocument();
    expect(screen.getByText('Your role: Viewer.')).toBeInTheDocument();
    expect(screen.queryByText(/Sign in to continue/)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Open Nour Clinic' }));
    await waitFor(() => expect(mockOpen).toHaveBeenCalledWith('/dashboard'));
    expect(switchTenant).toHaveBeenCalledWith(7, { land: false });
  });

  it('leaves a way on when the workspace does not open', async () => {
    signedIn('Sara');
    switchTenant.mockRejectedValue(new Error('no'));
    logout.mockResolvedValue(undefined);
    GET.mockResolvedValue(ok({ ...preview, reader: 'invitee', tenant_id: 7 }));
    render(<AcceptInvitationPage />);
    await accept();
    await userEvent.click(await screen.findByRole('button', { name: 'Open Nour Clinic' }));

    expect(await screen.findByText(/^It didn’t open\./)).toBeInTheDocument();
    expect(mockOpen).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Sign out and continue' }));
    await waitFor(() => expect(mockOpen).toHaveBeenCalledWith('/login'));
  });

  it('says who is signed in, by name and never by address, and signs them out first', async () => {
    signedIn('Omar');
    logout.mockRejectedValueOnce(new Error('offline')).mockResolvedValue(undefined);
    GET.mockResolvedValue(ok({ ...preview, reader: 'other' }));
    render(<AcceptInvitationPage />);

    expect(await screen.findByText('Omar is signed in on this browser. This invitation is for sara.h@example.test.')).toBeInTheDocument();
    await accept();
    expect(await screen.findByText(/Omar is still signed in on this browser/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Sign out and continue' }));
    expect(await screen.findByText('Signing out didn’t work. Try again.')).toBeInTheDocument();
    expect(mockOpen).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Sign out and continue' }));
    await waitFor(() => expect(mockOpen).toHaveBeenCalledWith('/login'));
    expect(logout).toHaveBeenCalledWith({ confirmed: true });
    expect(document.body.textContent).not.toContain('private@example.test');
  });

  it('names nobody whose only name is an address', async () => {
    signedIn('private@example.test');
    GET.mockResolvedValue(ok({ ...preview, reader: 'other' }));
    render(<AcceptInvitationPage />);

    expect(await screen.findByText(/^Somebody else is signed in on this browser/)).toBeInTheDocument();
    expect(document.body.textContent).not.toContain('private@example.test');
  });

  it('shows the real role to the person themselves only', async () => {
    const { unmount } = render(<AcceptInvitationPage />);
    expect(await screen.findByText('The role in this invitation: Editor.')).toBeInTheDocument();
    expect(screen.queryByText(/Your role/)).toBeNull();
    unmount();

    signedIn('Sara', [{ tenant_id: 7, tenant_name: 'Nour Clinic', role: 'viewer' }]);
    GET.mockResolvedValue(ok({ ...preview, reader: 'invitee', tenant_id: 7 }));
    render(<AcceptInvitationPage />);
    expect(await screen.findByText('You are in this workspace already. Your role: Viewer. Accepting changes nothing.')).toBeInTheDocument();
    expect(screen.queryByText(/editor/)).toBeNull();
  });

  it('says that the chosen password replaces one somebody else gave them', async () => {
    GET.mockResolvedValue(ok({ ...preview, requires_password: true, suggested_name: 'Sara' }));
    render(<AcceptInvitationPage />);

    expect(await screen.findByText(/The password you choose here replaces the one it has/)).toBeInTheDocument();
  });

  it('offers a way out when it cannot tell whether the reader is the invitee', async () => {
    signedIn('Sara');
    render(<AcceptInvitationPage />);
    expect(await screen.findByRole('button', { name: 'Accept invitation' })).toBeInTheDocument();
    expect(screen.queryByText(/signed in on this browser/)).toBeNull();
    await accept();
    expect(await screen.findByRole('button', { name: 'Sign out and continue' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Continue to sign in' })).toBeNull();
  });

  it('says which password counts when the account was made meanwhile', async () => {
    GET.mockResolvedValue(ok({ ...preview, requires_password: true, existing_account: false, suggested_name: 'Sara' }));
    POST.mockResolvedValue(ok({ status: 'joined', message: '', signed_in: false, password_kept: true }));
    render(<AcceptInvitationPage />);
    expect(await screen.findByText('Your role: Editor.')).toBeInTheDocument();
    expect(screen.queryByText(/replaces the one it has/)).toBeNull();
    await userEvent.type(screen.getByLabelText('Choose a password'), 'a long and unusual passphrase');
    await userEvent.type(screen.getByLabelText('Confirm password'), 'a long and unusual passphrase');
    await accept();

    expect(await screen.findByText('This account already has a password. Sign in with that one.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue to sign in' })).toHaveAttribute('href', '/login');
  });
});
