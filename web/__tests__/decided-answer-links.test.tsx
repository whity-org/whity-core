/** WHIT-1892 — Decided: the links an approved call answered with, and an answer that could not be passed on. */

import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { DecidedList } from '@/app/(protected)/admin/approvals/decided-list';
import { ownAddress } from '@/components/agents/answer-links';
import type { AgentProposal, ProposalWords } from '@/components/agents/proposals';

const NOW = Date.parse('2026-12-25T12:00:00Z');
const words = { language: 'en', unnamed: 'An app' } as unknown as ProposalWords;

const decided = (over: Record<string, unknown> = {}) =>
  ({
    id: 4,
    agent: { name: 'Study helper', nameAr: null },
    status: 'approved',
    tool: 'exams_print',
    tier: 2,
    summary: 'Print an exam',
    arguments: {},
    diff: null,
    permissions: [],
    undoWindowSeconds: null,
    result: { content: [] },
    decidedAt: '2026-12-25 11:00:00',
    expiresAt: '2026-12-30 11:00:00',
    createdAt: '2026-12-25 10:00:00',
    action: null,
    items: null,
    links: [],
    answerLost: false,
    ...over,
  }) as unknown as AgentProposal;

const show = (proposal: AgentProposal) =>
  render(<DecidedList proposals={[proposal]} words={words} me="Rana" now={NOW} undoingId={null} onUndo={() => {}} />);

const OTHERS = [
  'https://paper.example/7',
  // Each begins with the workspace's own address, or looks like a path in it.
  `${window.location.origin}.paper.example/7`,
  `${window.location.origin}@paper.example/7`,
  '//paper.example/7',
  '/\\paper.example/7',
];

it('lets the person press a link to the workspace itself', () => {
  show(decided({ links: ['/admin/exams/7', `${window.location.origin}/admin/exams/8`] }));
  const links = screen.getAllByRole('link');
  expect(links.map((link) => link.getAttribute('href'))).toEqual([`${window.location.origin}/admin/exams/7`, `${window.location.origin}/admin/exams/8`]);
});

it.each(OTHERS)('shows %s as text', (address) => {
  show(decided({ links: [address] }));
  expect(screen.getByText(address)).toBeInTheDocument();
  expect(screen.queryByRole('link')).not.toBeInTheDocument();
});

it('knows its own address on a domain of the workspace', () => {
  expect(ownAddress('https://desk.example.com/admin', 'https://desk.example.com')).toBe('https://desk.example.com/admin');
  expect(ownAddress('/admin', 'https://desk.example.com')).toBe('https://desk.example.com/admin');
  expect(ownAddress('http://desk.example.com/admin', 'https://desk.example.com')).toBeNull();
  expect(ownAddress('https://desk.example.com:8443/admin', 'https://desk.example.com')).toBeNull();
  expect(ownAddress('javascript:alert(1)', 'https://desk.example.com')).toBeNull();
});

it('says that an answer could not be passed on', () => {
  show(decided({ answerLost: true }));
  expect(screen.getByText(/could not be passed on/)).toBeInTheDocument();
});

it('says both for the items of a list', async () => {
  const item = (n: number, over: Record<string, unknown>) => ({ item: n, name: `Exam ${n}`, arguments: {}, diff: null, status: 'done', message: null, links: [], answerLost: false, ...over });
  show(decided({ items: [item(1, { links: ['/admin/exams/1', 'https://paper.example/1'] }), item(2, { answerLost: true })] }));
  await userEvent.click(screen.getByRole('button', { name: 'Show the list' }));
  const [first, second] = within(screen.getByRole('list', { name: 'What is in this list' })).getAllByRole('listitem');
  expect(within(first).getAllByRole('link')).toHaveLength(1);
  expect(within(first).getByText('https://paper.example/1')).toBeInTheDocument();
  expect(within(first).getByText('Done')).toBeInTheDocument();
  expect(within(second).getByText(/could not be passed on/)).toBeInTheDocument();
  expect(within(second).queryByText('Done')).not.toBeInTheDocument();
});

const refused = (body: unknown) => ({ isError: true, content: [{ type: 'text', text: JSON.stringify(body) }] });

it('shows one that was approved and could not be done as what it is, with the reason (WHIT-2341)', () => {
  show(decided({ tool: 'post_api_invitations', summary: 'Invite sara@example.test as Nurse', result: refused({ error: 'English only', details: { code: 'already_customer' } }) }));
  const row = screen.getByText('Invite sara@example.test as Nurse').closest('li, tr, div[data-testid]') ?? document.body;
  expect(row).toHaveTextContent('Didn’t run');
  expect(screen.getByText(/Choose Make staff for them in Users/)).toBeInTheDocument();
  expect(screen.queryByText('Approved')).not.toBeInTheDocument();
  expect(screen.queryByText(/English only/)).not.toBeInTheDocument();
});

it('shows one that ran as approved', () => {
  show(decided());
  expect(screen.getAllByText('Approved').length).toBeGreaterThan(0);
  expect(screen.queryByText('Didn’t run')).not.toBeInTheDocument();
});
