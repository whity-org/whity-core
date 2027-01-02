/**
 * Make staff: somebody who joined through the join link shows as a customer,
 * and an admin with users:write turns them into staff with a chosen role.
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import UsersPage, { type User } from '@/app/(protected)/admin/users/page';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useToast } from '@/lib/toast-context';

const mockRouterPush = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: mockRouterPush }),
}));

jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 99, tenant_id: 1 }, memberships: [] }),
}));

jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: jest.fn(),
}));

jest.mock('@/lib/toast-context', () => ({
  useToast: jest.fn(),
}));

const mockApiClient = jest.fn();
const mockApiPost = jest.fn();
jest.mock('@/lib/api/client', () => {
  const via = jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient);
  return { ...via, api: { ...via.api, POST: (...args: unknown[]) => mockApiPost(...args) } };
});

jest.mock('@/app/(protected)/admin/users/create-modal', () => ({
  CreateUserModal: () => null,
}));
jest.mock('@/app/(protected)/admin/users/edit-modal', () => ({
  EditUserModal: () => null,
}));
jest.mock('@/app/(protected)/admin/users/delete-modal', () => ({
  DeleteUserModal: () => null,
}));
jest.mock('@/app/(protected)/admin/users/use-role-options', () => ({
  useRoleOptions: () => ({ roleOptions: [{ value: 'researcher', label: 'Researcher' }], isLoadingRoles: false }),
}));

const mockUseCapabilities = useCapabilities as jest.MockedFunction<typeof useCapabilities>;
const mockUseToast = useToast as jest.MockedFunction<typeof useToast>;

/**
 * WC-663f6b6b: useCapabilities now exposes has/hasAny/hasAll (hasPermission is
 * a back-compat alias), so a mock must supply the whole surface.
 */
function setCapabilities(perms: string[]): void {
  const has = (slug: string) => perms.includes(slug);
  mockUseCapabilities.mockReturnValue({
    permissions: perms,
    loading: false,
    has,
    hasAny: (slugs: readonly string[]) => slugs.some(has),
    hasAll: (slugs: readonly string[]) => slugs.every(has),
    hasPermission: has,
  });
}

const CUSTOMER: User = {
  id: 7,
  name: 'rahaf',
  email: 'rahaf@ammanu.edu.jo',
  role: 'applicant',
  tenantId: 1,
  ou_id: null,
  createdAt: '2026-12-01T00:00:00Z',
  accountStatus: 'active',
  kind: 'customer',
};

const STAFF: User = { ...CUSTOMER, id: 8, name: 'amro', email: 'amro@examplebakery.jo', role: 'admin', kind: 'member' };

const addToast = jest.fn();

beforeEach(() => {
  jest.clearAllMocks();
  mockUseToast.mockReturnValue({ addToast } as unknown as ReturnType<typeof useToast>);
  mockApiClient.mockResolvedValue({ ok: true, json: async () => ({ data: [CUSTOMER, STAFF] }) });
  mockApiPost.mockResolvedValue({ data: { data: { ...CUSTOMER, kind: 'member' } }, error: undefined, response: { ok: true } });
});

async function openRowMenu(rowName: string): Promise<HTMLElement> {
  const user = userEvent.setup();
  const row = screen.getByText(rowName).closest('tr');
  const trigger = within(row as HTMLElement).getByRole('button', { name: 'Row actions' });
  await user.click(trigger);
  return await screen.findByRole('menu');
}

describe('UsersPage Make staff', () => {
  it('marks a customer and offers Make staff only for them', async () => {
    setCapabilities(['users:write']);
    render(<UsersPage />);
    await screen.findByText('rahaf');

    expect(within(screen.getByText('rahaf').closest('tr') as HTMLElement).getByText('Customer')).toBeInTheDocument();
    expect(within(await openRowMenu('amro')).queryByText('Make staff')).not.toBeInTheDocument();
  });

  it('hides Make staff without users:write', async () => {
    setCapabilities([]);
    render(<UsersPage />);
    await screen.findByText('rahaf');

    expect(within(await openRowMenu('rahaf')).queryByText('Make staff')).not.toBeInTheDocument();
  });

  it('leads from Workspaces and roles to Make staff, and offers a customer no extra role there', async () => {
    setCapabilities(['users:write']);
    const user = userEvent.setup();
    render(<UsersPage />);
    await screen.findByText('rahaf');

    await user.click(within(await openRowMenu('rahaf')).getByText('Workspaces and roles'));
    await user.click(await screen.findByTestId('memberships-make-staff'));
    expect(await screen.findByTestId('make-staff-role')).toBeInTheDocument();
    expect(screen.queryByText('Grant an additional role')).not.toBeInTheDocument();
  });

  it('sends the chosen role to make-staff', async () => {
    setCapabilities(['users:write']);
    const user = userEvent.setup();
    render(<UsersPage />);
    await screen.findByText('rahaf');

    await user.click(within(await openRowMenu('rahaf')).getByText('Make staff'));
    await user.click(await screen.findByTestId('make-staff-role'));
    await user.click(await screen.findByRole('option', { name: 'Researcher' }));
    await user.click(screen.getByTestId('make-staff-save'));

    await waitFor(() =>
      expect(mockApiPost).toHaveBeenCalledWith('/api/v1/users/{id}/make-staff', {
        params: { path: { id: 7 } },
        body: { role: 'researcher' },
      }),
    );
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('rahaf is now staff', 'success'));
  });
});
