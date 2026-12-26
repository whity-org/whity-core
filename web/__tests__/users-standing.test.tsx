/**
 * WHIT-2091: a workspace suspends somebody here, with a window that also lists
 * the invitations they sent, and gives their access back under the Suspended
 * filter. Switching a whole account off is for whoever runs the installation.
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import UsersPage from '@/app/(protected)/admin/users/page';

jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn() }) }));
let workspace = 1;
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 99, tenant_id: workspace }, memberships: [] }) }));
const has = (slug: string) => ['users:read', 'users:write', 'users:delete'].includes(slug);
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({
    permissions: [], loading: false, has, hasPermission: has,
    hasAny: (slugs: string[]) => slugs.some(has), hasAll: (slugs: string[]) => slugs.every(has),
  }),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
const mockGet = jest.fn();
const mockPost = jest.fn();
const mockDelete = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: jest.fn(),
  api: {
    GET: (...args: unknown[]) => mockGet(...args),
    POST: (...args: unknown[]) => mockPost(...args),
    DELETE: (...args: unknown[]) => mockDelete(...args),
  },
}));

const person = (id: number, name: string, more = {}) => ({
  id, name, displayName: name, email: `${name.toLowerCase()}@example.test`, role: 'user', tenantId: 1, ou_id: null,
  createdAt: '2026-01-01T00:00:00Z', status: 'active', accountStatus: 'active', kind: 'member', ...more,
});
const ok = (data: unknown) => ({ data: { data }, error: undefined, response: { ok: true, status: 200 } });

beforeEach(() => {
  jest.clearAllMocks();
  workspace = 1;
  mockPost.mockResolvedValue(ok({}));
  mockDelete.mockResolvedValue(ok({}));
  mockGet.mockImplementation(async (path: string, options?: { params?: { query?: Record<string, string> } }) => {
    if (path === '/api/v1/users') {
      return ok(options?.params?.query?.membership_status === 'suspended'
        ? [person(9, 'Nour', { status: 'suspended' })]
        : [person(7, 'Omar'), person(8, 'Rana'), person(99, 'Lina'), person(6, 'Fadi', { accountStatus: 'inactive' })]);
    }
    if (path === '/api/v1/workspace/owners') return ok({ owners: [{ profile_id: 8 }] });
    if (path === '/api/v1/invitations') return ok([{ id: 1, email: 'own2@example.test', status: 'pending', invited_by: 7 }]);
    return { data: undefined, error: {}, response: { ok: false, status: 403 } };
  });
});

const menu = async (name: string) => {
  const row = (await screen.findByText(name)).closest('tr') as HTMLElement;
  await userEvent.click(within(row).getByRole('button', { name: 'Row actions' }));
  return screen.findByRole('menu');
};

test('suspends from a window that lists what they sent, and says where to find them', async () => {
  render(<UsersPage />);
  await userEvent.click(within(await menu('Omar')).getByText('Suspend'));
  const window = await screen.findByRole('alertdialog');
  expect(await within(window).findByRole('checkbox', { name: 'own2@example.test' })).toBeChecked();
  await userEvent.click(within(window).getByRole('button', { name: 'Suspend' }));
  await waitFor(() => expect(mockDelete).toHaveBeenCalledWith('/api/v1/invitations/{id}', { params: { path: { id: 1 } } }));
  expect(mockPost).toHaveBeenCalledWith('/api/v1/users/{id}/suspend', { params: { path: { id: 7 } } });
  expect(addToast).toHaveBeenCalledWith(expect.stringContaining('Suspended filter'), 'success');
});

test('a refusal says why, and revokes nothing', async () => {
  mockPost.mockResolvedValue({ error: { details: { reason: 'exceeds_your_access' } }, response: { ok: false, status: 403 } });
  render(<UsersPage />);
  await userEvent.click(within(await menu('Omar')).getByText('Suspend'));
  await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Suspend' }));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('access you don’t have'), 'error'));
  expect(mockDelete).not.toHaveBeenCalled();
});

test.each(['Rana', 'Lina'])('%s can’t be suspended from the list', async (name) => {
  render(<UsersPage />);
  await screen.findByText('Omar');
  await waitFor(() => expect(mockGet).toHaveBeenCalledWith('/api/v1/workspace/owners', expect.anything()));
  expect(within(await menu(name)).queryByText('Suspend')).toBeNull();
});

test('a workspace can’t switch a whole account off, but can switch one back on', async () => {
  const { unmount } = render(<UsersPage />);
  expect(within(await menu('Omar')).queryByText('Deactivate')).toBeNull();
  unmount();
  render(<UsersPage />);
  expect(within(await menu('Fadi')).getByText('Reactivate')).toBeInTheDocument();
});

test('whoever runs the installation still can', async () => {
  workspace = 0;
  render(<UsersPage />);
  const items = within(await menu('Omar'));
  expect(items.getByText('Deactivate')).toBeInTheDocument();
  // Another workspace's person: which one is meant would be a guess.
  expect(items.queryByText('Suspend')).toBeNull();
});

test('the Suspended filter gives access back', async () => {
  render(<UsersPage />);
  await screen.findByText('Omar');
  await userEvent.click(within(screen.getByTestId('users-filters')).getByRole('button', { name: 'Suspended' }));
  const items = within(await menu('Nour'));
  expect(items.queryByText('Suspend')).toBeNull();
  await userEvent.click(items.getByText('Give access back'));
  await waitFor(() => expect(mockPost).toHaveBeenCalledWith('/api/v1/users/{id}/give-access-back', { params: { path: { id: 9 } } }));
});

test('no free place is said with the number of places', async () => {
  mockPost.mockResolvedValue({ error: { details: { code: 'seat_limit', limit: 3 } }, response: { ok: false, status: 409 } });
  render(<UsersPage />);
  await screen.findByText('Omar');
  await userEvent.click(within(screen.getByTestId('users-filters')).getByRole('button', { name: 'Suspended' }));
  await userEvent.click(within(await menu('Nour')).getByText('Give access back'));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('All 3 staff places'), 'error'));
});
