/** WHIT-1766 — an app's list on the Approvals screen: tick, approve what is kept, see what became of each. */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }) }));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

import ApprovalsPage from '@/app/(protected)/admin/approvals/page';

const json = (status: number, body: unknown) => Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });

const row = (item: number, over: Record<string, unknown> = {}) => ({
  item,
  name: `Question ${item}`,
  arguments: { id: item },
  diff: null,
  status: 'waiting',
  message: null,
  ...over,
});

const list = (over: Record<string, unknown> = {}) => ({
  id: 9,
  agent: { name: 'Study helper', nameAr: null },
  status: 'waiting',
  tool: 'lessons_approve',
  tier: 2,
  summary: 'Approve a question × 50',
  arguments: {},
  diff: null,
  permissions: [],
  undoWindowSeconds: null,
  result: null,
  decidedAt: null,
  expiresAt: '2099-01-01 00:00:00',
  createdAt: '2026-10-31 01:00:00',
  action: null,
  items: Array.from({ length: 50 }, (_, i) => row(i + 1)),
  ...over,
});

let proposals: unknown[] = [];
let approve: (init: RequestInit) => Promise<unknown>;

beforeEach(() => {
  addToast.mockReset();
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (url === '/api/v1/me/agent-proposals') return json(200, { data: proposals });
    if (url === '/api/v1/me/agent-actions') return json(200, { data: [] });
    return approve(init ?? {});
  });
});

