/**
 * WHIT-1816: the Inbox as one list. What is worth holding on to:
 *
 *  - one row of controls, and one read that the list, its number and its types
 *    all come from, so they can't disagree;
 *  - old `?source=` links still open that kind;
 *  - only a change that stays inside the workspace and can be undone is
 *    approved on the row; the rest opens;
 *  - a failed read never says "nothing is waiting".
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import { createPageSearchStore, PageSearchProvider } from '@whity/ui/page-search';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }) }));
const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
const mockPush = jest.fn();
let mockSearch = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: mockPush }),
  useSearchParams: () => new URLSearchParams(mockSearch),
}));

import InboxPage from '@/app/(protected)/admin/inbox/page';
import { changesInRow } from '@/components/agents/decide-in-row';
import type { AgentProposal } from '@/components/agents/proposals';

const answer = (status: number, body: unknown) =>
  Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) });

type Row = Record<string, unknown> & { key: string; source: string };

const document = (meta: Record<string, unknown> = {}, title = 'Purchase order 9912'): Row => ({
  key: 'document_routing:41',
  kind: 'inbox',
  source: 'document_routing',
  at: '2026-08-20T09:00:00Z',
  item: {
    id: '41', title, subtitle: 'Purchase order', status: 'Awaiting your decision', resource_type: 'document', resource_id: '318',
    meta: { route_id: 5, step_id: 12, document_id: 318, open: true, arrived_by: 'forwarded', ...meta },
  },
});

const PROPOSAL = {
  id: 7, status: 'waiting', tool: 'post_api_contacts', tier: 1, summary: 'Add a contact', subject: null, diff: null, arguments: { name: 'Learnco', phone: '06 555 0142' },
  permissions: ['contacts:write'], undoWindowSeconds: 1800, items: null, agentPaused: false, agent: { name: 'Sales agent', nameAr: null }, createdAt: '2026-11-16 08:00:00',
} as unknown as AgentProposal;
const proposalRow = (over: Partial<AgentProposal> = {}): Row => ({
  key: 'agent_proposals:7', kind: 'proposal', source: 'agent_proposals', at: '2026-11-16T08:00:00Z', proposal: { ...PROPOSAL, ...over },
});
const PLUGIN_ROW: Row = {
  key: 'acme:3', kind: 'inbox', source: 'acme', at: '2026-08-19T09:00:00Z',
  item: { id: '3', title: 'Expense claim 4', subtitle: null, status: 'x', resource_type: 'claim', resource_id: '3', meta: { url: '/x/acme/3' } },
};

let gone: Set<string>;
/** The server's list, over `rows`: filters by kind and pages like the real one. */
function serve(rows: Row[], extra: Record<string, unknown> = {}, labels: Record<string, string> = { acme: 'Expense claims' }) {
  mockApiClient.mockImplementation((url: string) => {
    const at = new URL(url, 'http://x');
    if (at.pathname === '/api/v1/me/waiting') {
      const left = rows.filter((row) => !gone.has(row.key));
      const source = at.searchParams.get('source');
      if (source !== null && !rows.some((row) => row.source === source)) return answer(422, { error: 'Unknown source' });
      const listed = left.filter((row) => source === null || row.source === source);
      const from = Number(at.searchParams.get('cursor') ?? 0);
      const to = from + Number(at.searchParams.get('limit') ?? 25);
      const kinds = [...new Set(left.map((row) => row.source))];
      return answer(200, {
        data: listed.slice(from, to),
        counts: { inbox: 0, proposals: 0, total: left.length },
        types: kinds.map((key) => ({ key, label: labels[key] ?? key, count: left.filter((row) => row.source === key).length })),
        next_cursor: to < listed.length ? String(to) : null,
        unavailable: [], truncated: [], ...extra,
      });
    }
    if (/agent-proposals\/7\/(approve|decline)$/.test(at.pathname)) {
      gone.add('agent_proposals:7');
      return answer(200, { data: { ...PROPOSAL, status: 'declined', action: null } });
    }
    if (at.pathname.endsWith('/agent-proposals/7/decline/undo')) {
      gone.delete('agent_proposals:7');
      return answer(200, { data: PROPOSAL });
    }
    if (at.pathname === '/api/v1/me/notifications') {
      const mentions = at.searchParams.get('tab') === 'mentions';
      return answer(200, {
        data: mentions ? [{ id: 41, type: 'chat.mention', subject: 'Awss mentioned you', body: '', data: { url: '/chat?c=12' }, read: false, created_at: '2026-11-16T08:00:00Z' }] : [],
        pagination: { page: 1, perPage: 25, total: 1, totalPages: 1 },
        unread: { mentions: 1, updates: 0 },
      });
    }
    return answer(204, {});
  });
}
const asked = () => mockApiClient.mock.calls.map((call) => String(call[0]));

