/**
 * An agent's request in a chat (WHIT-2039): the one who decides it sees what it
 * changes and opens that very request in Approvals, where it is decided. Everyone
 * else sees that it waits, and for whom.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

const mockPush = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: mockPush }), useSearchParams: () => new URLSearchParams('c=4&k=team') }));
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ apiFetch: (...args: unknown[]) => mockApiFetch(...args) }));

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
const show = (over: Partial<ChatProposal> = {}, thread: number | null = null) => render(<ProposalCard proposal={{ ...card, ...over }} place={{ chat: 4, message: 20, thread }} />);
const buttons = () => screen.queryAllByRole('button').map((button) => button.textContent);
const whole = 'Open it to see everything it does.';

beforeEach(() => {
  mockPush.mockReset();
  mockApiFetch.mockReset();
  answers({ ...request, id: 30, subject: 'Another one' }, request);
  window.history.replaceState(null, '', '/chat?c=4&k=team');
});

it('shows the record and what changes, and is not approved here', async () => {
  show();
  expect(await screen.findByText('Example Bakery')).toBeInTheDocument();
  expect(screen.getByText('Northwind')).toBeInTheDocument();
  expect(screen.queryByText('Another one')).toBeNull();
  expect(screen.queryByText(whole)).toBeNull();
  expect(buttons()).toEqual(['View']);
});

it('shows the value before, when the request says it', async () => {
  answers({ ...request, diff: [{ field: 'name', before: 'Orbit', after: 'Northwind' }] });
  show();
  expect(await screen.findByText('Orbit')).toBeInTheDocument();
  expect(screen.getByText('Northwind')).toBeInTheDocument();
});

it.each([
  ['in the chat', null, ''],
  ['in a thread', 18, '&t=18'],
])('opens that very request, and Back returns to the message (%s)', async (_where, thread, more) => {
  show({}, thread);
  await screen.findByText('Example Bakery');
  await userEvent.click(screen.getByRole('button', { name: 'View' }));
  expect(mockPush).toHaveBeenCalledWith(`/admin/approvals?proposal=31&answer=proposal%3A31&chat=4&m=20${more}`);
  expect(window.location.search).toBe(`?c=4&k=team&m=20${more}`);
});

it.each([
  ['a change that could not be shown', { previewFailed: true }],
  ['a list of requests', { items: [] }],
  ['a long list of changes', { arguments: { a: 1, b: 2, c: 3, d: 4, e: 5, f: 6, g: 7 } }],
])('says there is more to read for %s', async (_what, over) => {
  answers({ ...request, ...over });
  show();
  expect(await screen.findByText(whole)).toBeInTheDocument();
  expect(buttons()).toEqual(['View']);
});

it('says so when the request could not be read', async () => {
  mockApiFetch.mockResolvedValue({ ok: false, status: 500, json: async () => ({}) });
  show();
  expect(await screen.findByText(whole)).toBeInTheDocument();
  expect(buttons()).toEqual(['View']);
});

it('says only that it waits to someone who does not decide it, and asks for nothing more', () => {
  show({ can_decide: false });
  expect(screen.getByText('Waiting for Amro')).toBeInTheDocument();
  expect(buttons()).toEqual([]);
  expect(mockApiFetch).not.toHaveBeenCalled();
});

it('says what became of it once it is decided', () => {
  show({ status: 'approved' });
  expect(screen.getByText('Approved')).toBeInTheDocument();
  expect(buttons()).toEqual([]);
});

it('says when it was approved and could not be done (WHIT-2341)', () => {
  show({ status: 'approved', not_run: true });
  expect(screen.getByText('Approved, but it did not run')).toBeInTheDocument();
});
