/**
 * WHIT-1534: an invitation to a customer's own account reads as one, in the
 * workspace's brand, and never as joining its staff with a role. A staff
 * invitation is unchanged.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useSearchParams: () => new URLSearchParams('token=abc'),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  usePathname: () => '/accept-invitation',
}));

jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, builtOnWhity: true }),
  WorkspaceBrandProvider: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));
jest.mock('@/components/auth/public-shell', () => ({
  PublicShell: ({ children, brand }: { children: React.ReactNode; brand: unknown }) => (
    <div data-testid="public-shell" data-brand={brand ? 'workspace' : 'host'}>
      {children}
    </div>
  ),
}));
jest.mock('@/lib/auth-context', () => ({ useOptionalAuth: () => undefined }));
jest.mock('@/components/sso-login-buttons', () => ({ SsoLoginButtons: () => null }));

const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: jest.fn() },
}));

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

    expect(await screen.findByTestId('invitation-role')).toHaveTextContent('Your role: user.');
    expect(screen.getByText('Accept your invitation')).toBeInTheDocument();
    expect(screen.queryByTestId('public-shell')).toBeNull();
  });
});
