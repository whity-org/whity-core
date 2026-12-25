/**
 * An agent's request in a chat (WHIT-2039): the one who decides it sees what it
 * does, and approves it there only when the card shows all of it, by the same
 * rule as on a row of the Inbox. Everyone else sees that it waits, and for whom.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

const mockPush = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: mockPush }) }));
const mockApiFetch = jest.fn();
const mockPost = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
  api: { POST: (...args: unknown[]) => mockPost(...args) },
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

import { ProposalCard } from '@/components/chat/proposal-card';
import type { ChatProposal } from '@/lib/chat-wire';

const card: ChatProposal = {
  id: 31, tool: 'patch_api_contacts_id', summary: 'Change a contact', status: 'waiting',
  waiting_for: { id: 7, name: 'Amro Saleh' }, can_decide: true, expires_at: null,
};
const request = {
  id: 31, agent: { name: 'Sales agent', nameAr: null }, status: 'waiting', tool: card.tool, tier: 1, summary: card.summary,
  subject: 'Example Bakery', arguments: { id: 5, name: 'Northwind' }, diff: null, permissions: ['contacts:write'], undoWindowSeconds: 1800,
  items: null, agentPaused: false, previewFailed: false,
};
const answers = (...rows: unknown[]) => mockApiFetch.mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: rows }) });

beforeEach(() => {
  mockPush.mockReset();
  mockPost.mockReset();
  mockApiFetch.mockReset();
  answers({ ...request, id: 30, subject: 'Another one' }, request);
});

it('shows the record and every change beside Approve', async () => {
  const onDecided = jest.fn();
  mockPost.mockResolvedValue({ response: { ok: true }, data: { data: { action: null } } });
  render(<ProposalCard proposal={card} onDecided={onDecided} />);
  const approve = await screen.findByRole('button', { name: 'Approve' });
  expect(screen.getByText('Example Bakery')).toBeInTheDocument();
  expect(screen.getByText('Northwind')).toBeInTheDocument();
  expect(screen.queryByText('Another one')).toBeNull();
  await userEvent.click(approve);
  expect(mockPost).toHaveBeenCalledWith('/api/v1/me/agent-proposals/{id}/approve', expect.objectContaining({ params: { path: { id: 31 } } }));
  await waitFor(() => expect(onDecided).toHaveBeenCalled());
});

it.each([
  ['a request to check first', { tier: 2 }],
  ['a record the card can’t name', { subject: null }],
  ['a change it has no word for', { arguments: { id: 5, credit_limit: 500 } }],
  ['a change that could not be shown', { previewFailed: true }],
  ['a list of requests', { items: [] }],
])('only opens %s', async (_what, over) => {
  answers({ ...request, ...over });
  render(<ProposalCard proposal={card} onDecided={jest.fn()} />);
  expect(await screen.findByText('Open it to see everything it does.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
  await userEvent.click(screen.getByRole('button', { name: 'View' }));
  expect(mockPush).toHaveBeenCalledWith('/admin/approvals?proposal=31');
});

it('has no Approve when the request could not be read', async () => {
  mockApiFetch.mockResolvedValue({ ok: false, status: 500, json: async () => ({}) });
  render(<ProposalCard proposal={card} onDecided={jest.fn()} />);
  expect(await screen.findByText('Open it to see everything it does.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
});

it('says only that it waits to someone who does not decide it, and asks for nothing more', () => {
  render(<ProposalCard proposal={{ ...card, can_decide: false }} onDecided={jest.fn()} />);
  expect(screen.getByText('Waiting for Amro')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
  expect(mockApiFetch).not.toHaveBeenCalled();
});
