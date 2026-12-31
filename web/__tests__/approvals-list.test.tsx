/**
 * AQ.1 — the Approvals list: only Ordinary (tier-1) proposals can be ticked and
 * approved together; the others show Open and go one by one.
 */

import React from 'react';
import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { proposalAmount, proposalMoney, waitedWords } from '@/app/(protected)/admin/approvals/list-helpers';
import type { AgentProposal } from '@/components/agents/proposals';

const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }),
}));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast }),
}));

import ApprovalsPage from '@/app/(protected)/admin/approvals/page';

function jsonResponse(status: number, body: unknown) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) });
}

function proposal(id: number, tier: 1 | 2 | 3, overrides: Record<string, unknown> = {}) {
  return {
    id,
    tier,
    agent: { name: 'Billing assistant', nameAr: null },
    status: 'waiting',
    tool: 'post_api_reminders',
    summary: `Payment reminder ${id}`,
    arguments: { amount: 312, currency: 'JOD' },
    diff: null,
    permissions: ['reminders:send'],
    undoWindowSeconds: tier === 1 ? 600 : null,
    result: null,
    decidedAt: null,
    expiresAt: '2099-01-01 00:00:00',
    createdAt: '2026-11-10T08:00:00Z',
    action: null,
    ...overrides,
  };
}

beforeEach(() => {
  mockApiClient.mockReset();
  addToast.mockReset();
});

it('says each kind and lets only ordinary items be ticked', async () => {
  const list = [proposal(1, 1, { subject: 'INV-2026-0002 · $522.00 · Example Bakery', arguments: { id: 9 } }), proposal(2, 2), proposal(3, 3)];
  const sent: unknown[] = [];
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (url === '/api/v1/me/agent-proposals') return jsonResponse(200, { data: list });
    if (url === '/api/v1/me/agent-actions') return jsonResponse(200, { data: [] });
    if (url === '/api/v1/me/agent-proposals/bulk-approve') {
      sent.push(JSON.parse(String(init?.body)));
      return jsonResponse(200, { data: { approved: [{ ...list[0], status: 'approved' }], refused: [] } });
    }
    return jsonResponse(404, {});
  });

  render(<ApprovalsPage />);
  await userEvent.click(await screen.findByRole('button', { name: 'How to review: One at a time' }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'List' }));

  expect(await screen.findByText('Ordinary')).toBeInTheDocument();
  expect(screen.getByText('Check first')).toBeInTheDocument();
  expect(screen.getByText('Needs verifying')).toBeInTheDocument();
  expect(screen.getAllByRole('button', { name: 'Open' })).toHaveLength(2);

  const boxes = screen.getAllByRole('checkbox', { name: 'Select' });
  expect(boxes.map((box) => box.hasAttribute('disabled') || box.getAttribute('aria-disabled') === 'true')).toEqual([false, true, true]);

  fireEvent.click(screen.getByRole('checkbox', { name: 'Select all ordinary items' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Approve 1' }));

  await waitFor(() => expect(sent).toEqual([{ ids: [1] }]));
});

it('says what each one is about, and opens an ordinary one it cannot show in full (WHIT-1641)', async () => {
  const list = [
    proposal(1, 1, { subject: 'INV-2026-0002 · $522.00 · Example Bakery', arguments: { id: 9 } }),
    proposal(2, 1, { summary: 'Add a contact', arguments: { name: 'Learnco' } }),
    // Acts on a record nobody can name here.
    proposal(3, 1, { summary: 'Change a contact', subject: null, arguments: { id: 5, phone: '06 555 0142' } }),
    // Named, but it also changes something this list has no word for.
    proposal(4, 1, { subject: 'INV-2026-0003 · $10.00 · Example Bakery', arguments: { id: 10, due_date: '2027-01-01' } }),
  ];
  mockApiClient.mockImplementation((url: string) => {
    if (url === '/api/v1/me/agent-proposals') return jsonResponse(200, { data: list });
    if (url === '/api/v1/me/agent-actions') return jsonResponse(200, { data: [] });
    return jsonResponse(404, {});
  });

  render(<ApprovalsPage />);
  // One at a time: under the title.
  expect((await screen.findByText('INV-2026-0002')).tagName).toBe('BDI');

  await userEvent.click(await screen.findByRole('button', { name: 'How to review: One at a time' }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'List' }));
  await screen.findByRole('checkbox', { name: 'Select all ordinary items' });

  expect(screen.getByText('INV-2026-0002')).toBeInTheDocument();
  expect(screen.getByText('Learnco')).toBeInTheDocument();
  const boxes = screen.getAllByRole('checkbox', { name: 'Select' });
  expect(boxes.map((box) => box.hasAttribute('disabled') || box.getAttribute('aria-disabled') === 'true')).toEqual([false, false, true, true]);
  expect(screen.getAllByRole('button', { name: 'Open' })).toHaveLength(2);
});

