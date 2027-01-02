/**
 * My workspaces (WHIT-1365): the list and one workspace, what waits for an
 * answer, and when the menu item shows at all.
 */
import React from 'react';
import { render, renderHook, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const push = jest.fn();
let routeId = '7';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push }),
  useParams: () => ({ id: routeId }),
}));

const switchTenant = jest.fn();
const sessionChanged = jest.fn();
const refreshAuth = jest.fn();
const logout = jest.fn();
let memberships: { tenant_id: number; role: string; is_owner?: boolean; kind?: string }[] = [];
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 1, tenant_id: 7 }, memberships, switchTenant, sessionChanged, refreshAuth, logout }),
}));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ refresh: async () => undefined }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

let createState: { allowed: boolean; reason: string | null } | null = null;
let canCreate = false;
jest.mock('@/lib/use-workspace-create', () => ({
  useWorkspaceCreateState: () => createState,
  useCanOfferWorkspaceCreate: () => canCreate,
}));

const mockGet = jest.fn();
const mockPost = jest.fn();
const mockPatch = jest.fn();
const mockDelete = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...args: unknown[]) => mockGet(...args),
    POST: (...args: unknown[]) => mockPost(...args),
    PATCH: (...args: unknown[]) => mockPatch(...args),
    DELETE: (...args: unknown[]) => mockDelete(...args),
  },
}));

import MyWorkspacesPage from '@/app/(protected)/workspaces/page';
import MyWorkspacePage from '@/app/(protected)/workspaces/[id]/page';
import { forgetLeftWorkspace, leftWorkspace } from '@/lib/workspaces/left-workspace';
import { forgetWaiting, useCanManageWorkspaces } from '@/lib/workspaces/my-workspaces';

const ok = (data: unknown) => ({ data: { data }, response: { ok: true, status: 200 } });
const refused = (status: number, code?: string) => ({
  error: { error: 'No', details: { code } },
  response: { ok: false, status },
});

const northwind = {
  id: 7,
  name: 'Northwind',
  name_language: 'en',
  names: { en: 'Northwind' },
  handle: 'ws-abc123',
  handle_generated: true,
  logo_url: null,
  logo_dark_url: null,
  kind: 'member',
  role: 'admin',
  roles: ['admin'],
  is_owner: true,
  owners: [
    { profile_id: 1, name: 'Sara' },
    { profile_id: 2, name: 'Amro' },
  ],
  plan: { name: 'Team', state: 'read_only', trial_ends_at: null },
  staff_count: 4,
  can_invite: true,
  closes_at: null,
  invite_roles: [{ id: 3, name: 'user' }],
};
const orbit = { ...northwind, id: 8, name: 'Orbit', names: { en: 'Orbit' }, handle: 'orbit', is_owner: false, can_invite: false, invite_roles: [], owners: [{ profile_id: 9, name: 'Omar' }], plan: null };
const sunrise = { ...orbit, id: 9, name: 'Sunrise', names: { en: 'Sunrise' }, handle: 'sunrise', kind: 'customer', role: 'customer', roles: ['customer'], staff_count: null };
const invitation = {
  id: 31,
  tenant_id: 12,
  workspace_name: 'Learnco',
  email: 'sara@example.test',
  role_name: 'admin',
  inviter_name: 'Lina',
  kind: 'member',
  expires_at: '2027-01-01 10:00:00',
  created_at: '2026-12-22 10:00:00',
};

const deletion = {
  available: false,
  closing: null,
  days: 14,
  type_to_confirm: 'northwind',
  blocks: [],
  has_copy: false,
  counts: { members: 4, contacts: 120, documents: 0, conversations: 0, invoices: 3, bookings: 2, file_bytes: 0 },
  bookings: { count: 1, first: [{ id: 5, starts_at: '2027-01-01T09:00:00Z', customer_name: 'Rana', service_name: { en: 'Haircut', ar: 'قص شعر' } }] },
  plugins_without_copy: ['Stock'],
  own_storage: false,
  backup_days: null as number | null,
};
let deletionState: unknown = deletion;

