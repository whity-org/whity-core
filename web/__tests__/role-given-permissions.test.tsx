/**
 * Visit records on a role's page (WHIT-1778): says what it opens, also for the
 * reader's own role, and gives it only after "Confirm it's you".
 */
import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { RoleRecordScreen, type RolesAdapter, type RoleWithPermissions } from '@whity/features/roles';
import { createRolesAdapter } from '@/lib/roles-adapter';
import { GivenPermissions } from '@/components/roles/given-permissions';

const mockGet = jest.fn();
const mockPost = jest.fn();
const mockToast = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: jest.fn(),
  api: { GET: (...args: unknown[]) => mockGet(...args), POST: (...args: unknown[]) => mockPost(...args) },
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));

const NOTES = 'calendar:visit_notes';
const OPENS = /Whoever has this role can read visit notes, forms and files, and add to them\./;
const ok = (data: unknown) => ({ data: { data }, response: { ok: true } });
const answer = (over: { has?: boolean; yours?: boolean; private?: boolean } = {}) => ({
  permissions: [{ name: NOTES, has: over.has ?? false }],
  yours: over.yours ?? false,
  private: over.private ?? false,
});

async function show(props: Partial<React.ComponentProps<typeof GivenPermissions>> = {}) {
  await act(async () => {
    render(<GivenPermissions roleId={7} permissions={[]} onGiven={jest.fn()} onPeopleAdded={jest.fn()} {...props} />);
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  mockGet.mockResolvedValue(ok(answer()));
});

it('says what it opens, and that it is their own role', async () => {
  await show();
  expect(screen.getByText(OPENS)).toBeInTheDocument();
  expect(screen.queryByText(/one of your own roles/)).toBeNull();

  mockGet.mockResolvedValue(ok(answer({ yours: true })));
  await show({ roleId: 8 });
  expect(screen.getByText(/one of your own roles/)).toBeInTheDocument();
});

it('gives it after the code, and a wrong code gives nothing', async () => {
  const onGiven = jest.fn();
  await show({ onGiven });
  mockPost.mockResolvedValueOnce(ok({ method: 'totp', email_hint: null }));
  fireEvent.click(screen.getByRole('button', { name: 'Allow visit records' }));
  expect(screen.getAllByText(OPENS).length).toBe(2);
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  });
  expect(mockPost).toHaveBeenLastCalledWith('/api/v1/roles/{id}/given-permissions/identity-check', {
    params: { path: { id: 7 } },
    body: { permission: NOTES },
  });

  mockPost.mockResolvedValueOnce({ error: { details: { reason: 'identity_check_failed' } }, response: { ok: false } });
  const type = (code: string) =>
    act(async () => {
      fireEvent.change(screen.getAllByRole('textbox')[0], { target: { value: code } });
    });
  await screen.findByRole('dialog');
  await type('111111');
  expect(await screen.findByText('That code is not right or has expired.')).toBeInTheDocument();
  expect(onGiven).not.toHaveBeenCalled();

  mockPost.mockResolvedValueOnce(ok(answer({ has: true })));
  await type('222222');
  await waitFor(() => expect(onGiven).toHaveBeenCalledWith(NOTES));
  expect(mockPost).toHaveBeenLastCalledWith('/api/v1/roles/{id}/given-permissions', {
    params: { path: { id: 7 } },
    body: { permission: NOTES, code: '222222' },
  });
});