beforeEach(() => {
  jest.clearAllMocks();
  mockSearch = '';
  gone = new Set();
  window.history.replaceState(null, '', '/admin/inbox');
});

describe('InboxPage', () => {
  it('shows every kind in one list, with one row of tabs and the list’s own count', async () => {
    serve([document(), proposalRow(), PLUGIN_ROW]);
    render(<InboxPage />);

    expect(await screen.findAllByRole('listitem')).toHaveLength(3);
    expect(screen.getAllByRole('tablist')).toHaveLength(1);
    await waitFor(() =>
      expect(screen.getAllByRole('tab').map((tab) => tab.textContent)).toEqual(['To do3', 'Mentions1', 'Updates', 'Done'])
    );
  });

  describe('the order (WHIT-2151)', () => {
    const form = (n: number, sent: string): Row => ({
      ...document({ subject_type: 'form_submission', document_id: null, subject_id: n, sent_at: sent }, `Application ${n}`), key: `document_routing:${n}`, at: '2026-12-21T09:00:00Z',
    });
    const rows = [form(1, '2026-12-01 09:00:00'), form(2, '2026-12-05 09:00:00')];
    /** A server that keeps the order, as the real one does. */
    const keeping = (start: string, saved = 200) => {
      let order = start;
      mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
        if (url === '/api/v1/me/display-preferences') {
          if (saved === 200) order = JSON.parse(String(init?.body)).inboxOrder;
          return answer(saved, {});
        }
        const now = order === 'newest' || url.includes('state=done') ? 'newest' : 'oldest';
        return url.startsWith('/api/v1/me/waiting')
          ? answer(200, { data: now === 'oldest' ? rows : [...rows].reverse(), counts: { total: 2 }, types: [], order: now, next_cursor: null, unavailable: [], truncated: [] })
          : answer(204, {});
      });
    };
    const titles = () => screen.getAllByRole('listitem').map((row) => /Application \d/.exec(row.textContent ?? '')?.[0]);

    it('changes To do for this person and says when each form was first sent', async () => {
      keeping('newest');
      render(<InboxPage />);
      await screen.findAllByRole('listitem');
      expect(titles()).toEqual(['Application 2', 'Application 1']);
      expect(screen.getByText('Sent 1 Dec 2026')).toBeInTheDocument();

      await userEvent.click(screen.getByRole('button', { name: 'Order: Newest first' }));
      await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }));
      await waitFor(() => expect(titles()).toEqual(['Application 1', 'Application 2']));
      expect(await screen.findByRole('button', { name: 'Order: Oldest first' })).toBeInTheDocument();
      // By the day it was sent, so the day it reached this person would only confuse.
      expect(screen.queryByText('21 Dec 2026')).not.toBeInTheDocument();
      expect(asked().filter((url) => url.startsWith('/api/v1/me/waiting')).every((url) => url.includes('order=chosen'))).toBe(true);

      await userEvent.click(screen.getByRole('tab', { name: /Done/ }));
      await waitFor(() => expect(screen.queryByTestId('list-order')).not.toBeInTheDocument());
    });

    it('says so when the order could not be kept', async () => {
      keeping('newest', 500);
      render(<InboxPage />);
      await userEvent.click(await screen.findByRole('button', { name: 'Order: Newest first' }));
      await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }));
      await waitFor(() => expect(mockToast).toHaveBeenCalledWith('The order could not be changed. Try again.', 'error'));
      expect(titles()).toEqual(['Application 2', 'Application 1']);
    });
  });

  it('never offers Approve for a change that could not be shown (WHIT-1641)', async () => {
    serve([proposalRow({ previewFailed: true })]);
    render(<InboxPage />);

    expect(await screen.findByText('Whity couldn’t show what this changes.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Approve/ })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Decline: Add a contact' }));
    await waitFor(() => expect(asked().some((url) => url.endsWith('/agent-proposals/7/decline'))).toBe(true));
  });

  it('says what to do in its own words, never the server’s sentence', async () => {
    serve([document({ decision: true })]);
    render(<InboxPage />);

    const row = within(await screen.findByRole('listitem'));
    expect(row.getByText('Your decision')).toBeInTheDocument();
    expect(row.getByText('Decide')).toBeInTheDocument();
    expect(row.queryByText('Awaiting your decision')).not.toBeInTheDocument();
    expect(row.getByRole('link', { name: 'Purchase order 9912. Decide' })).toHaveAttribute('href', '/admin/document-library/318?tab=routing');
  });

  it('does not show an answered decision as still waiting', async () => {
    mockSearch = 'tab=done';
    serve([document({ decision: true, open: false, closed_verdict: 'approved' })]);
    render(<InboxPage />);

    expect(await screen.findByText('You approved')).toBeInTheDocument();
    expect(screen.queryByText('Decide')).not.toBeInTheDocument();
    expect(asked().some((url) => url.includes('state=done'))).toBe(true);
  });

  it('says where what you sent on is now, and takes it back on the row (WHIT-1856)', async () => {
    mockSearch = 'tab=done';
    const now = { state: 'waiting', stage: 'Head', position: 2, people: ['Awss Haddad'], more: 1, since: null, outcome: null };
    serve([document({ open: false, sent_on: true, can_take_back: true, now }), { ...document({ open: false, now }), key: 'document_routing:42' }]);
    render(<InboxPage />);

    const [mine, colleagues] = await screen.findAllByRole('listitem');
    expect(mine).toHaveTextContent('You sent it on · With Awss Haddad and 1 more, Head');
    expect(within(colleagues).queryByRole('button', { name: /Take it back/ })).not.toBeInTheDocument();
    await userEvent.click(within(mine).getByRole('button', { name: 'Take it back: Purchase order 9912' }));
    await waitFor(() => expect(asked()).toContain('/api/v1/routes/5/actions'));
  });

  it('names a plugin’s kind as the plugin did, and opens the page it gave', async () => {
    serve([PLUGIN_ROW]);
    render(<InboxPage />);

    expect(await screen.findByText('Expense claims')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Expense claim 4. Open' })).toHaveAttribute('href', '/x/acme/3');
  });

  it('filters by one type, keeps it in the address, and clears it from its chip', async () => {
    serve([document(), proposalRow(), PLUGIN_ROW]);
    render(<InboxPage />);
    await screen.findByText('Purchase order 9912');

    await userEvent.click(screen.getByTestId('inbox-types'));
    await userEvent.click(await screen.findByRole('menuitemradio', { name: /Documents/ }));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(1));
    expect(window.location.search).toBe('?tab=todo&source=document_routing');

    await userEvent.click(screen.getByTestId('inbox-types-clear'));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(3));
    // The tab stays: without one, the applications of whoever has some come first.
    expect(window.location.search).toBe('?tab=todo');
  });

  it('opens an old link on its kind, and shows everything when it names none', async () => {
    mockSearch = 'source=acme';
    serve([document(), PLUGIN_ROW]);
    const first = render(<InboxPage />);
    expect(await screen.findAllByRole('listitem')).toHaveLength(1);
    first.unmount();

    mockSearch = 'source=gone';
    render(<InboxPage />);
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(2));
  });

  it('loads the next page on Show more', async () => {
    serve(Array.from({ length: 60 }, (_, n) => ({ ...document({}, `Order ${n}`), key: `document_routing:${n}` })));
    render(<InboxPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Show more' }));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(60));
  });

  it('is searched from the shell’s one field, items not loaded yet included', async () => {
    serve(Array.from({ length: 60 }, (_, n) => ({ ...document({}, `Order ${n}`), key: `document_routing:${n}` })));
    const store = createPageSearchStore('7:1');
    const labels = { showing: (words: string) => `Showing ${words}`, nothing: (words: string) => `Nothing for ${words}`, clear: 'Clear', everywhere: 'Everywhere' };
    render(<PageSearchProvider value={{ store, labels, onEverywhere: () => {} }}><InboxPage /></PageSearchProvider>);
    await screen.findByText('Order 0');
    expect(screen.queryByRole('searchbox')).not.toBeInTheDocument();
    expect(screen.queryByText('Order 57')).not.toBeInTheDocument();

    act(() => store.view()?.onWords('order 57'));
    // Not "nothing" while the rest is still being read.
    expect(store.view()?.found).toBeNull();
    expect(await screen.findByText('Order 57')).toBeInTheDocument();
    await waitFor(() => expect(store.view()?.found).toBe(1));

    act(() => store.view()?.onWords('zzz'));
    expect(await screen.findByText('Nothing for zzz')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Clear' }));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(60));
  });

  it('declines on the row, and Undo brings it back', async () => {
    serve([document(), proposalRow()]);
    render(<InboxPage />);
    // What is decided is in view.
    expect((await screen.findByText('06 555 0142')).parentElement).toHaveTextContent('Phone: 06 555 0142');
    await userEvent.click(screen.getByRole('button', { name: 'Decline: Add a contact' }));
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(1));

    const toast = mockToast.mock.calls.at(-1)?.[3] as { label: string; onClick: () => void };
    expect(toast.label).toBe('Undo');
    toast.onClick();
    await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(2));
  });

  it('moves between rows with the arrow keys', async () => {
    serve([document(), PLUGIN_ROW]);
    render(<InboxPage />);
    const [first, second] = [await screen.findByRole('link', { name: 'Purchase order 9912. Read' }), await screen.findByRole('link', { name: 'Expense claim 4. Open' })];
    first.focus();
    await userEvent.keyboard('{ArrowDown}');
    expect(second).toHaveFocus();
    await userEvent.keyboard('{ArrowUp}');
    expect(first).toHaveFocus();
  });

  it('keeps what waits for a reviewer in a group of its own, in no number (WHIT-2355)', async () => {
    const waits = (people: string[], answered: number) => ({
      ...document({ subject_type: 'form_submission', subject_id: 9, arrived_by: 'issued', with_reviewers: { people, answered, due_at: '2027-01-05 08:00:00' } }, 'Orbit study'), key: 'document_routing:77',
    });
    serve([], { with_others: [waits(['Omar Sami'], 1)] });
    const { unmount } = render(<InboxPage />);
    const group = await screen.findByTestId('inbox-with-reviewers');
    expect(group).toHaveTextContent(/Orbit study.*With Omar Sami, due .*2027.*1 of 2 answered/);
    expect(screen.getByText(/Nothing is waiting for you\. What is with a reviewer/)).toBeInTheDocument();
    expect(screen.getByTestId('inbox-tab-todo')).toHaveTextContent(/^To do$/);
    unmount();
    serve([document()], { with_others: [waits([], 0)] });
    render(<InboxPage />);
    expect(await screen.findByTestId('inbox-with-reviewers')).toHaveTextContent('With a reviewer, due');
    expect(screen.getByTestId('inbox-tab-todo')).toHaveTextContent('To do1');
  });

  it('says in one line that nothing is waiting', async () => {
    serve([]);
    render(<InboxPage />);
    expect(await screen.findByText('You’re all caught up. Nothing is waiting for you.')).toBeInTheDocument();
    expect(screen.queryByTestId('inbox-types')).not.toBeInTheDocument();
  });

  it('never calls a list it could not read empty', async () => {
    serve([], { unavailable: ['document_routing'] });
    render(<InboxPage />);
    expect(await screen.findByText('Your inbox could not be loaded.')).toBeInTheDocument();
    expect(screen.queryByText(/all caught up/)).not.toBeInTheDocument();
  });

  it('opening a mention marks it read', async () => {
    serve([]);
    render(<InboxPage />);
    await userEvent.click(await screen.findByTestId('inbox-tab-mentions'));
    await userEvent.click(await screen.findByTestId('inbox-notice-41'));
    await waitFor(() => expect(asked()).toContain('/api/v1/me/notifications/41/read'));
    expect(mockPush).toHaveBeenCalledWith('/chat?c=12');
  });
});