function serve(mine: { workspaces?: unknown[]; offers?: unknown[]; invitations?: unknown[] }, one: unknown = northwind) {
  mockGet.mockImplementation((path: string) => {
    if (path === '/api/v1/me/workspaces') return Promise.resolve(ok({ workspaces: [], offers: [], invitations: [], ...mine }));
    if (path === '/api/v1/me/workspaces/{workspaceId}') return Promise.resolve(one === null ? refused(404, 'not_found') : ok(one));
    if (path.endsWith('/deletion')) return Promise.resolve(ok(deletionState));
    if (path.endsWith('/export')) return Promise.resolve(ok({ export: null, next_allowed_at: null }));
    if (path.endsWith('/owners')) return Promise.resolve(ok({ owners: [], offers: [], candidates: [], is_owner: true }));
    throw new Error(`unexpected ${path}`);
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  forgetWaiting();
  routeId = '7';
  deletionState = deletion;
  memberships = [{ tenant_id: 7, role: 'user' }];
  createState = { allowed: false, reason: 'disabled' };
  canCreate = false;
  switchTenant.mockResolvedValue(undefined);
  sessionChanged.mockResolvedValue(undefined);
  refreshAuth.mockResolvedValue(undefined);
  logout.mockResolvedValue(undefined);
  serve({});
});

describe('the list', () => {
  it('groups the workspaces and says each role and plan in plain words', async () => {
    serve({ workspaces: [northwind, orbit, sunrise] });
    render(<MyWorkspacesPage />);

    const mine = await screen.findByTestId('my-workspace-7');
    expect(within(mine).getByText('Owner with Amro')).toBeInTheDocument();
    expect(within(mine).getByText('Read-only until paid')).toBeInTheDocument();
    expect(within(mine).getByText('You’re here')).toBeInTheDocument();
    for (const group of ['Yours', 'Where you work', 'Where you’re a customer']) {
      expect(screen.getByRole('heading', { name: group })).toBeInTheDocument();
    }
    const customer = screen.getByTestId('my-workspace-9');
    expect(within(customer).getByText('Customer')).toBeInTheDocument();
    expect(within(customer).queryByText(/Staff/)).toBeNull();
    // Deleting is on the workspace's own page.
    expect(screen.queryByText(/delete/i)).toBeNull();
    expect(screen.queryByRole('link', { name: 'Create workspace' })).toBeNull();
  });

  it('opens another workspace by switching first', async () => {
    serve({ workspaces: [northwind, orbit] });
    render(<MyWorkspacesPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Open Orbit' }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
    expect(switchTenant).toHaveBeenCalledWith(8, { land: false });
  });

  it('accepts an invitation and refreshes the switcher', async () => {
    serve({ workspaces: [northwind], invitations: [invitation] });
    mockPost.mockResolvedValue(ok({ status: 'joined' }));
    render(<MyWorkspacesPage />);
    expect(await screen.findByText('Lina invited you to Learnco as Admin')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Accept' }));
    await waitFor(() => expect(sessionChanged).toHaveBeenCalledWith({ here: false }));
    expect(mockPost).toHaveBeenCalledWith('/api/v1/me/workspaces/invitations/{id}/accept', { params: { path: { id: 31 } } });
    expect(addToast).toHaveBeenCalledWith('You joined Learnco.', 'success');
  });

  it('declines only after asking, and says why an answer was refused', async () => {
    serve({ invitations: [invitation] });
    mockPost.mockResolvedValue(refused(404, 'invitation_gone'));
    render(<MyWorkspacesPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Decline' }));
    expect(mockPost).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Decline invitation' }));
    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith('That invitation is no longer open. Ask them to invite you again.', 'error'),
    );
    expect(sessionChanged).not.toHaveBeenCalled();
  });
});

describe('one workspace', () => {
  it('lets an owner choose a handle and shows a refusal by the field', async () => {
    mockPatch.mockResolvedValue(refused(409, 'handle_taken'));
    render(<MyWorkspacePage />);
    const field = await screen.findByLabelText('Handle');
    expect(field).toHaveValue('');
    await userEvent.type(field, '@Northwind');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));
    expect(await screen.findByText('Another workspace already uses that handle.')).toBeInTheDocument();
    expect(mockPatch).toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}', {
      params: { path: { workspaceId: 7 } },
      body: { handle: 'northwind' },
    });
  });

  it('shows a member their role and whom to ask, and no forms', async () => {
    routeId = '8';
    serve({}, orbit);
    render(<MyWorkspacePage />);
    expect(await screen.findByText('Omar')).toBeInTheDocument();
    expect(screen.queryByTestId('my-workspace-name')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Invite people' })).toBeNull();
    expect(mockGet).not.toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}/owners', expect.anything());
  });

  it('invites into that workspace, with the roles the server offers', async () => {
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Invite people' }));
    expect(await screen.findByText('Invite someone to Northwind')).toBeInTheDocument();
  });

  it('says the same for a workspace that is not mine and one that does not exist', async () => {
    serve({}, null);
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('my-workspace-missing')).toBeInTheDocument();
  });

  it('never asks the server about an address that is no id', async () => {
    routeId = 'new-thing';
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('my-workspace-missing')).toBeInTheDocument();
    expect(mockGet).not.toHaveBeenCalled();
  });
});