it('approves only what is still ticked, and says how many ran', async () => {
  proposals = [list()];
  let sent: unknown;
  approve = (init) => {
    sent = JSON.parse(String(init.body));
    const done = list({
      status: 'approved',
      decidedAt: new Date().toISOString(),
      items: Array.from({ length: 50 }, (_, i) =>
        row(i + 1, i === 1 ? { status: 'left_out' } : i === 2 ? { status: 'refused', message: 'This question is locked.' } : { status: 'done' }),
      ),
    });
    proposals = [done];
    return json(200, { data: done });
  };
  render(<ApprovalsPage />);

  expect(await screen.findAllByRole('checkbox')).toHaveLength(50);
  expect(screen.getByText('These can’t be undone, so look at each one first')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument();

  await userEvent.click(screen.getByRole('checkbox', { name: 'Question 2' }));
  await userEvent.click(screen.getByRole('button', { name: 'Approve 49' }));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith('48 of 49 done. Decided shows each one.', 'error', 10000, expect.anything()));
  expect((sent as { items: number[] }).items).toHaveLength(49);
  expect((sent as { items: number[] }).items).not.toContain(2);

  await userEvent.click(screen.getByRole('tab', { name: 'Decided' }));
  expect(await screen.findByText(/48 of 50 done/)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Show the list' }));
  const rows = within(screen.getByRole('list', { name: 'What is in this list' })).getAllByRole('listitem');
  expect(rows[1]).toHaveTextContent('Left out');
  expect(rows[2]).toHaveTextContent('This question is locked.');
});

it('shows what an item carries when nothing names it, and needs one tick to approve', async () => {
  proposals = [list({ items: [row(1, { name: null, arguments: { question: 12, access_code: '•••' } }), row(2, { name: null })] })];
  render(<ApprovalsPage />);

  expect(await screen.findByText('Item 1')).toBeInTheDocument();
  expect(screen.getByText('12').closest('span')).toHaveTextContent('Question: 12');
  await userEvent.click(screen.getByRole('button', { name: 'Untick all' }));
  expect(screen.getByRole('button', { name: 'Approve 0' })).toBeDisabled();
});

describe('what each one will do (WHIT-2008)', () => {
  const only = async () => within(await screen.findByRole('list', { name: 'What is in this list' })).getByRole('listitem');

  it('says all a named item sends when its tool gives no preview', async () => {
    const sends = { id: 7, to: ['bakery@example.com', 'second@example.com'], lines: [{ description: 'Cake', quantity: 3 }], access_code: '•••' };
    proposals = [list({ items: [row(1, { name: 'INV-2026-0002 · Example Bakery', arguments: sends })] })];
    render(<ApprovalsPage />);

    const item = await only();
    expect(item).toHaveTextContent('To: bakery@example.com, second@example.com');
    expect(item).toHaveTextContent('Lines: Description: Cake, Quantity: 3');
    expect(item).toHaveTextContent('Access code: •••');
    expect(item).not.toHaveTextContent('Id: 7');
  });

  it('keeps the preview and opens everything else the item sends', async () => {
    const diff = [{ label: 'Due date', before: '1 May', after: '1 June' }];
    proposals = [list({ items: [row(1, { name: 'INV-2026-0002', diff, arguments: { id: 7, due_date: '2027-06-01', copy_to: 'second@example.com' } })] })];
    render(<ApprovalsPage />);

    const item = await only();
    expect(item).toHaveTextContent('Due date: 1 May → 1 June');
    expect(item).not.toHaveTextContent('second@example.com');
    await userEvent.click(within(item).getByRole('button', { name: /^Everything it sends \(3\)/ }));
    expect(item).toHaveTextContent('Copy to: second@example.com');
    expect(within(item).getByRole('checkbox')).toBeChecked();
  });

  it('does the same for one request, with its secrets covered', async () => {
    const diff = [{ label: 'Due date', before: '1 May', after: '1 June' }];
    proposals = [list({ items: null, summary: 'Change an invoice', diff, arguments: { id: 7, due_date: '2027-06-01', copy_to: 'second@example.com', api_token: 'abc' } })];
    render(<ApprovalsPage />);

    await userEvent.click(await screen.findByRole('button', { name: /^Everything it sends \(4\)/ }));
    expect(screen.getByText('second@example.com')).toBeInTheDocument();
    expect(screen.getByText('•••')).toBeInTheDocument();
    expect(screen.queryByText('abc')).not.toBeInTheDocument();
  });
});

it('is opened on its own from the list view, even when it can be undone', async () => {
  proposals = [list({ tier: 1, undoWindowSeconds: 1800 })];
  render(<ApprovalsPage />);

  await screen.findAllByRole('checkbox');
  await userEvent.click(screen.getByRole('button', { name: 'How to review: One at a time' }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'List' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Open' }));
  expect(await screen.findByText('Each one can be undone on its own for 30 minutes')).toBeInTheDocument();
});

it('puts Approve under the whole list, which is never cut off in a box of its own', async () => {
  proposals = [list()];
  render(<ApprovalsPage />);

  const box = await screen.findByRole('list', { name: 'What is in this list' });
  expect(box.className).not.toMatch(/max-h|overflow/);
  const last = within(box).getAllByRole('listitem')[49];
  const approve = screen.getByRole('button', { name: 'Approve 50' });
  expect(last.compareDocumentPosition(approve) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
});

it('writes a date the way the workspace does, on one line, and leaves a number that looks like one', async () => {
  const diff = [{ label: 'due_date', before: '2027-01-05', after: '2027-02-05' }, { label: 'starts_at', after: '2027-02-05 09:30' }, { label: 'number', after: 'INV-2027-02-05' }, { label: 'other', after: '2027-02-31' }];
  proposals = [list({ items: [row(1, { diff })] })];
  render(<ApprovalsPage />);

  const text = within(await screen.findByRole('list', { name: 'What is in this list' })).getByRole('listitem').textContent;
  expect(text).toContain('Due date: 5\u00a0Jan\u00a02027 → 5\u00a0Feb\u00a02027');
  expect(text).toContain('Starts at: 5\u00a0Feb\u00a02027\u00a009:30');
  expect(text).toContain('Number: INV-2027-02-05');
  expect(text).toContain('Other: 2027-02-31');
});

it('says which field on the line that opens its other language', async () => {
  proposals = [list({ items: [row(1, { arguments: { id: 1, notes: { en: 'Thank you', ar: 'شكرًا' } } })] })];
  render(<ApprovalsPage />);

  const item = within(await screen.findByRole('list', { name: 'What is in this list' })).getByRole('listitem');
  expect(within(item).getByRole('button', { name: 'Notes · Also in Arabic' })).toBeInTheDocument();
  expect(within(item).queryByText('Notes', { exact: true })).not.toBeInTheDocument();
});

it('shows a row for the person under the name, which is not said twice', async () => {
  const diff = [{ label: 'Question', after: 'Question 1' }, { label: 'Right answer', after: 'Because of the yeast', peopleOnly: true }];
  proposals = [list({ items: [row(1, { diff })] })];
  render(<ApprovalsPage />);

  const item = within(await screen.findByRole('list', { name: 'What is in this list' })).getByRole('listitem');
  expect(item).toHaveTextContent('Because of the yeast');
  expect(item.textContent?.match(/Question 1/g)).toHaveLength(1);
});

it('waits with Approve on one call until every change was opened, unless it can be undone', async () => {
  const diff = ['A', 'B', 'C', 'D'].map((label) => ({ label, after: `Value ${label}` }));
  proposals = [list({ items: null, diff, summary: 'Approve a question' })];
  const { unmount } = render(<ApprovalsPage />);

  expect(await screen.findByRole('button', { name: 'Approve' })).toBeDisabled();
  expect(screen.getByText('Open all 4 changes to approve')).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Show all 4 changes' }));
  expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled();
  unmount();

  proposals = [list({ items: null, diff, summary: 'Approve a question', tier: 1, undoWindowSeconds: 1800 })];
  render(<ApprovalsPage />);
  expect(await screen.findByRole('button', { name: 'Approve' })).toBeEnabled();
});

it('says so when an item may have been done, instead of calling it not started', async () => {
  proposals = [
    list({
      status: 'approved',
      decidedAt: new Date().toISOString(),
      items: [row(1, { status: 'done' }), row(2, { status: 'unsure' }), row(3, { status: 'not_run' })],
    }),
  ];
  render(<ApprovalsPage />);

  await userEvent.click(await screen.findByRole('tab', { name: 'Decided' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Show the list' }));
  const rows = within(screen.getByRole('list', { name: 'What is in this list' })).getAllByRole('listitem');
  expect(rows[1]).toHaveTextContent('Not sure it was done. Check before asking again.');
  expect(rows[1]).not.toHaveTextContent('Not started');
  expect(rows[2]).toHaveTextContent('Not started');
});
