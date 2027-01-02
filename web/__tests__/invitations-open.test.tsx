/**
 * WHIT-2018: an invitation that ran out can be sent again, a wrong address can
 * be corrected, and the plan's places are said before and after inviting.
 */

import React from 'react';
import { render, renderHook, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useInviteRefusal } from '@/components/invitations/invite-refusals';
import { InviteModal } from '@/components/invitations/invite-dialogs';
import { InvitationsPanel } from '@/app/(protected)/admin/users/invitations-panel';

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
let missing: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission: (permission: string) => !missing.includes(permission) }),
}));
jest.mock('@/app/(protected)/admin/users/use-role-options', () => ({
  useRoleOptions: () => ({ roleOptions: [{ value: 'user', label: 'User' }], isLoadingRoles: false }),
}));

const row = (id: number, email: string, status: string) => ({
  id, email, status, role_id: 2, role_name: 'user', kind: 'member',
  expires_at: '2026-12-28 10:00:00', created_at: '2026-12-21 10:00:00',
});
const mockGet = jest.fn();
const mockPost = jest.fn();
const mockDelete = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...args: unknown[]) => mockGet(...args), POST: (...args: unknown[]) => mockPost(...args), DELETE: (...args: unknown[]) => mockDelete(...args) },
}));
const full = { error: { error: 'English only', details: { code: 'seat_limit' } }, response: { ok: false, status: 409 } };

function list(rows: unknown[], places: unknown = null) {
  mockGet.mockResolvedValue({ data: { data: rows, places } });
}
async function choose(email: string, action: string) {
  const user = userEvent.setup();
  await screen.findByText(email);
  const line = screen.getAllByRole('row').find((r) => r.textContent?.includes(email)) as HTMLElement;
  await user.click(within(line).getByRole('button', { name: 'Invitation actions' }));
  await user.click(await screen.findByRole('menuitem', { name: action }));
  return user;
}

beforeEach(() => {
  jest.clearAllMocks();
  missing = [];
});

test('what needs somebody comes first, and the closed ones are a press away', async () => {
  list([row(1, 'done@example.test', 'accepted'), row(2, 'late@example.test', 'expired'), row(3, 'waits@example.test', 'pending')]);
  render(<InvitationsPanel />);
  await screen.findByText('waits@example.test');
  expect(screen.getAllByText(/@example\.test/).map((e) => e.textContent)).toEqual(['waits@example.test', 'late@example.test']);
  await userEvent.click(screen.getByRole('button', { name: 'Show the closed ones (1)' }));
  expect(screen.getByText('done@example.test')).toBeInTheDocument();
});

test('one that ran out can be sent again; a full plan is said in our words, with Billing', async () => {
  list([row(2, 'late@example.test', 'expired')]);
  mockPost.mockResolvedValue(full);
  render(<InvitationsPanel />);
  await choose('late@example.test', 'Resend');
  expect(await screen.findByText(/Every place on the plan is used/)).toBeInTheDocument();
  expect(screen.queryByText(/English only/)).toBeNull();
  expect(screen.getByRole('link', { name: 'Open Billing' })).toHaveAttribute('href', '/billing');
});

test('somebody who may not open Billing gets no button to it', async () => {
  missing = ['billing:view'];
  list([row(2, 'late@example.test', 'expired')]);
  mockPost.mockResolvedValue(full);
  render(<InvitationsPanel />);
  await choose('late@example.test', 'Resend');
  expect(await screen.findByText(/Every place on the plan is used/)).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Open Billing' })).toBeNull();
});

test('a wrong address is corrected by naming the invitation it replaces', async () => {
  list([row(3, 'sara@gmial.example', 'pending')]);
  mockPost.mockResolvedValue({ data: { data: { ...row(4, 'sara@gmail.example', 'pending'), delivery: 'sent' } }, response: { ok: true } });
  render(<InvitationsPanel />);
  const user = await choose('sara@gmial.example', 'Wrong address?');
  const field = await screen.findByLabelText('The right email address');
  expect(screen.getByRole('button', { name: 'Send invitation' })).toBeDisabled();
  await user.clear(field);
  await user.type(field, 'sara@gmail.example');
  await user.click(screen.getByRole('button', { name: 'Send invitation' }));
  await waitFor(() => expect(mockPost).toHaveBeenCalledWith('/api/v1/invitations', { body: { email: 'sara@gmail.example', replaces: 3 } }));
  await waitFor(() => expect(screen.queryByLabelText('The right email address')).toBeNull());
});

test('the window says how many places are used, and an invitation past them says so', async () => {
  list([], { limit: 5, used: 3 });
  render(<InvitationsPanel inviteOpen onInviteOpenChange={jest.fn()} />);
  expect(await screen.findByText(/3 of 5 places on the plan used/)).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Open Billing' })).toBeNull();
});

test('going past the plan is said after sending', async () => {
  list([row(3, 'sara@example.test', 'pending')]);
  mockPost.mockResolvedValue({
    data: { data: { ...row(3, 'sara@example.test', 'pending'), delivery: 'sent', seats: { limit: 5, used: 6, message: 'English only' } } },
    response: { ok: true },
  });
  render(<InvitationsPanel />);
  await choose('sara@example.test', 'Resend');
  await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('includes 5 places'), 'warning', 8000));
});

test('for another workspace it says where to go, because Billing opens the one on screen', async () => {
  render(
    <InviteModal isOpen onOpenChange={jest.fn()} onSuccess={jest.fn()} roleOptions={[]} send={jest.fn()} workspaceName="Two" places={{ limit: 5, used: 5 }} />,
  );
  expect(await screen.findByText('Open that workspace to add places.')).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Open Billing' })).toBeNull();
});