it('says when a change could not be shown, with Try again and Decline but no Approve (WHIT-1641)', async () => {
  let shown = false;
  mockApiClient.mockImplementation((url: string) => {
    if (url === '/api/v1/me/agent-proposals/1/preview') {
      shown = true;
      return jsonResponse(200, { data: proposal(1, 1) });
    }
    if (url === '/api/v1/me/agent-proposals') return jsonResponse(200, { data: [proposal(1, 1, { previewFailed: !shown, arguments: { id: 4711 } })] });
    if (url === '/api/v1/me/agent-actions') return jsonResponse(200, { data: [] });
    return jsonResponse(404, {});
  });

  render(<ApprovalsPage />);
  expect(await screen.findByText('Whity couldn’t show what this changes.')).toBeInTheDocument();
  expect(screen.queryByText('4711')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Decline' })).toBeInTheDocument();

  await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByRole('button', { name: 'Approve' })).toBeInTheDocument();
});

it('helpers: amount in normal units, and how long it waited', () => {
  expect(proposalAmount({ arguments: { amount: 312, currency: 'JOD' } } as unknown as AgentProposal)).toBe('JOD 312.000');
  expect(proposalAmount({ arguments: { name: 'x' } } as unknown as AgentProposal)).toBeNull();
  // Each currency's own decimals (CU.2), not three for all: $312.50 is 31250 cents.
  expect(proposalAmount({ arguments: { amount: '312.5', currency: 'usd' } } as unknown as AgentProposal)).toBe('$312.50');
  expect(proposalMoney({ arguments: { amount: 312.5, currency: 'USD' } } as unknown as AgentProposal)).toEqual({ currency: 'USD', minor: 31250 });
  expect(proposalMoney({ arguments: { amount: 1.005, currency: 'USD' } } as unknown as AgentProposal)).toBeNull();
  const words = { minutes: (n: number) => `${n} min`, hours: (n: number) => `${n} h`, days: (n: number) => `${n} d` };
  const now = Date.parse('2026-11-12T10:00:00Z');
  expect(waitedWords('2026-11-12T09:40:00Z', now, words)).toBe('20 min');
  expect(waitedWords('2026-11-12T05:00:00Z', now, words)).toBe('5 h');
  expect(waitedWords('2026-11-10T09:00:00Z', now, words)).toBe('2 d');
});

it('says which workspace a request is for, in the list and on its card (WHIT-2304)', async () => {
  const list = [proposal(1, 1, { workspace: { id: 8, name: 'Olive Grove' } }), proposal(2, 1)];
  mockApiClient.mockImplementation((url: string) => {
    if (url === '/api/v1/me/agent-proposals') return jsonResponse(200, { data: list });
    if (url === '/api/v1/me/agent-actions') return jsonResponse(200, { data: [] });
    return jsonResponse(404, {});
  });
  const named = (_: string, element: Element | null) =>
    element?.children.length === 0 && /for you in \u2068Olive Grove\u2069$/.test(element.textContent ?? '');

  render(<ApprovalsPage />);
  expect(await screen.findByText(named)).toBeInTheDocument();

  await userEvent.click(await screen.findByRole('button', { name: 'How to review: One at a time' }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'List' }));
  expect(await screen.findByText('Payment reminder 2')).toBeInTheDocument();
  expect(screen.getAllByText(named)).toHaveLength(1);
});