describe('deleting', () => {
  const at = { params: { path: { workspaceId: 7 } } };
  const closing = { requested_by: 'Sara', requested_at: '2026-12-22T10:00:00Z', purge_at: '2027-01-05T10:00:00Z', is_late: false, waits_for_subscription: false };

  it('is not mentioned where workspaces are not deleted', async () => {
    render(<MyWorkspacePage />);
    await screen.findByTestId('my-workspace-leave');
    await waitFor(() => expect(mockGet).toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}/deletion', expect.anything()));
    expect(screen.queryByTestId('my-workspace-delete')).toBeNull();
    expect(screen.queryByRole('button', { name: /delete/i })).toBeNull();
  });

  it('takes the handle and a word about the copy, then an identity check', async () => {
    deletionState = { ...deletion, available: true };
    mockPost.mockImplementation((path: string) =>
      Promise.resolve(ok(path.endsWith('identity-check') ? { method: 'totp', email_hint: null, sign_in_url: null } : deletionState)),
    );
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Delete' }));
    const dialog = await screen.findByTestId('delete-workspace');
    expect(within(dialog).getByTestId('delete-bookings')).toHaveTextContent('Rana');
    expect(within(dialog).getByText(/data of these plugins: Stock/)).toBeInTheDocument();
    expect(within(dialog).queryByText('Documents')).toBeNull();
    expect(within(dialog).getByText('Backup copies may still hold this workspace until whoever runs this site deletes them.')).toBeInTheDocument();
    const go = within(dialog).getByRole('button', { name: 'Delete workspace' });
    await userEvent.type(within(dialog).getByLabelText('Type northwind to confirm'), '@Northwind');
    expect(go).toBeDisabled();
    await userEvent.click(within(dialog).getByRole('checkbox'));
    await userEvent.click(go);
    await waitFor(() =>
      expect(mockPost).toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}/deletion/identity-check', {
        ...at,
        body: { handle: '@Northwind', without_copy: true },
      }),
    );
    expect(mockPost).toHaveBeenCalledTimes(1);
  });

  it('says what has to end first, in plain words', async () => {
    deletionState = { ...deletion, available: true, blocks: ['renewal'] };
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('delete-blocks')).toHaveTextContent('Cancel it in billing');
    expect(screen.getByRole('button', { name: 'Delete' })).toBeDisabled();
  });

  it('shows an owner when it goes, and keeps it', async () => {
    deletionState = { ...deletion, closing };
    serve({}, { ...northwind, closes_at: closing.purge_at });
    mockDelete.mockResolvedValue(ok({ renewal: 'off' }));
    render(<MyWorkspacePage />);
    const card = await screen.findByTestId('my-workspace-closing');
    expect(card).toHaveTextContent('Sara asked for it');
    for (const gone of ['my-workspace-name', 'my-workspace-leave', 'my-workspace-delete']) expect(screen.queryByTestId(gone)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Invite people' })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Keep the workspace' }));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('subscribe again'), 'success'));
    expect(mockDelete).toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}/deletion', at);
  });

  it('says that its subscription is what it waits for (WHIT-2130)', async () => {
    deletionState = { ...deletion, closing: { ...closing, is_late: true, waits_for_subscription: true } };
    serve({}, { ...northwind, closes_at: closing.purge_at });
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('my-workspace-closing')).toHaveTextContent('its subscription has to end first');
  });

  it('tells everyone else that it is closed, and nothing about who asked', async () => {
    serve({}, { ...orbit, id: 7, closes_at: closing.purge_at });
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('my-workspace-closed')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Open' })).toBeNull();
    expect(mockGet).not.toHaveBeenCalledWith('/api/v1/me/workspaces/{workspaceId}/deletion', expect.anything());
  });

  it('marks it in the list', async () => {
    serve({ workspaces: [{ ...northwind, closes_at: closing.purge_at }] });
    render(<MyWorkspacesPage />);
    expect(await screen.findByText(/^Closing, deleted on/)).toBeInTheDocument();
  });
});