describe('what may be approved on a row, on Home and in the Inbox', () => {
  it.each([
    ['adding a contact, with every field in view', {}, true],
    ['archiving a record the row names', { arguments: { id: 4 }, subject: 'Learnco' }, true],
    ['archiving a record the row can’t name', { arguments: { id: 4 } }, false],
    ['a field there is no word for', { arguments: { name: 'Learnco', payment_terms: 30 } }, false],
    ['more than a row can show', { arguments: { name: 'a', phone: 'b', email: 'c', mobile: 'd' } }, false],
    ['a text too long to show in full', { arguments: { name: 'Learnco', notes: 'x'.repeat(121) } }, false],
    ['a reply to a customer, though it can be called back', { permissions: ['messages:reply'], arguments: { name: 'Hi' } }, false],
    ['a call that also needs something else', { permissions: ['contacts:write', 'messages:reply'] }, false],
    ['a call of a plugin, whose reach is not known', { permissions: ['acme:write'] }, false],
    ['anything that can’t be undone', { undoWindowSeconds: null }, false],
    ['Check first', { tier: 2 as const }, false],
    ['nothing to show for it', { arguments: {} }, false],
    ['one whose agent is paused', { agentPaused: true }, false],
  ])('%s', (_name, over, may) => {
    expect(changesInRow({ ...PROPOSAL, ...over } as AgentProposal) !== null).toBe(may);
  });
});
