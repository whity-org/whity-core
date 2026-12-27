/**
 * Easy mode's Home and answering what waits (WHIT-1806, docs/design/53-easy-mode.md
 * sections 4 and 5): one next step, only actions the person may do, Undo where
 * the server can undo, and a question before what can't be undone.
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

let mockSearch = '';
const mockPush = jest.fn();
const mockReplace = jest.fn();
const mockRouter = { push: mockPush, replace: mockReplace };
jest.mock('next/navigation', () => ({
  usePathname: () => '/admin/inbox',
  useRouter: () => mockRouter,
  useSearchParams: () => new URLSearchParams(mockSearch),
}));

let mockMode: string | null = 'easy';
jest.mock('@whity/ui/display-preferences', () => ({ ...jest.requireActual('@whity/ui/display-preferences'), useDisplayPreferences: () => ({ appMode: mockMode }) }));
jest.mock('@/lib/branding-context', () => ({ useBranding: () => ({ siteName: 'Whity' }), useHomePath: () => '/dashboard' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, tenant_id: 4 } }) }));
let mockMenu: Record<string, string> = {};
jest.mock('@/components/shell/use-shell-nav', () => ({ useShellNav: () => ({ hrefOf: (id: string) => mockMenu[id] }) }));
let mockCan: string[] = [];
jest.mock('@/lib/capabilities-context', () => ({ useCapabilitiesContext: () => ({ has: (p: string) => mockCan.includes(p) }) }));

let mockWaiting: { data: unknown[]; counts: { total: number }; unavailable: string[] };
let mockRoutes: unknown[];
let mockReviews: unknown[] = [];
let mockDocument: () => { ok: boolean; facts?: unknown };
const mockPost = jest.fn();
let mockInbox: unknown[] = [];
let mockEasy: { actions: unknown[]; next: { plugin: string; source: string }[] };
let mockPluginRoute: () => Promise<unknown>;
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: async (path: string) => {
      if (path === '/api/v1/documents/{id}') return { response: { ok: mockDocument().ok }, data: { data: { key_facts: mockDocument().facts } } };
      if (path === '/api/v1/me/easy-mode') return { response: { ok: true }, data: { data: mockEasy } };
      if (path === '/api/v1/me/reviews') return { response: { ok: true }, data: { data: mockReviews } };
      return { response: { ok: true }, data: path === '/api/v1/me/waiting' ? mockWaiting : { data: mockRoutes } };
    },
    POST: (...args: unknown[]) => mockPost(...args),
  },
  apiFetch: async (path: string) =>
    path.includes('easy-next') ? mockPluginRoute() : { ok: true, status: 200, json: async () => ({ data: mockInbox, customers: false }) },
}));

import { EasyAnswer } from '@/components/easy/easy-answer';
import { EasyHome } from '@/components/easy/easy-home';
import { EasyOr } from '@/components/easy/easy-parts';

const suggestion = {
  id: 31, agent: { name: 'Sales agent', nameAr: null }, status: 'waiting', tool: 'x', tier: 1, summary: 'Send an invoice',
  subject: 'INV-2026-0142', arguments: {}, diff: null, permissions: ['contacts:write'], undoWindowSeconds: 1800, items: null, agentPaused: false,
};
const request = {
  id: '88', title: 'Purchase of flour', subtitle: 'Purchase request', timestamp: '2026-12-23 07:00:00', status: 'open', resource_type: 'document', resource_id: '12',
  sender: { kind: 'person', profile_id: 9, name: 'Ahmad Khalil' },
  meta: { route_id: 5, step_id: 6, document_id: 12, subject_type: 'document', subject_id: 12, open: true, arrived_by: 'issued', decision: true, document_withdrawn: false },
};
const proposalRow = { key: 'proposal:31', kind: 'proposal', at: '2026-12-23 08:00:00', proposal: suggestion };
const requestRow = { key: 'document_routing:88', kind: 'inbox', at: '2026-12-23 07:00:00', item: request };
const waits = (...rows: unknown[]) => ({ data: rows, counts: { total: rows.length }, unavailable: [] });

beforeEach(() => {
  mockSearch = '';
  mockMode = 'easy';
  mockMenu = {};
  mockCan = [];
  mockInbox = [];
  mockReviews = [];
  mockEasy = { actions: [], next: [] };
  mockWaiting = waits();
  mockRoutes = [{ id: 5, steps: [{ id: 6, decision: true, kind: 'decide', inputs: [] }] }];
  mockDocument = () => ({ ok: true, facts: { amounts: [], facts: [] } });
  mockPost.mockReset();
  mockPush.mockReset();
  mockReplace.mockReset();
});

describe('the easy screen or the ordinary page', () => {
  const page = <EasyOr easy={<p>Easy</p>}><p>Ordinary</p></EasyOr>;
  it('is ordinary until the person chooses easy mode', () => {
    mockMode = null;
    render(page);
    expect(screen.getByText('Ordinary')).toBeInTheDocument();
  });
  it('is easy in easy mode, and the ordinary page is one address away', () => {
    const { unmount } = render(page);
    expect(screen.getByText('Easy')).toBeInTheDocument();
    unmount();
    mockSearch = 'whole=1';
    render(page);
    expect(screen.getByText('Ordinary')).toBeInTheDocument();
  });
});

describe('Home', () => {
  it('names who waits, with one button to the request, and counts the rest', async () => {
    mockWaiting = waits(requestRow, proposalRow);
    render(<EasyHome greeting="Good morning, Amro" />);
    expect(await screen.findByRole('heading', { name: 'Ahmad Khalil is waiting for you' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the request' })).toHaveAttribute('href', '/admin/inbox?answer=document_routing%3A88');
    expect(screen.getByRole('link', { name: '1 more thing is waiting' })).toHaveAttribute('href', '/admin/inbox');
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });

  it('puts the oldest first across core and plugins for who chose that (WHIT-2151)', async () => {
    const application = { ...requestRow, at: '2026-12-23 09:00:00', item: { ...request, meta: { ...request.meta, subject_type: 'form_submission', document_id: null, sent_at: '2026-12-01 08:00:00' } } };
    mockEasy = { actions: [], next: [{ plugin: 'salons', source: '/api/salons/easy-next' }] };
    mockPluginRoute = async () => ({ ok: true, status: 200, json: async () => ({ data: [{ id: '1', title: 'A salon request', line: null, action: 'Open', path: '/x', kind: 'waiting', at: '2026-12-10T08:00:00Z' }] }) });
    const newest = { ...waits(application), order: 'newest' };
    mockWaiting = { ...newest, order: 'oldest' } as typeof mockWaiting;
    const { unmount } = render(<EasyHome greeting="Good morning, Amro" />);
    expect(await screen.findByRole('heading', { name: 'Purchase of flour' })).toBeInTheDocument();
    unmount();

    // Newest first goes by the day it came, which is also after the salon's.
    mockWaiting = { ...newest, data: [{ ...application, at: '2026-12-02 09:00:00' }] } as typeof mockWaiting;
    render(<EasyHome greeting="Good morning, Amro" />);
    expect(await screen.findByRole('heading', { name: 'A salon request' })).toBeInTheDocument();
  });

  it('counts what waits as the list does', async () => {
    mockWaiting = waits(requestRow, proposalRow);
    render(<EasyAnswer />);
    // Home: one next and "1 more thing is waiting".
    expect(await screen.findByRole('heading', { name: '2 things are waiting for you' })).toBeInTheDocument();
  });

  it('leads to a certificate still to be signed, which the Inbox does not list', async () => {
    mockReviews = [{
      route_id: 5, subject_type: 'form_submission', subject_id: 14, headline: 'Orbit study', form: {}, reference: null, applicant: 'Huda Saleh',
      sent_at: '2026-12-20 08:00:00', since: '2026-12-21 08:00:00', state: 'certificate', from: null, opinions: { undecided: 0, waiting: 0 }, on_behalf_of: null,
    }];
    render(<EasyHome greeting="Hello" />);
    expect(await screen.findByRole('heading', { name: 'Orbit study' })).toBeInTheDocument();
    expect(screen.getByText('Approved. Print the certificate and sign it')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Go to the certificate' })).toHaveAttribute('href', '/admin/routes/form_submission/14?at=paper');
    expect(screen.queryByText('Nothing is waiting for you.')).toBeNull();
  });

  it('says so when nothing waits, with no filled button', async () => {
    const { container } = render(<EasyHome greeting="Good morning" />);
    expect(await screen.findByText('Nothing is waiting for you.')).toBeInTheDocument();
    expect(container.querySelector('[data-slot=button][data-variant=default]')).toBeNull();
  });

  it('never says nothing waits when the list could not be read', async () => {
    mockWaiting = { ...waits(), unavailable: ['document_routing'] };
    render(<EasyHome greeting="Good morning" />);
    expect(await screen.findByRole('button', { name: 'Try again' })).toBeInTheDocument();
    expect(screen.queryByText('Nothing is waiting for you.')).toBeNull();
  });

  it('puts an unread message next when nothing else waits', async () => {
    mockMenu = { chat: '/chat' };
    mockInbox = [{ id: 41, kind: 'team', type: 'direct', title: 'Awss Haddad', unread: 1, last_message: { body: 'Is it ready?' }, last_message_at: null }];
    render(<EasyHome greeting="Good morning" />);
    expect(await screen.findByRole('heading', { name: 'Awss Haddad wrote to you' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Read the message' })).toHaveAttribute('href', '/chat?c=41');
  });

  describe('with what an app adds', () => {
    const answers = (...rows: Record<string, unknown>[]) => {
      mockEasy = { ...mockEasy, next: [{ plugin: 'LearncoCourses', source: '/api/v1/learnco/easy-next' }] };
      mockPluginRoute = async () => ({ ok: true, status: 200, json: async () => ({ data: rows }) });
    };
    const homework = { id: 'h1', title: 'Homework is waiting', line: 'Grade 4', action: 'See the homework', path: '/admin/x/learnco-courses/12', kind: 'waiting', at: '2026-12-23T07:30:00Z' };

    it('shows the app’s row when it is the newest, and counts what core still has', async () => {
      mockWaiting = waits(requestRow);
      answers(homework);
      render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByRole('heading', { name: 'Homework is waiting' })).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'See the homework' })).toHaveAttribute('href', '/admin/x/learnco-courses/12');
      expect(screen.getByRole('link', { name: '1 more thing is waiting' })).toBeInTheDocument();
    });

    it('keeps core’s request first when it is newer, or urgent (M.43)', async () => {
      mockWaiting = waits(requestRow);
      answers({ ...homework, at: '2026-12-23T06:00:00Z' });
      const { unmount } = render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByRole('heading', { name: 'Ahmad Khalil is waiting for you' })).toBeInTheDocument();
      unmount();
      mockWaiting = waits({ ...requestRow, item: { ...request, urgent: true } });
      answers(homework);
      render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByRole('heading', { name: 'Ahmad Khalil is waiting for you' })).toBeInTheDocument();
    });

    it('puts something unfinished last, and leaves out a row that would leave the app', async () => {
      answers({ ...homework, path: '//example.com/x' }, { ...homework, path: 'https://example.com' }, { ...homework, id: 'd', title: 'Your draft', kind: 'unfinished' });
      render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByRole('heading', { name: 'Your draft' })).toBeInTheDocument();
    });

    it('goes on without an app that fails or never answers', async () => {
      answers(homework);
      mockPluginRoute = async () => ({ ok: false, status: 500, json: async () => ({}) });
      const { unmount } = render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByText('Nothing is waiting for you.')).toBeInTheDocument();
      unmount();
      mockPluginRoute = () => new Promise(() => {});
      render(<EasyHome greeting="Good morning" />);
      expect(await screen.findByText('Nothing is waiting for you.', undefined, { timeout: 4500 })).toBeInTheDocument();
    }, 10_000);

    it('gives apps two of the four places when core fills its own', async () => {
      const action = (n: number) => ({ key: `L:${n}`, plugin: 'L', label: `App action ${n}`, line: null, icon: null, href: `/admin/x/learnco-courses/${n}` });
      mockEasy = { actions: [1, 2, 3].map(action), next: [] };
      mockMenu = { contacts: '/contacts', chat: '/chat', 'member-forms': '/forms', calendar: '/calendar' };
      mockCan = ['calendar:read', 'invoices:write'];
      render(<EasyHome greeting="Good morning" />);
      const names = Array.from((await screen.findByRole('list', { name: 'Choose what to do' })).querySelectorAll('a .font-semibold'), (el) => el.textContent);
      expect(names).toEqual(['Reply to messages', 'See today’s bookings', 'App action 1', 'App action 2']);
    });
  });

  it('offers only what the person may do, four at most', async () => {
    mockMenu = { contacts: '/contacts' };
    const { unmount } = render(<EasyHome greeting="Good morning" />);
    const list = await screen.findByRole('list', { name: 'Choose what to do' });
    expect(list.querySelectorAll('a')).toHaveLength(1);
    unmount();
    mockMenu = { contacts: '/contacts', chat: '/chat', 'member-forms': '/forms', calendar: '/calendar' };
    mockCan = ['invoices:write'];
    render(<EasyHome greeting="Good morning" />);
    expect((await screen.findByRole('list', { name: 'Choose what to do' })).querySelectorAll('a')).toHaveLength(4);
    // The menu has the calendar, but the permission is missing.
    expect(screen.queryByText('See today’s bookings')).toBeNull();
  });
});

describe('answering an agent', () => {
  it('does it at once and offers Undo', async () => {
    mockWaiting = waits(proposalRow);
    mockSearch = 'answer=proposal:31';
    mockPost.mockResolvedValue({ response: { ok: true }, data: { data: { action: { id: 77, undoableUntil: '2026-12-23T09:00:00Z' } } } });
    render(<EasyAnswer />);
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, do it' }));
    expect(mockPost).toHaveBeenCalledWith('/api/v1/me/agent-proposals/{id}/approve', expect.objectContaining({ params: { path: { id: 31 } } }));
    await userEvent.click(await screen.findByRole('button', { name: 'Undo' }));
    expect(mockPost).toHaveBeenLastCalledWith('/api/v1/me/agent-actions/{id}/undo', expect.objectContaining({ params: { path: { id: 77 } } }));
    expect(await screen.findByRole('heading', { name: 'It is undone.' })).toBeInTheDocument();
  });

  it('says a text also has another language, and opens it (WHIT-1965)', async () => {
    mockWaiting = waits({ ...proposalRow, proposal: { ...suggestion, arguments: { id: 5, name: { ar: 'خصم صغير', en: 'Small discount' }, note: { en: 'Hello' } } } });
    mockSearch = 'answer=proposal:31';
    render(<EasyAnswer />);
    expect(await screen.findByText('Small discount')).toBeInTheDocument();
    expect(screen.queryByText('5')).toBeNull();
    expect(screen.getByText('There is no Arabic text.')).toBeInTheDocument();
    expect(screen.queryByText('خصم صغير')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Also in Arabic' }));
    expect(screen.getByText('خصم صغير')).toBeInTheDocument();
  });

  it('says what went wrong and keeps the question', async () => {
    mockWaiting = waits(proposalRow);
    mockSearch = 'answer=proposal:31';
    mockPost.mockResolvedValue({ response: { ok: false }, error: { error: 'The invoice changed.' } });
    render(<EasyAnswer />);
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, do it' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('The invoice changed.');
    expect(screen.getByRole('button', { name: 'Yes, do it' })).toBeEnabled();
  });

  it('shows every change where it offers Yes (WHIT-2039)', async () => {
    mockWaiting = waits({ ...proposalRow, proposal: { ...suggestion, arguments: { id: 5, name: 'Northwind', phone: '079 000 0000' }, diff: [{ field: 'name', before: 'North wind', after: 'Northwind' }, { field: 'phone', after: '079 000 0000' }] } });
    mockSearch = 'answer=proposal:31';
    render(<EasyAnswer />);
    expect(await screen.findByRole('button', { name: 'Yes, do it' })).toBeInTheDocument();
    expect(screen.getAllByRole('term').map((term) => term.textContent)).toEqual(['About', 'Name', 'Phone']);
    expect(screen.getAllByRole('definition').map((value) => value.textContent)).toEqual(['INV-2026-0142', 'Northwind', '079 000 0000']);
  });

  it.each([
    ['more changes than fit', { arguments: { name: 'a', email: 'b', phone: 'c', notes: 'd' } }],
    ['a change it has no word for', { arguments: { credit_limit: 500 } }],
    ['something that can leave the workspace', { permissions: ['invoices:send'] }],
  ])('has no Yes for %s, and opens the request (WHIT-2039)', async (_what, over) => {
    mockWaiting = waits({ ...proposalRow, proposal: { ...suggestion, ...over } });
    mockSearch = 'answer=proposal:31';
    render(<EasyAnswer />);
    expect(await screen.findByRole('link', { name: 'Open the request' })).toHaveAttribute('href', '/admin/approvals?whole=1');
    expect(screen.queryByRole('button', { name: 'Yes, do it' })).toBeNull();
    expect(screen.getByRole('button', { name: 'No, don’t do it' })).toBeInTheDocument();
  });

  it('sends anything that is not ordinary to its full page', async () => {
    mockWaiting = waits({ ...proposalRow, proposal: { ...suggestion, tier: 3 } }, { ...proposalRow, key: 'proposal:32', proposal: { ...suggestion, id: 32, agentPaused: true } });
    render(<EasyAnswer />);
    const rows = (await screen.findByRole('list', { name: 'Waiting for you' })).querySelectorAll('a');
    expect([...rows].map((row) => row.getAttribute('href'))).toEqual(['/admin/approvals?whole=1', '/admin/approvals?whole=1']);
  });
});

describe('answering a request', () => {
  beforeEach(() => {
    mockWaiting = waits(requestRow);
    mockSearch = 'answer=document_routing:88';
  });

  it('says it is final before the person answers, then approves', async () => {
    mockPost.mockResolvedValue({ response: { ok: true }, data: { decided: 'approved' } });
    render(<EasyAnswer />);
    expect(await screen.findByRole('heading', { name: 'Do you approve “Purchase of flour”?' })).toBeInTheDocument();
    expect(screen.getByText('You can’t change your answer afterwards.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Yes, approve' }));
    expect(mockPost.mock.calls[0][1]).toEqual({ params: { path: { id: 12, routeId: 5 } }, body: { action: 'acknowledged', verdict: 'approved' } });
    expect(await screen.findByRole('heading', { name: 'You approved it.' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Undo' })).toBeNull();
  });

  it('shows the amount first, then what the document is about', async () => {
    mockDocument = () => ({ ok: true, facts: { amounts: [{ label: 'Total', value: 'JOD 312.000' }], facts: [{ label: 'Supplier', value: 'Northwind' }] } });
    render(<EasyAnswer />);
    await screen.findByRole('button', { name: 'Yes, approve' });
    expect(screen.getAllByRole('term').map((term) => term.textContent)).toEqual(['Total', 'Supplier', 'Asked by', 'What it is', 'Asked']);
    expect(screen.getByText('JOD 312.000')).toBeInTheDocument();
  });

  it('says so when there is no amount, and when it could not be read', async () => {
    const { unmount } = render(<EasyAnswer />);
    expect(await screen.findByText('No amount is given. Read the whole document to be sure.')).toBeInTheDocument();
    unmount();
    mockDocument = () => ({ ok: false });
    render(<EasyAnswer />);
    expect(await screen.findByText('It did not load. Read the whole document before you answer.')).toBeInTheDocument();
  });

  it('says when others still have to answer', async () => {
    mockPost.mockResolvedValue({ response: { ok: true }, data: { decided: null } });
    render(<EasyAnswer />);
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, approve' }));
    expect(await screen.findByText('Other people still have to answer it.')).toBeInTheDocument();
  });

  it('asks before No, with the way back as the filled button, and keeps the reason', async () => {
    mockSearch = 'answer=document_routing:88&step=no';
    mockPost.mockResolvedValue({ response: { ok: true }, data: { decided: 'rejected' } });
    render(<EasyAnswer />);
    expect(await screen.findByRole('button', { name: 'Back to the request' })).toHaveAttribute('data-variant', 'default');
    await userEvent.type(screen.getByLabelText('Why not?'), 'Too much butter');
    await userEvent.click(screen.getByRole('button', { name: 'Say no' }));
    expect(mockPost.mock.calls[0][1].body).toEqual({ action: 'acknowledged', verdict: 'rejected', note: 'Too much butter' });
  });

  it('opens the ordinary page when the step needs more than yes or no', async () => {
    mockRoutes = [{ id: 5, steps: [{ id: 6, decision: true, kind: 'sign', inputs: [] }] }];
    render(<EasyAnswer />);
    await waitFor(() => expect(mockReplace).toHaveBeenCalledWith('/admin/document-library/12?tab=routing'));
    expect(screen.queryByRole('button', { name: 'Yes, approve' })).toBeNull();
  });
});

it('says so when what was opened is no longer waiting', async () => {
  mockSearch = 'answer=proposal:9';
  render(<EasyAnswer />);
  expect(await screen.findByRole('heading', { name: 'This is not waiting for you any more.' })).toBeInTheDocument();
});

it('offers Try again and No, never Yes, when the change could not be shown (WHIT-1641)', async () => {
  mockSearch = 'answer=proposal%3A31';
  mockWaiting = waits({ ...proposalRow, proposal: { ...suggestion, previewFailed: true } });
  mockPost.mockResolvedValue({ response: { ok: true, status: 200 }, data: { data: { ...suggestion, previewFailed: true } } });
  render(<EasyAnswer />);

  expect(await screen.findByText('Whity couldn’t show what this changes.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Yes, do it' })).toBeNull();
  expect(screen.getByRole('button', { name: 'No, don’t do it' })).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByText('Whity still couldn’t show it. Decline it, or try again later.')).toBeInTheDocument();
});
