/**
 * WHIT-2025: whoever is removed may have invited their own second address. The
 * window lists what they sent and revokes the ticked ones once they are removed.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { DeleteUserModal } from '@/app/(protected)/admin/users/delete-modal';

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
let missing: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission: (permission: string) => !missing.includes(permission) }),
}));
const mockGet = jest.fn();
const mockDelete = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...args: unknown[]) => mockGet(...args), DELETE: (...args: unknown[]) => mockDelete(...args) },
}));

const user = { id: 42, name: 'Omar', email: 'omar@example.test', role: 'user', tenantId: 1, ou_id: null, createdAt: '2026-01-01T00:00:00Z' };
const sent = (id: number, email: string, by = 42, status = 'pending') => ({ id, email, status, invited_by: by });
const list = (rows: unknown) =>
  mockGet.mockImplementation((path: string) => Promise.resolve(path === '/api/v1/invitations' ? rows : { data: undefined, error: {}, response: { ok: false } }));
const open = () => render(<DeleteUserModal isOpen onOpenChange={jest.fn()} user={user as never} onSuccess={jest.fn()} />);
const calls = () => mockDelete.mock.calls.map(([path, options]) => `${path} ${options.params.path.id}`);
const remove = () => userEvent.click(screen.getByRole('button', { name: 'Delete User' }));

beforeEach(() => {
  jest.clearAllMocks();
  missing = [];
  mockDelete.mockResolvedValue({ response: { ok: true, status: 200 } });
});

test('lists what they sent, ticked, and revokes only what stays ticked, after removing them', async () => {
  list({ data: { data: [sent(1, 'own2@example.test'), sent(2, 'sara@example.test'), sent(3, 'else@example.test', 7), sent(4, 'done@example.test', 42, 'accepted')] } });
  open();
  expect(await screen.findByText(/sent 2 invitations that are still open/)).toBeInTheDocument();
  expect(screen.queryByText('else@example.test')).toBeNull();
  expect(screen.queryByText('done@example.test')).toBeNull();
  await userEvent.click(screen.getByRole('checkbox', { name: 'sara@example.test' }));
  await remove();
  await waitFor(() => expect(calls()).toEqual(['/api/v1/users/{id} 42', '/api/v1/invitations/{id} 1']));
});

test('nothing is revoked when the person could not be removed', async () => {
  list({ data: { data: [sent(1, 'own2@example.test')] } });
  mockDelete.mockResolvedValue({ error: { error: 'No' }, response: { ok: false, status: 409 } });
  open();
  await screen.findByText('own2@example.test');
  await remove();
  await waitFor(() => expect(addToast).toHaveBeenCalled());
  expect(calls()).toEqual(['/api/v1/users/{id} 42']);
});

test('says so when one could not be revoked, or when nobody knows', async () => {
  list({ error: {}, response: { ok: false } });
  open();
  expect(await screen.findByText(/couldn’t check whether this person has open invitations/)).toBeInTheDocument();
  await remove();
  await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('not every invitation'), 'error'));
});

test('somebody with none, or a reader who may not revoke, sees nothing about it', async () => {
  missing = ['users:write'];
  list({ data: { data: [sent(1, 'own2@example.test')] } });
  open();
  await remove();
  await waitFor(() => expect(calls()).toEqual(['/api/v1/users/{id} 42']));
  expect(screen.queryByTestId('invitations-sent')).toBeNull();
});