describe('leaving', () => {
  const held = { is_owner: false, blocked: null, conversations: 0, bookings: 0, agents: 0 };
  const leavePath = '/api/v1/me/workspaces/{workspaceId}/leave';

  function holding(preview: unknown, one: unknown = orbit) {
    routeId = '8';
    serve({}, one);
    const rest = mockGet.getMockImplementation()!;
    mockGet.mockImplementation((path: string) => (path === leavePath ? Promise.resolve(ok(preview)) : rest(path)));
  }

  it('says what is still held, then leaves and goes back to the list', async () => {
    holding({ ...held, conversations: 3, bookings: 5 });
    mockPost.mockResolvedValue(ok({ moved_to: null, signed_out: false, welcome: false }));
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Leave' }));

    const dialog = await screen.findByTestId('leave-workspace');
    expect(within(dialog).getByText(/Conversations assigned to you: 3/)).toBeInTheDocument();
    expect(within(dialog).getByText(/Your upcoming bookings: 5. None is cancelled/)).toBeInTheDocument();
    expect(mockPost).not.toHaveBeenCalled();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Leave Orbit' }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/workspaces'));
    expect(mockPost).toHaveBeenCalledWith(leavePath, { params: { path: { workspaceId: 8 } }, body: {} });
    expect(sessionChanged).toHaveBeenCalledWith({ here: false });
  });

  it('keeps the name for the sign-in page after leaving the only workspace', async () => {
    window.sessionStorage.clear();
    holding(held);
    mockPost.mockResolvedValue(ok({ moved_to: null, signed_out: true, welcome: false }));
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Leave' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave Orbit' }));
    // The server ended the session with the last workspace, whatever this answers.
    await waitFor(() => expect(logout).toHaveBeenCalledWith({ sessionOver: true }));
    expect(leftWorkspace()).toBe('Orbit');
    forgetLeftWorkspace();
    expect(leftWorkspace()).toBeNull();
  });

  it('follows the session to the next workspace after leaving the one in use', async () => {
    holding(held);
    mockPost.mockResolvedValue(ok({ moved_to: 12, signed_out: false, welcome: false }));
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Leave' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave Orbit' }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
    expect(refreshAuth).toHaveBeenCalled();
    expect(sessionChanged).not.toHaveBeenCalled();
  });

  it('tells the last owner why they stay, and offers no way to leave', async () => {
    holding({ ...held, is_owner: true, blocked: 'last_owner' });
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Leave' }));
    const dialog = await screen.findByTestId('leave-workspace');
    expect(within(dialog).getByText('You’re the only owner. Hand the workspace over first, then you can leave.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Leave Orbit' })).toBeNull();
  });

  it('asks a co-owner to confirm it is them first', async () => {
    holding({ ...held, is_owner: true });
    mockPost.mockResolvedValue({ data: { data: { method: 'totp', email_hint: null } }, response: { ok: true, status: 200 } });
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Leave' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave Orbit' }));
    expect(await screen.findByText('Confirm it’s you')).toBeInTheDocument();
    expect(mockPost).toHaveBeenCalledTimes(1);
    expect(mockPost).toHaveBeenCalledWith(`${leavePath}/identity-check`, { params: { path: { workspaceId: 8 } } });
  });

  it('is in the row’s menu on the list', async () => {
    holding(held);
    serve({ workspaces: [orbit] });
    render(<MyWorkspacesPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'More for Orbit' }));
    expect(await screen.findByRole('menuitem', { name: 'Leave' })).toBeInTheDocument();
  });
});