test('on a phone the invitations have their own button to invite', async () => {
  window.matchMedia = jest.fn().mockImplementation((query: string) => ({
    matches: query.includes('max-width: 639.98px'),
    media: query,
    addEventListener: jest.fn(),
    removeEventListener: jest.fn(),
  })) as unknown as typeof window.matchMedia;
  list([row(3, 'sara@example.test', 'pending')]);
  const open = jest.fn();
  render(<InvitationsPanel inviteOpen={false} onInviteOpenChange={open} />);
  await userEvent.click(await screen.findByRole('button', { name: 'Invite people' }));
  expect(open).toHaveBeenCalledWith(true);
  // @ts-expect-error jsdom has none
  delete window.matchMedia;
});

test('what became of the email stands under a waiting address, and never more than is known', async () => {
  const mail = (id: number, name: string, status: string, email_result: string | null, opened_at: string | null = null) => ({
    ...row(id, `${name}@example.test`, status), email_result, emailed_at: email_result === 'sent' ? '2026-12-25 10:00:00' : null, opened_at,
  });
  list([
    mail(1, 'waits', 'pending', 'sent'),
    mail(2, 'opened', 'pending', 'sent', '2026-12-26 10:00:00'),
    mail(3, 'failed', 'pending', 'failed'),
    mail(4, 'off', 'pending', 'off'),
    mail(5, 'unknown', 'pending', null),
    mail(6, 'late', 'expired', 'sent'),
  ]);
  render(<InvitationsPanel />);
  await screen.findByText('waits@example.test');
  const under = (name: string) => screen.getByText(`${name}@example.test`).parentElement?.textContent?.replace(`${name}@example.test`, '');
  expect(under('waits')).toMatch(/^Email sent on .*25[^.]*\.$/);
  expect(under('opened')).toMatch(/^The link was opened on .*26.*\d:\d\d.*\.$/);
  expect(under('failed')).toMatch(/^The mail service refused the email\./);
  expect(['off', 'unknown', 'late'].map(under)).toEqual(['', '', '']);
});

test.each([
  ['invitation_closed', 409, /Revoke it and invite the person again/],
  ['invitation_gone', 404, /invite them again/],
])('sending again what no longer works says what to do: %s', async (code, status, words) => {
  list([row(3, 'waits@example.test', 'pending')]);
  mockPost.mockResolvedValue({ error: { error: 'English only', details: { code } }, response: { ok: false, status } });
  render(<InvitationsPanel />);
  await choose('waits@example.test', 'Resend');
  expect(await screen.findByText(words)).toBeInTheDocument();
  expect(screen.queryByText(/English only/)).toBeNull();
});

test('taking back one that was accepted meanwhile says so and shows the list as it is', async () => {
  list([row(3, 'waits@example.test', 'pending')]);
  mockDelete.mockResolvedValue({ error: { error: 'English only', details: { code: 'invitation_gone' } }, response: { ok: false, status: 404 } });
  render(<InvitationsPanel />);
  const user = await choose('waits@example.test', 'Revoke');
  list([row(3, 'waits@example.test', 'accepted')]);
  await user.click(await screen.findByRole('button', { name: 'Revoke invitation' }));
  expect(await screen.findByText(/no longer open/)).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByText('waits@example.test')).toBeNull());
});

test.each([
  ['already_member', undefined, /Find them in Users/],
  ['suspended', undefined, /Give it back first, under Users/],
  ['turned_down', undefined, /can still approve it, under Approvals/],
  [undefined, 'role_id', /choose another/],
  [undefined, 'email', /Check it and try again/],
  [undefined, undefined, /Check your connection and try again/],
])('each refusal says what to do: %s %s', (code, field, words) => {
  const { result } = renderHook(() => useInviteRefusal());
  expect(result.current({ error: 'English only', details: { code, field } }).text).toMatch(words);
});

test('somebody who is a customer here is made staff from the same window, with the role that was chosen (WHIT-2341)', async () => {
  const onMadeStaff = jest.fn();
  const next = { operation: 'post_api_users_id_make_staff', arguments: { id: 31, role_id: 2 } };
  const send = jest.fn().mockResolvedValue({ error: { error: 'English only', details: { code: 'already_customer', next } }, response: { ok: false, status: 409 } });
  const close = jest.fn();
  render(
    <InviteModal isOpen onOpenChange={close} roleOptions={[{ value: 'user', label: 'User' }]} initialEmail="sara@example.test" send={send} check={jest.fn()} onSuccess={jest.fn()} onMadeStaff={onMadeStaff} />
  );
  const user = userEvent.setup();
  await user.click(screen.getByRole('combobox'));
  await user.click(await screen.findByRole('option', { name: 'User' }));
  await user.click(screen.getByRole('button', { name: 'Send invitation' }));
  expect(await screen.findByText(/already here as a customer/)).toBeInTheDocument();
  mockPost.mockResolvedValueOnce({ data: {}, response: { ok: true, status: 200 } });
  await user.click(screen.getByRole('button', { name: 'Make staff as User' }));
  await waitFor(() => expect(onMadeStaff).toHaveBeenCalled());
  expect(mockPost).toHaveBeenLastCalledWith('/api/v1/users/{id}/make-staff', { params: { path: { id: 31 } }, body: { role_id: 2 } });
  expect(close).toHaveBeenCalledWith(false);
});

test('a customer of another workspace gets words and no button, since nothing here makes them staff there', () => {
  const { result } = renderHook(() => useInviteRefusal());
  const refusal = result.current({ error: 'English only', details: { code: 'already_customer' } });
  expect(refusal.staff).toBeUndefined();
  expect(refusal.text).toMatch(/Open that workspace/);
});
