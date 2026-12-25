/**
 * An agent's request inside a chat (WHIT-1768). It names the request and where
 * it stands; its values are not here, so neither is the decision.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const push = jest.fn();
let mockQuery = 'c=4&k=customer';
jest.mock('next/navigation', () => ({ useRouter: () => ({ push }), useSearchParams: () => new URLSearchParams(mockQuery) }));
jest.mock('@whity/features/datetime', () => ({ useDateDisplay: () => ({ dateTime: (v: string | null) => (v === null ? null : `at ${v}`) }) }));
let mockLanguage = 'en';
jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), useFormattingLocale: () => mockLanguage }));

import { ProposalCard } from '@/components/chat/proposal-card';
import type { ChatProposal } from '@/lib/chat-wire';

const request = (over: Partial<ChatProposal> = {}): ChatProposal => ({
  id: 9,
  tool: 'post_api_invoices',
  summary: 'Create an invoice',
  toolInfo: { plainName: 'Create an invoice', plainNameAr: 'إنشاء فاتورة' },
  status: 'waiting',
  waiting_for: { id: 7, name: 'Rana Example' },
  can_decide: true,
  expires_at: null,
  decided_at: null,
  decided_by: null,
  ...over,
});
const show = (proposal: ChatProposal, thread: number | null = null) =>
  render(<ProposalCard proposal={proposal} place={{ chat: 4, message: 20, thread }} />);

beforeEach(() => {
  push.mockReset();
  mockLanguage = 'en';
  mockQuery = 'c=4&k=customer';
  window.history.replaceState(null, '', '/chat?c=4&k=customer');
});

it('offers one button, to the very card where the values are, and Back returns to the message', async () => {
  show(request());
  expect(screen.getAllByRole('button').map((button) => button.textContent)).toEqual(['Look and decide']);
  await userEvent.click(screen.getByRole('button', { name: 'Look and decide' }));
  expect(push).toHaveBeenCalledWith('/admin/approvals?proposal=9&answer=proposal%3A9&chat=4&m=20');
  expect(window.location.search).toBe('?c=4&k=customer&m=20');
});

it('remembers the thread it was read in', async () => {
  show(request(), 18);
  await userEvent.click(screen.getByRole('button', { name: 'Look and decide' }));
  expect(push).toHaveBeenCalledWith('/admin/approvals?proposal=9&answer=proposal%3A9&chat=4&m=20&t=18');
  expect(window.location.search).toBe('?c=4&k=customer&m=20&t=18');
});

it('offers nothing to anybody else', () => {
  show(request({ can_decide: false }));
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
  expect(screen.getByText('Waiting for Rana')).toBeInTheDocument();
});

it('is named in the language of the reader', () => {
  mockLanguage = 'ar-JO';
  show(request());
  expect(screen.getByText('إنشاء فاتورة')).toBeInTheDocument();
  expect(screen.queryByText('Create an invoice')).not.toBeInTheDocument();
});

it.each([
  ['approved', 'Approved', 'by Rana Example, at 2026-12-25T14:01:00Z'],
  ['declined', 'Declined', 'by Rana Example, at 2026-12-25T14:01:00Z'],
])('says who decided it and when (%s)', (status, word, line) => {
  show(request({ status, decided_at: '2026-12-25T14:01:00Z', decided_by: { id: 7, name: 'Rana Example' } }));
  expect(screen.getByText(word)).toBeInTheDocument();
  expect(screen.getByText(line)).toBeInTheDocument();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});

it('says nobody decided one that ran out of time', () => {
  show(request({ status: 'expired' }));
  expect(screen.getByText('Expired')).toBeInTheDocument();
  expect(screen.queryByText(/^by /)).not.toBeInTheDocument();
});