describe('download everything', () => {
  const exportPath = '/api/v1/me/workspaces/{workspaceId}/export';
  const copy = {
    id: 5,
    status: 'ready',
    failure: null,
    requested_by: { profile_id: 1, name: 'Sara' },
    requested_at: '2026-12-22T10:00:00Z',
    finished_at: '2026-12-22T10:05:00Z',
    expires_at: '2026-12-29T10:05:00Z',
    downloaded_at: null,
    byte_size: 2_147_483_648,
    record_count: 2310,
    file_count: 412,
    missing_files: 0,
    missing_plugins: [],
  };

  function having(newest: unknown, next: string | null = null, one: unknown = northwind) {
    serve({}, one);
    const rest = mockGet.getMockImplementation()!;
    mockGet.mockImplementation((path: string) =>
      path === exportPath ? Promise.resolve(ok({ export: newest, next_allowed_at: next })) : rest(path),
    );
  }

  it('asks who it is, then says the copy is being made', async () => {
    having(null);
    mockPost.mockResolvedValueOnce(ok({ method: 'totp', email_hint: null }));
    render(<MyWorkspacePage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Make a copy' }));
    expect(await screen.findByText('Confirm it’s you')).toBeInTheDocument();
    expect(mockPost).toHaveBeenCalledWith(`${exportPath}/identity-check`, { params: { path: { workspaceId: 7 } } });

    mockPost.mockResolvedValueOnce(ok({ export: { ...copy, status: 'waiting' }, next_allowed_at: null }));
    await userEvent.type(screen.getAllByRole('textbox').at(-1)!, '246810');
    const send = screen.queryByRole('button', { name: /confirm/i });
    if (send) await userEvent.click(send);
    expect(await screen.findByTestId('export-making')).toBeInTheDocument();
    expect(mockPost).toHaveBeenLastCalledWith(exportPath, { params: { path: { workspaceId: 7 } }, body: { code: '246810' } });
    expect(screen.queryByRole('button', { name: /Make a/ })).toBeNull();
  });

  it('offers the file, what is missing from it, and when the next may be made', async () => {
    having({ ...copy, missing_files: 2, missing_plugins: ['Loans'] }, '2026-12-23T10:00:00Z');
    render(<MyWorkspacePage />);
    const ready = await screen.findByTestId('export-ready');
    expect(within(ready).getByText(/Ready: 2 GB, with 2,310 records and 412 files/)).toBeInTheDocument();
    expect(within(ready).getByRole('link', { name: 'Download' })).toHaveAttribute('href', '/api/v1/me/workspaces/7/export/5/file');
    expect(within(ready).getByText(/could not be read: 2/)).toBeInTheDocument();
    expect(within(ready).getByText(/Loans/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Make a new copy' })).toBeDisabled();
  });

  it('says why a copy could not be made, and lets the owner try again', async () => {
    having({ ...copy, status: 'failed', failure: 'no_space' });
    render(<MyWorkspacePage />);
    expect(await screen.findByTestId('export-failed')).toHaveTextContent(/too little free space/);
    expect(screen.getByRole('button', { name: 'Make a new copy' })).toBeEnabled();
  });

  it('is only for owners', async () => {
    having(null, null, orbit);
    render(<MyWorkspacePage />);
    await screen.findByTestId('my-workspace');
    expect(screen.queryByText('Download everything')).toBeNull();
    expect(mockGet).not.toHaveBeenCalledWith(exportPath, expect.anything());
  });
});

describe('Manage workspaces', () => {
  const shown = () => renderHook(() => useCanManageWorkspaces()).result;

  it.each([false, true])('is absent with one workspace, creation off and nothing waiting (owner: %s)', async (owns) => {
    memberships = [{ tenant_id: 7, role: 'user', is_owner: owns }];
    const result = shown();
    await waitFor(() => expect(mockGet).toHaveBeenCalled());
    await Promise.resolve();
    expect(result.current).toBe(false);
  });

  it('shows when an invitation waits', async () => {
    serve({ invitations: [invitation] });
    const result = shown();
    await waitFor(() => expect(result.current).toBe(true));
  });

  it('shows with a second workspace, or when one may be created, without asking', () => {
    memberships = [{ tenant_id: 7, role: 'user' }, { tenant_id: 8, role: 'user' }];
    expect(shown().current).toBe(true);
    memberships = [{ tenant_id: 7, role: 'user' }];
    canCreate = true;
    expect(shown().current).toBe(true);
    expect(mockGet).not.toHaveBeenCalled();
  });

  it('does not count the System workspace', async () => {
    memberships = [{ tenant_id: 0, role: 'admin', is_owner: true }, { tenant_id: 7, role: 'user' }];
    const result = shown();
    await waitFor(() => expect(mockGet).toHaveBeenCalled());
    expect(result.current).toBe(false);
  });

  it('stays away from a sign-in confined to one workspace', () => {
    // The create state is refused to it, so it never becomes known.
    createState = null;
    memberships = [{ tenant_id: 7, role: 'user', is_owner: true }];
    expect(shown().current).toBe(false);
    expect(mockGet).not.toHaveBeenCalled();
  });
});
