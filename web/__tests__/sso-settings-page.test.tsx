import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import SsoProvidersPage from '@/app/(protected)/admin/settings/sso/page';

/** WHIT-2339: an operator keeps the identity provider for AI apps only. */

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
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 1, tenant_id: tenantId } }) }));
jest.mock('@/components/admin/whity-id-connect-card', () => ({ WhityIdConnectCard: () => null }));

beforeEach(() => {
  tenantId = 0;
  patch.mockReset();
  patch.mockResolvedValue({ data: {}, response: { ok: true, status: 200 } });
  get.mockReset();
  get.mockImplementation(async (path: string) => ({
    data: {
      data:
        path === '/api/v1/settings/global'
          ? {
              global: { 'auth.sso_enabled': 'false', 'auth.sso_link_only': 'false' },
              registry: [
                { key: 'auth.sso_enabled', type: 'bool', default: 'true' },
                { key: 'auth.sso_link_only', type: 'bool', default: 'false' },
              ],
            }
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

test('a workspace’s own administrator does not see it', async () => {
  tenantId = 5;
  render(<SsoProvidersPage />);

  await waitFor(() => expect(get).toHaveBeenCalledWith('/api/v1/identity-providers'));
  expect(screen.queryByText('Identity provider for AI apps only')).not.toBeInTheDocument();
});
