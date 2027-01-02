import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import SsoProvidersPage from '@/app/(protected)/admin/settings/sso/page';

/** WHIT-2339: an operator keeps the identity provider for AI apps only. WHIT-2340: or lets it match people by email. */

const get = jest.fn();
const patch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...args: unknown[]) => get(...args),
    PATCH: (...args: unknown[]) => patch(...args),
  },
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
const capabilities = { loading: false, hasPermission: () => true };
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => capabilities }));
let tenantId = 0;
const nobody = { operator: 0, administrator: 0, two_step: 0, other_account: 0, address: 0 };
const none = { shared: 0, match: 0, linked: 0, by_hand: nobody };
let counts: unknown;
let who: string;
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 1, tenant_id: tenantId } }) }));
jest.mock('@/components/admin/whity-id-connect-card', () => ({ WhityIdConnectCard: () => null }));

beforeEach(() => {
  tenantId = 0;
  counts = { provider: true, members: none, members_customers: none };
  who = 'members';
  patch.mockReset();
  patch.mockResolvedValue({ data: {}, response: { ok: true, status: 200 } });
  get.mockReset();
  get.mockImplementation(async (path: string) => ({
    data: {
      data:
        path === '/api/v1/settings/global'
          ? {
              global: { 'auth.sso_enabled': 'false', 'auth.sso_link_only': 'false', 'auth.ai_app_email_match': 'false', 'auth.ai_app_email_match_who': who },
              registry: [
                { key: 'auth.sso_enabled', type: 'bool', default: 'true' },
                { key: 'auth.sso_link_only', type: 'bool', default: 'false' },
                { key: 'auth.ai_app_email_match', type: 'bool', default: 'false' },
                { key: 'auth.ai_app_email_match_who', type: 'enum', default: 'members', options: ['members', 'members_customers'] },
              ],
            }
          : path === '/api/v1/settings/ai-app-match'
            ? counts
            : [],
    },
    response: { ok: true, status: 200 },
  }));
});

test('says in plain words what the choice does, and saves it alone', async () => {
  render(<SsoProvidersPage />);

  const choice = await screen.findByRole('switch', { name: /Identity provider for AI apps only/ });
  expect(choice).not.toBeChecked();
  expect(screen.getByText(/Nobody can use the provider to sign in, join, accept an invitation or confirm anything/)).toBeInTheDocument();

  fireEvent.click(choice);
  await waitFor(() =>
    expect(patch).toHaveBeenCalledWith('/api/v1/settings/global', { body: { settings: { 'auth.sso_link_only': 'true' } } }),
  );
});

test('matching by email is off, says what is shared and with whom, and is saved alone', async () => {
  render(<SsoProvidersPage />);

  const choice = await screen.findByRole('switch', { name: /Match people by email for AI apps/ });
  expect(choice).not.toBeChecked();
  expect(
    screen.getByText(/the sign-in provider can read the name, email address and language of the people chosen below/),
  ).toBeInTheDocument();
  expect(screen.getByText(/It makes no new account and signs nobody in to this site/)).toBeInTheDocument();

  fireEvent.click(choice);
  await waitFor(() =>
    expect(patch).toHaveBeenCalledWith('/api/v1/settings/global', { body: { settings: { 'auth.ai_app_email_match': 'true' } } }),
  );
});

test('the counts say how many are matched, and how many link by hand and why', async () => {
  counts = { provider: true, members: { shared: 50, match: 41, linked: 3, by_hand: { ...nobody, administrator: 5, two_step: 2 } }, members_customers: none };
  render(<SsoProvidersPage />);

  const box = await screen.findByTestId('email-match-counts');
  expect(box).toHaveTextContent(/Matched by email41/);
  expect(box).toHaveTextContent(/Already linked3/);
  expect(box).toHaveTextContent(/Link their account themselves7/);
  expect(box).toHaveTextContent(/Administrators: .*5/);
  expect(box).toHaveTextContent(/People who have two-step on, or must turn it on2/);
  // A reason nobody has is left out.
  expect(box).not.toHaveTextContent(/another sign-in account/);
});

test('before it is on, says who is shared and how many, for the choice that is saved', async () => {
  counts = {
    provider: true,
    members: { ...none, shared: 12, match: 9 },
    members_customers: { ...none, shared: 20001, match: 19000 },
  };
  const { unmount } = render(<SsoProvidersPage />);

  const shared = await screen.findByTestId('email-match-shared');
  expect(shared).toHaveTextContent(/members only, not customers\. Number of people: 12$/);
  expect(screen.getByTestId('email-match-counts')).toHaveTextContent(/Matched by email9/);
  // Each choice carries its own number, so it is known before it is picked.
  expect(screen.getAllByText('Members only (12)').length).toBeGreaterThan(0);
  unmount();

  who = 'members_customers';
  render(<SsoProvidersPage />);
  const both = await screen.findByTestId('email-match-shared');
  expect(both).toHaveTextContent(/of members and customers\. Number of people: 20001/);
  expect(both).toHaveTextContent(/automatic matching won’t work for new people/);
  expect(screen.getByTestId('email-match-counts')).toHaveTextContent(/Matched by email19000/);
});

test('without a provider there is nobody to count', async () => {
  counts = { provider: false, members: none, members_customers: none };
  render(<SsoProvidersPage />);

  expect(await screen.findByText(/AI apps don’t sign in at a provider here yet/)).toBeInTheDocument();
  expect(screen.queryByTestId('email-match-counts')).not.toBeInTheDocument();
});

test('a workspace’s own administrator does not see it', async () => {
  tenantId = 5;
  render(<SsoProvidersPage />);

  await waitFor(() => expect(get).toHaveBeenCalledWith('/api/v1/identity-providers'));
  expect(screen.queryByText('Identity provider for AI apps only')).not.toBeInTheDocument();
  expect(screen.queryByText('Match people by email for AI apps')).not.toBeInTheDocument();
  expect(get).not.toHaveBeenCalledWith('/api/v1/settings/ai-app-match');
});
