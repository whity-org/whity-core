/**
 * #978 — the inbox screen, as a CONSUMER of the #881 source registry.
 *
 * The assertions worth having here are the ones that would catch the screen
 * quietly becoming a routing surface again:
 *
 *  - it asks `/api/v1/me/inbox/sources` and renders whatever came back, rather
 *    than hardcoding routing;
 *  - it always sends `?source=`, because `MeInboxApiHandler` 422s without one and
 *    a missing source would look like an empty inbox;
 *  - it does NOT merge sources — two registered sources produce a tab strip and
 *    one request, never one blended list;
 *  - "nothing awaits you" and "nothing on this install sends work" are DIFFERENT
 *    renderings, because they are different facts (#756).
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, fireEvent, within } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast }),
}));

const push = jest.fn();
let mockSearch = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push }),
  useSearchParams: () => new URLSearchParams(mockSearch),
}));

import InboxPage from '@/app/(protected)/admin/inbox/page';

function jsonResponse(status: number, body: unknown) {
  return Promise.resolve({
    ok: status >= 200 && status < 300,
    status,
    json: () => Promise.resolve(body),
  });
}

const ROUTING_SOURCE = {
  key: 'document_routing',
  label: 'Documents awaiting you',
  origin: 'core',
  item_fields: ['id', 'title'],
  open_count: 2,
};

const OTHER_SOURCE = {
  key: 'acme_approvals',
  label: 'Approvals',
  origin: 'acme',
  item_fields: ['id', 'title'],
  open_count: 5,
};

function routingItem(overrides: Record<string, unknown> = {}) {
  return {
    id: '41',
    title: 'Purchase order 9912',
    subtitle: 'Purchase order',
    timestamp: '2026-08-20T09:00:00Z',
    status: 'Forwarded to you',
    resource_type: 'document',
    resource_id: '318',
    meta: {
      route_id: 5,
      step_id: 12,
      document_id: 318,
      open: true,
      arrived_by: 'forwarded',
    },
    ...overrides,
  };
}

function pagination(total: number) {
  return { page: 1, perPage: 25, total, totalPages: total === 0 ? 0 : 1 };
}

/** Every inbox request the page can make, keyed by whether it carries a source. */
function wire(sources: unknown[], items: unknown[]) {
  mockApiClient.mockImplementation((url: string) => {
    if (url === '/api/v1/me/inbox/sources') return jsonResponse(200, { data: sources });
    if (url.startsWith('/api/v1/me/inbox?')) {
      const query = new URLSearchParams(url.slice(url.indexOf('?') + 1));
      const source = query.get('source');
      if (source === null || source === '') {
        // What the real server does. If the page ever stops sending a source,
        // this is the failure it should produce rather than an empty list.
        return jsonResponse(422, { error: "'source' is required" });
      }
      return jsonResponse(200, {
        data: items,
        pagination: pagination(items.length),
        source,
      });
    }
    return jsonResponse(404, {});
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  mockSearch = '';
});

describe('InboxPage', () => {
  it('reads the #881 source catalogue and lists that source’s items', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);

    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());
    expect(mockApiClient).toHaveBeenCalledWith('/api/v1/me/inbox/sources');
    // The subtitle is the template name — what KIND of thing is waiting.
    expect(screen.getByText('Purchase order')).toBeInTheDocument();
    // The state is a word the app composes and translates, not the server's sentence.
    expect(screen.getByText('To review')).toBeInTheDocument();
    expect(screen.queryByText('Forwarded to you')).not.toBeInTheDocument();
  });

  it('always sends ?source= — never an unsourced request', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);

    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    const listCalls = mockApiClient.mock.calls
      .map((call) => String(call[0]))
      .filter((url) => url.startsWith('/api/v1/me/inbox?'));

    expect(listCalls.length).toBeGreaterThan(0);
    for (const url of listCalls) {
      expect(url).toContain('source=document_routing');
    }
  });

  it('does not merge sources: two sources give a tab strip and one list', async () => {
    wire([ROUTING_SOURCE, OTHER_SOURCE], [routingItem()]);

    render(<InboxPage />);

    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    // A tab per source, each carrying its own count.
    const tabs = within(screen.getByRole('tablist', { name: 'Inbox sources' })).getAllByRole('tab');
    expect(tabs).toHaveLength(2);
    expect(screen.getByText('5')).toBeInTheDocument();

    // Exactly one source was requested, not both blended together.
    const requested = new Set(
      mockApiClient.mock.calls
        .map((call) => String(call[0]))
        .filter((url) => url.startsWith('/api/v1/me/inbox?'))
        .map((url) => new URLSearchParams(url.slice(url.indexOf('?') + 1)).get('source'))
    );
    expect(requested).toEqual(new Set(['document_routing']));
  });

  describe('which source it opens on (WHIT-1613)', () => {
    const EMPTY_SOURCE = { ...OTHER_SOURCE, key: 'accounting_stock_cost', label: 'Stock with no cost', open_count: 0 };
    const requestedSources = () =>
      mockApiClient.mock.calls
        .map((call) => String(call[0]))
        .filter((url) => url.startsWith('/api/v1/me/inbox?'))
        .map((url) => new URLSearchParams(url.slice(url.indexOf('?') + 1)).get('source'));
    const selectedTab = () =>
      within(screen.getByRole('tablist', { name: 'Inbox sources' })).getByRole('tab', { selected: true });
    /** Serve the agents' proposals when `ready` resolves. */
    const withProposals = (proposals: unknown[], ready: Promise<void> = Promise.resolve()) => {
      const wired = mockApiClient.getMockImplementation();
      mockApiClient.mockImplementation((url: string, init?: unknown) =>
        url.startsWith('/api/v1/me/agent-proposals')
          ? ready.then(() => jsonResponse(200, { data: proposals }))
          : wired!(url, init)
      );
    };
    const PROPOSAL = { id: 7, summary: 'Reorder flour', agent: { name: 'Stock assistant' }, createdAt: '2026-11-16T08:00:00Z', status: 'waiting' };

    it('opens the first source with something waiting, not the first in the list', async () => {
      wire([EMPTY_SOURCE, ROUTING_SOURCE, OTHER_SOURCE], [routingItem()]);
      render(<InboxPage />);

      await screen.findByText('Purchase order 9912');
      expect(selectedTab()).toHaveTextContent('Documents awaiting you');
      expect(new Set(requestedSources())).toEqual(new Set(['document_routing']));
    });

    it('opens the first source when nothing is waiting anywhere', async () => {
      wire([EMPTY_SOURCE, { ...ROUTING_SOURCE, open_count: 0 }], []);
      render(<InboxPage />);

      await screen.findByText('Nothing is waiting for you');
      expect(selectedTab()).toHaveTextContent('Stock with no cost');
    });

    it('opens the agents asking when only they are waiting', async () => {
      wire([EMPTY_SOURCE], []);
      withProposals([PROPOSAL]);
      render(<InboxPage />);

      expect(await screen.findByTestId('inbox-proposal-7')).toBeInTheDocument();
      expect(requestedSources()).toEqual([]);
    });

    it('opens the source named in the address, even with nothing waiting there', async () => {
      mockSearch = 'source=accounting_stock_cost';
      wire([ROUTING_SOURCE, EMPTY_SOURCE], []);
      render(<InboxPage />);

      await screen.findByText('Nothing is waiting for you');
      expect(selectedTab()).toHaveTextContent('Stock with no cost');
      expect(new Set(requestedSources())).toEqual(new Set(['accounting_stock_cost']));
    });

    it('falls back to what is waiting when the address names no known source', async () => {
      mockSearch = 'source=gone';
      wire([EMPTY_SOURCE, ROUTING_SOURCE], [routingItem()]);
      render(<InboxPage />);

      await screen.findByText('Purchase order 9912');
      expect(selectedTab()).toHaveTextContent('Documents awaiting you');
    });

    it('keeps a click on an empty source', async () => {
      wire([EMPTY_SOURCE, ROUTING_SOURCE], [routingItem()]);
      render(<InboxPage />);
      await screen.findByText('Purchase order 9912');

      await userEvent.click(screen.getByRole('tab', { name: 'Stock with no cost' }));
      await waitFor(() => expect(requestedSources()).toContain('accounting_stock_cost'));
      expect(selectedTab()).toHaveTextContent('Stock with no cost');
    });

    it('stays where it opened when more arrives afterwards', async () => {
      let arrive: () => void = () => undefined;
      wire([EMPTY_SOURCE, ROUTING_SOURCE], [routingItem()]);
      withProposals([PROPOSAL], new Promise<void>((resolve) => { arrive = resolve; }));
      render(<InboxPage />);
      // It did not wait for the proposals: something before them was waiting.
      await screen.findByText('Purchase order 9912');

      arrive();
      await screen.findByRole('tab', { name: /Agents asking you/ });
      expect(selectedTab()).toHaveTextContent('Documents awaiting you');
      expect(new Set(requestedSources())).toEqual(new Set(['document_routing']));
    });
  });

  it('switching source requests the other source and resets to page 1', async () => {
    wire([ROUTING_SOURCE, OTHER_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    await userEvent.click(screen.getByRole('tab', { name: /approvals/i }));

    await waitFor(() => {
      const urls = mockApiClient.mock.calls.map((call) => String(call[0]));
      expect(urls.some((u) => u.includes('source=acme_approvals'))).toBe(true);
    });

    const switched = mockApiClient.mock.calls
      .map((call) => String(call[0]))
      .find((u) => u.includes('source=acme_approvals'));
    expect(switched).toContain('page=1');
  });

  it('shows no tab strip when only one source is registered', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    expect(screen.queryByRole('tablist', { name: 'Inbox sources' })).not.toBeInTheDocument();
  });

  it('has the three tabs of the design: Waiting for me, Mentions, Updates', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    const top = within(screen.getByRole('tablist', { name: 'Inbox' })).getAllByRole('tab');
    expect(top.map((tab) => tab.textContent)).toEqual(['Waiting for me', 'Mentions', 'Updates']);
  });

  it('lists agents asking the person as one more source, opening Approvals', async () => {
    const base = mockApiClient.getMockImplementation();
    wire([ROUTING_SOURCE], [routingItem()]);
    const wired = mockApiClient.getMockImplementation();
    mockApiClient.mockImplementation((url: string, init?: unknown) => {
      if (url.startsWith('/api/v1/me/agent-proposals')) {
        return jsonResponse(200, { data: [{ id: 7, summary: 'Reorder flour', agent: { name: 'Stock assistant' }, createdAt: '2026-11-16T08:00:00Z', status: 'waiting' }] });
      }
      return (wired ?? base)!(url, init);
    });

    render(<InboxPage />);
    const strip = await screen.findByRole('tablist', { name: 'Inbox sources' });
    await userEvent.click(within(strip).getByRole('tab', { name: /Agents asking you/ }));

    await userEvent.click(await screen.findByTestId('inbox-proposal-7'));
    expect(push).toHaveBeenCalledWith('/admin/approvals');
  });

  it('shows Mentions from the notices, and opening one marks it read', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);
    const wired = mockApiClient.getMockImplementation();
    const calls: string[] = [];
    mockApiClient.mockImplementation((url: string, init?: unknown) => {
      calls.push(url);
      if (url.startsWith('/api/v1/me/notifications?') && url.includes('tab=mentions')) {
        return jsonResponse(200, {
          data: [{ id: 41, type: 'chat.mention', subject: 'Awss mentioned you', body: 'Can you check the order?', data: { url: '/chat?c=12' }, read: false, created_at: '2026-11-16T08:00:00Z' }],
          pagination: pagination(1),
          unread: { mentions: 1, updates: 0 },
          unread_count: 1,
        });
      }
      if (url === '/api/v1/me/notifications/41/read') return jsonResponse(204, {});
      return wired!(url, init);
    });

    render(<InboxPage />);
    await userEvent.click(screen.getByTestId('inbox-tab-mentions'));
    await userEvent.click(await screen.findByTestId('inbox-notice-41'));

    await waitFor(() => expect(calls).toContain('/api/v1/me/notifications/41/read'));
    expect(push).toHaveBeenCalledWith('/chat?c=12');
  });

  it('defaults to open items and can include history', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    // Open-only is the default, so `open` is not sent at all.
    const first = mockApiClient.mock.calls
      .map((call) => String(call[0]))
      .find((u) => u.startsWith('/api/v1/me/inbox?'));
    expect(first).not.toContain('open=0');

    fireEvent.click(screen.getByRole('button', { name: /including done/i }));

    await waitFor(() => {
      const urls = mockApiClient.mock.calls.map((call) => String(call[0]));
      expect(urls.some((u) => u.includes('open=0'))).toBe(true);
    });
  });

  it('links a routing item to its circulation page', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    // Every row opens its item (P.1).
    fireEvent.click(screen.getByText('Purchase order 9912'));
    expect(push).toHaveBeenCalledWith('/admin/document-library/318?tab=routing');
  });

  it('marks a decision item, in a word this build can translate', async () => {
    // #1030 supplies both halves and the client ignored both until #1041: the
    // server's own status sentence ("Awaiting your decision"), and the machine
    // flag `meta.decision` that a client is meant to read BEFORE it renders
    // anything, because the acts available differ.
    wire(
      [ROUTING_SOURCE],
      [
        routingItem({
          status: 'Awaiting your decision',
          meta: { ...routingItem().meta, decision: true },
        }),
      ]
    );

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    // The server's sentence is composed in PHP with no key a translator can
    // reach, so the state is this screen's own word, from the machine flag.
    expect(screen.getByText('Your decision')).toBeInTheDocument();
    expect(screen.queryByText('Awaiting your decision')).not.toBeInTheDocument();
  });

  it('does not mark an ordinary circulation item as a decision', async () => {
    wire([ROUTING_SOURCE], [routingItem()]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    // The fixture carries no `decision` key at all — the shape a server older
    // than #1030 sends. Absence is read as false, and the item keeps its link.
    expect(screen.queryByText('Your decision')).not.toBeInTheDocument();
    expect(screen.getByText('To review')).toBeInTheDocument();
  });

  it('does not label a decision you have already answered as still waiting', async () => {
    wire(
      [ROUTING_SOURCE],
      [
        routingItem({
          status: 'Done',
          meta: { ...routingItem().meta, decision: true, open: false },
        }),
      ]
    );

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Purchase order 9912')).toBeInTheDocument());

    expect(screen.getByText('Done')).toBeInTheDocument();
    expect(screen.queryByText('Your decision')).not.toBeInTheDocument();
  });

  it('renders an item with no routing meta as text, never as a dead link', async () => {
    // An item from another source: the named fields are there, `meta` is not
    // routing's. It must still render — #881's aggregate is source-agnostic.
    wire([OTHER_SOURCE], [routingItem({ meta: { ticket: 'abc' }, title: 'Expense claim 4' })]);

    render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Expense claim 4')).toBeInTheDocument());

    expect(screen.queryByRole('button', { name: 'Expense claim 4' })).not.toBeInTheDocument();
  });

  it('distinguishes an empty inbox from an installation with no sources', async () => {
    wire([ROUTING_SOURCE], []);

    const { unmount } = render(<InboxPage />);
    await waitFor(() => expect(screen.getByText('Nothing is waiting for you')).toBeInTheDocument());
    unmount();

    jest.clearAllMocks();
    wire([], []);

    render(<InboxPage />);
    await waitFor(() =>
      expect(
        screen.getByText(/nothing on this installation sends work to an inbox/i)
      ).toBeInTheDocument()
    );
    // Not the "you are up to date" message — a different fact.
    expect(screen.queryByText('Nothing is waiting for you')).not.toBeInTheDocument();
  });

  it('surfaces the server’s own message when the catalogue fails', async () => {
    mockApiClient.mockImplementation((url: string) => {
      if (url === '/api/v1/me/inbox/sources') {
        return jsonResponse(500, { error: 'The registry could not be read' });
      }
      return jsonResponse(404, {});
    });

    render(<InboxPage />);

    await waitFor(() =>
      expect(screen.getByText('The registry could not be read')).toBeInTheDocument()
    );
  });
});