it('offers nothing for a private role, one that has it, or somebody who may not', async () => {
  mockGet.mockResolvedValue(ok(answer({ private: true })));
  await show();
  expect(screen.getByText(/Not possible here/)).toBeInTheDocument();
  expect(screen.queryByRole('button')).toBeNull();

  mockGet.mockResolvedValue(ok(answer({ has: true })));
  await show({ roleId: 8, permissions: [NOTES] });
  expect(screen.getByText(/untick it in the table above and save. That needs a computer/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Allow visit records' })).toBeNull();

  mockGet.mockResolvedValue({ error: {}, response: { ok: false } });
  await show({ roleId: 9 });
  expect(screen.getAllByTestId('role-visit-records')).toHaveLength(2);
});

it('keeps the tick on the page, with other unsaved changes', async () => {
  const see = { id: 1, name: 'users:read', description: 'Read users', area: 'users', areaLabel: 'Users', areaGroup: 'people', actions: ['see'] };
  const notes = { id: 2, name: NOTES, description: 'Visit records', area: 'calendar', areaLabel: 'Calendar', areaGroup: 'work', actions: ['see'] };
  const editable = { state: 'editable', denial: null };
  const role = { id: 7, name: 'Clinic', description: 'Doctors', manageable: true, global: false, permissions: [see], sections: { details: editable, permissions: editable } };
  const updateRole = jest.fn().mockResolvedValue('ok');
  const adapter = {
    getRole: jest.fn().mockResolvedValue(role as unknown as RoleWithPermissions),
    getRoleAssignments: jest.fn().mockResolvedValue({ assignments: [], total: 0 }),
    getRoleActivity: jest.fn().mockResolvedValue([]),
    listPermissions: jest.fn().mockResolvedValue([see, notes]),
    updateRole,
  } as unknown as RolesAdapter;
  render(
    <RoleRecordScreen
      adapter={adapter}
      roleId={7}
      t={(key, fallback) => fallback ?? key}
      onBack={jest.fn()}
      accessPanel={({ permissions, onGiven }) => (
        <button onClick={() => onGiven(NOTES)}>has {permissions.join(' ')}</button>
      )}
    />
  );
  fireEvent.change(await screen.findByDisplayValue('Clinic'), { target: { value: 'Surgery' } });
  fireEvent.mouseDown(screen.getByRole('tab', { name: 'Access' }), { button: 0 });
  fireEvent.click(await screen.findByRole('button', { name: 'has users:read' }));
  expect(await screen.findByRole('button', { name: `has users:read ${NOTES}` })).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(updateRole).toHaveBeenCalledWith(7, expect.objectContaining({ name: 'Surgery', permissions: [1, 2] })));
});

const editableRole = (over: object) =>
  ({
    id: 7,
    name: 'Clinic',
    description: 'Doctors',
    manageable: true,
    global: false,
    private: false,
    permissions: [],
    sections: { details: { state: 'editable', denial: null }, permissions: { state: 'editable', denial: null } },
    ...over,
  }) as unknown as RoleWithPermissions;

const screenFor = (role: RoleWithPermissions, updateRole = jest.fn(), props: object = {}) => (
  <RoleRecordScreen
    adapter={
      {
        getRole: jest.fn().mockResolvedValue(role),
        getRoleAssignments: jest.fn().mockResolvedValue({ assignments: [], total: 0 }),
        getRoleActivity: jest.fn().mockResolvedValue([]),
        listPermissions: jest.fn().mockResolvedValue([]),
        updateRole,
      } as unknown as RolesAdapter
    }
    roleId={7}
    t={(key, fallback) => fallback ?? key}
    onBack={jest.fn()}
    {...props}
  />
);

it('says why a role that opens visit records can not be private', async () => {
  render(screenFor(editableRole({ mayBePrivate: false })));
  expect(await screen.findByRole('switch', { name: 'Keep these people private' })).toBeDisabled();
  expect(screen.getByText(/can read visit records can't be private/)).toBeInTheDocument();
});

it('says it too when only the server knew', async () => {
  const request = jest.fn().mockResolvedValue({ status: 409, body: { error: 'x', details: { code: 'private_role' } } });
  const { updateRole } = createRolesAdapter({ request });
  render(screenFor(editableRole({ mayBePrivate: true }), updateRole as jest.Mock));
  fireEvent.click(await screen.findByRole('switch', { name: 'Keep these people private' }));
  fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  expect(await screen.findByRole('alert')).toHaveTextContent(/can't be private/);
});

it('comes back to the code question after signing in again', async () => {
  const check = { method: 'fresh_sign_in', email_hint: null, provider_key: 'id', purpose: 'role-permission:7-calendar-visit_notes' };
  window.sessionStorage.setItem(
    'whity.identity-check.resume',
    JSON.stringify({ path: '/admin/roles/7', at: Date.now(), state: { action: 'give-visit-notes', roleId: 7, check } })
  );
  window.history.replaceState(null, '', '/admin/roles/7?identity_check=signed_in');
  render(
    screenFor(editableRole({}), jest.fn(), {
      startOnAccess: true,
      accessPanel: (panel: React.ComponentProps<typeof GivenPermissions>) => <GivenPermissions {...panel} />,
    })
  );
  expect(await screen.findByText(/You signed in again/)).toBeInTheDocument();
});

it('adds the chosen people with a code, after saying what they will read', async () => {
  const onPeopleAdded = jest.fn();
  mockGet.mockImplementation((path: string) =>
    Promise.resolve(
      path === '/api/v1/users'
        ? {
            data: {
              data: [
                { id: 3, name: 'Mona', email: 'mona@example.test', kind: 'member' },
                { id: 4, name: 'Monir', email: 'm@example.test', kind: 'customer' },
              ],
              pagination: { page: 1, totalPages: 1, total: 2 },
            },
            response: { ok: true },
          }
        : ok(answer({ has: true }))
    )
  );
  await show({ permissions: [NOTES], onPeopleAdded });
  fireEvent.click(screen.getByRole('button', { name: 'Add people' }));
  expect(screen.getByText(/will be able to read the visit notes, forms and files of every customer/)).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled();
  fireEvent.change(await screen.findByPlaceholderText('Search by name'), { target: { value: 'mon' } });
  expect(screen.queryByText('Monir')).toBeNull();
  fireEvent.click(await screen.findByText('Mona'));

  mockPost.mockResolvedValueOnce(ok({ method: 'totp', email_hint: null }));
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  });
  mockPost.mockResolvedValueOnce(ok({ added: 1, invited: null, delivery: null, link: null }));
  await screen.findByText('Enter the code from your authenticator app.');
  await act(async () => {
    fireEvent.change(screen.getAllByRole('textbox')[0], { target: { value: '222222' } });
  });
  expect(mockPost).toHaveBeenLastCalledWith('/api/v1/roles/{id}/given-permissions/people', {
    params: { path: { id: 7 } },
    body: { profile_ids: [3], code: '222222' },
  });
  expect(onPeopleAdded).toHaveBeenCalled();
});

it('hands over the link when this server sends no email', async () => {
  mockGet.mockImplementation((path: string) =>
    Promise.resolve(
      path === '/api/v1/users'
        ? { data: { data: [], pagination: { page: 1, totalPages: 1, total: 0 } }, response: { ok: true } }
        : ok(answer({ has: true }))
    )
  );
  await show({ permissions: [NOTES] });
  fireEvent.click(screen.getByRole('button', { name: 'Add people' }));
  fireEvent.change(screen.getByLabelText('Or invite somebody by email'), { target: { value: 'dr@example.test' } });
  mockPost.mockResolvedValueOnce(ok({ method: 'totp', email_hint: null }));
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  });
  mockPost.mockResolvedValueOnce(ok({ added: 0, invited: 'dr@example.test', delivery: 'off', link: 'https://app.test/i?token=x' }));
  await screen.findByText('Enter the code from your authenticator app.');
  await act(async () => {
    fireEvent.change(screen.getAllByRole('textbox')[0], { target: { value: '222222' } });
  });
  expect(await screen.findByText('No email was sent')).toBeInTheDocument();
  expect(screen.getByDisplayValue('https://app.test/i?token=x')).toBeInTheDocument();
});
