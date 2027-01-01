/**
 * WHIT-419 — ⌘K across the app (register 2.1c; owner decision D2).
 *
 *  - Ctrl K (or ⌘K) opens it, and the top bar's field does too.
 *  - Pages are the caller's own navigation, so nothing they can't open shows.
 *  - Records come from GET /api/search and are not filtered out again here.
 *  - The agent row reads "Connect an agent", and only for people who may open
 *    AI principals.
 */

import React from 'react';
import { act, render, screen, fireEvent, waitFor, within } from '@testing-library/react';

const push = jest.fn();
jest.mock('@/components/problem-reports/report-problem', () => ({ ReportInBar: () => null, ReportInEditor: () => null, ReportOffer: () => null }));
jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard', useRouter: () => ({ push }) }));

let mockNav: { id: string; href: string; label: string; icon?: string; group?: string }[] = [];
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: mockNav, refresh: jest.fn(async () => undefined) }) }));
const setPreference = jest.fn();
jest.mock('@/lib/theme-mode-context', () => ({
  useThemeMode: () => ({ resolved: 'light', preference: 'light', setPreference, toggle: jest.fn() }),
}));
const setLanguage = jest.fn();
jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'en',
  useTranslation: () => (_key: string, fallback: string, vars?: Record<string, string | number>) =>
    vars ? fallback.replace(/\{(\w+)\}/g, (_m, k: string) => String(vars[k])) : fallback,
  useCurrentLanguage: () => ({
    currentLanguage: 'en',
    availableLanguages: [
      { code: 'en', name: 'English', direction: 'ltr' },
      { code: 'ar', name: 'العربية', direction: 'rtl' },
    ],
    setLanguage,
  }),
}));
const switchTenant = jest.fn<Promise<void>, [number]>(async () => undefined);
/** The signed-in client: `/api/me/*` and Chat's directory, by path. */
let apiRoutes: Record<string, unknown> = {};
/** The typed client's GET, answered from `apiRoutes` by path and query. */
const apiMock = jest.fn(async (path: string, init?: { params?: { query?: Record<string, string | number> } }) => {
  const query = init?.params?.query;
  const url = query ? `${path}?${new URLSearchParams(Object.entries(query).map(([k, v]) => [k, String(v)]))}` : path;
  const body = apiRoutes[url];
  return body === undefined ? { data: undefined, error: {}, response: { status: 404 } } : { data: body, response: { status: 200 } };
});
// Search goes over the wire (asserted on `fetch` below); the palette's own data
// hook answers from `apiRoutes`.
jest.mock('@/lib/api/client', () => {
  const wire = jest.requireActual('./helpers/fetch-like-api').fetchLikeClient();
  return {
    api: {
      GET: (...args: Parameters<typeof apiMock>) =>
        args[0] === '/api/v1/search' ? wire.api.GET(...args) : apiMock(...args),
    },
  };
});
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({
    user: { id: 1, tenant_id: 1 },
    memberships: [
      { tenant_id: 1, tenant_name: 'Example Bakery', role: 'owner' },
      { tenant_id: 2, tenant_name: 'Example Clinic', role: 'member' },
    ],
    switchTenant,
  }),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
let mockPermissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => mockPermissions.includes(p) }),
}));

let mockPluginFeatures: { id: string }[] = [];
jest.mock('@/lib/plugin-features-context', () => ({
  useOptionalPluginFeatures: () => ({ features: mockPluginFeatures }),
}));

import { AppCommandPalette } from '@/components/shell/app-command-palette';
import { FOCUS_PAGE_SEARCH_EVENT, OPEN_COMMAND_PALETTE_EVENT } from '@/components/shell/open-search';
import { createPageSearchStore, PageSearchProvider } from '@whity/ui/page-search';
import { registerWebExtension, resetWebExtensionsForTests } from '@/lib/plugin-web-extensions';
import { unregisterPluginScreen } from '@/lib/plugin-ui-registry';
import { defineWebExtension } from '@whity/plugin-sdk/web';
import { TopBar } from '@/components/shell/top-bar';
import { clearNewIntent, useNewIntent, type NewIntent } from '@/lib/commands/new-intent';

const fetchMock = jest.fn();

beforeEach(() => {
  push.mockReset();
  setPreference.mockReset();
  setLanguage.mockReset();
  switchTenant.mockClear();
  addToast.mockClear();
  clearNewIntent();
  apiMock.mockClear();
  apiRoutes = {};
  window.localStorage.clear();
  mockPermissions = ['tasks:write', 'users:write'];
  fetchMock.mockReset();
  global.fetch = fetchMock as unknown as typeof fetch;
  mockNav = [
    { id: 'users', href: '/admin/users', label: 'Users', icon: 'users' },
    { id: 'ai-principals', href: '/admin/ai-principals', label: 'AI Principals', icon: 'robot' },
  ];
});

describe('on a phone', () => {
  const original = window.matchMedia;
  beforeEach(() => {
    window.matchMedia = ((query: string) => ({ matches: query.includes('639.98'), addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia;
  });
  afterEach(() => {
    window.matchMedia = original;
  });
  const openIt = (detail?: unknown) => act(() => void window.dispatchEvent(new CustomEvent(OPEN_COMMAND_PALETTE_EVENT, { detail })));

  it('closes with back, and stays on the page', async () => {
    render(<AppCommandPalette />);
    openIt();
    expect(window.history.state?.whitySearch).toBe(true);
    act(() => window.history.back());
    await waitFor(() => expect(screen.queryByTestId('command-palette')).toBeNull());
    expect(window.history.state?.whitySearch).toBeUndefined();
    expect(push).not.toHaveBeenCalled();
  });

  it('opens a result only once its own entry is gone, so back from it is this page', async () => {
    render(<AppCommandPalette />);
    openIt();
    push.mockImplementation(() => expect(window.history.state?.whitySearch).toBeUndefined());
    fireEvent.click(screen.getByTestId('command-item-page-users'));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/admin/users'));
    expect(push).toHaveBeenCalledTimes(1);
  });

  it('starts with the page’s words and takes them back to its field', async () => {
    const onWords = jest.fn();
    const focused = jest.fn();
    window.addEventListener(FOCUS_PAGE_SEARCH_EVENT, focused);
    const store = createPageSearchStore('1:1');
    store.set('list', { words: 'north', onWords });
    render(<PageSearchProvider value={{ store, labels: {} as never, onEverywhere: () => {} }}><AppCommandPalette /></PageSearchProvider>);
    // Without words it is the page's own search that opens.
    openIt();
    expect(focused).toHaveBeenCalledTimes(1);
    expect(screen.queryByTestId('command-palette')).toBeNull();
    openIt({ words: 'north' });
    expect(screen.getByRole('combobox')).toHaveValue('north');
    fireEvent.click(screen.getByRole('button', { name: 'This page' }));
    expect(onWords).toHaveBeenCalledWith('north', true);
    expect(focused).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(window.history.state?.whitySearch).toBeUndefined());
    expect(screen.queryByTestId('command-palette')).toBeNull();
    // A command typed in the page's field goes back there without its slash.
    openIt({ words: '/', fromPage: true });
    // Commands aren't about this page, nor about everywhere: no choice.
    expect(screen.queryByRole('button', { name: 'This page' })).toBeNull();
    fireEvent.change(screen.getByRole('combobox'), { target: { value: '' } });
    expect(onWords).toHaveBeenLastCalledWith('', true);
    expect(screen.queryByTestId('command-palette')).toBeNull();
    window.removeEventListener(FOCUS_PAGE_SEARCH_EVENT, focused);
  });
});

describe('plugin web extension actions', () => {
  beforeAll(() => {
    registerWebExtension(
      defineWebExtension({
        plugin: 'Learnco',
        screens: { 'learnco-exams': () => null },
        actions: [
          {
            id: 'new-exam',
            feature: 'learnco-exams',
            label: { en: 'New exam', ar: 'امتحان جديد' },
            to: 'new',
            permission: 'learnco_exams:write',
            icon: 'file-plus',
          },
        ],
      })
    );
  });
  afterAll(() => {
    unregisterPluginScreen('learnco-exams');
    resetWebExtensionsForTests();
  });
  afterEach(() => {
    mockPluginFeatures = [];
  });

  it('lists an action for someone with its feature and permission, and opens its page', () => {
    mockPluginFeatures = [{ id: 'learnco-exams' }];
    mockPermissions = ['learnco_exams:write'];
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    fireEvent.click(screen.getByText('New exam'));
    expect(push).toHaveBeenCalledWith('/admin/x/learnco-exams/new');
  });

  it('hides it without the feature, or without the permission', () => {
    mockPluginFeatures = [];
    mockPermissions = ['learnco_exams:write'];
    const { unmount } = render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    expect(screen.queryByText('New exam')).not.toBeInTheDocument();
    unmount();

    mockPluginFeatures = [{ id: 'learnco-exams' }];
    mockPermissions = [];
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    expect(screen.queryByText('New exam')).not.toBeInTheDocument();
  });
});

describe('AppCommandPalette', () => {
  it('opens on Ctrl K with pages, actions and the Connect an agent row', () => {
    render(<AppCommandPalette />);
    expect(screen.queryByTestId('command-palette')).not.toBeInTheDocument();
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    expect(screen.getByTestId('command-palette')).toBeInTheDocument();
    expect(screen.getByText('Users')).toBeInTheDocument();
    expect(screen.getByText('Switch to dark mode')).toBeInTheDocument();
    fireEvent.click(screen.getByText('Connect an agent'));
    expect(push).toHaveBeenCalledWith('/admin/ai-principals');
  });

  it('has no agent row for someone who may not open AI principals', () => {
    mockNav = [{ id: 'users', href: '/admin/users', label: 'Users' }];
    render(<AppCommandPalette />);
    act(() => {
      window.dispatchEvent(new Event(OPEN_COMMAND_PALETTE_EVENT));
    });
    expect(screen.queryByText('Connect an agent')).not.toBeInTheDocument();
  });

  it('shows records from search, labelled by type', async () => {
    jest.useFakeTimers();
    fetchMock.mockResolvedValue({
      ok: true,
      json: async () => ({
        data: [
          {
            type: 'document',
            label: { en: 'Documents', ar: 'المستندات' },
            results: [{ type: 'document', id: '42', title: 'INV-1042 Example Clinic', subtitle: 'overdue', url: '/admin/document-library/42' }],
          },
        ],
      }),
    });
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', metaKey: true });
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'inv' } });
    await act(async () => {
      jest.advanceTimersByTime(250);
    });
    jest.useRealTimers();
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/search?q=inv&limit=5', expect.anything());
    const record = await screen.findByText('INV-1042 Example Clinic');
    expect(screen.getByText('Best match · Documents')).toBeInTheDocument();
    expect(screen.getByText('overdue')).toBeInTheDocument();
    fireEvent.click(record);
    await waitFor(() => expect(push).toHaveBeenCalledWith('/admin/document-library/42'));
  });

  it('puts the best first whatever its kind, says why, and narrows it down with a press', async () => {
    const hit = (type: string, id: string, title: string, rank: number, why: unknown[] = [], words: string[] = []) => ({ type, id, title, subtitle: null, url: `/${id}`, rank, at: null, why, words });
    const invoices = { type: 'invoice', label: { en: 'Invoices', ar: 'الفواتير' }, results: [hit('invoice', '1', 'INV-7 · Northwind', 1, [{ reason: 'close', word: 'northwind' }], ['northwind']), hit('invoice', '2', 'INV-8 · Orbit', 3)] };
    const tasks = { type: 'item', label: { en: 'Items', ar: 'الأصناف' }, results: [hit('item', '3', 'Butter', 2)] };
    const later = { ...invoices, results: [invoices.results[1], hit('invoice', '9', 'INV-9 · Orbit', 2)] };
    fetchMock.mockImplementation(async (url: string) => ({ ok: true, json: async () => (url.includes('types=invoice') ? { data: [later], times: [] } : { data: [invoices, tasks], times: ['last_month'] }) }));
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', metaKey: true });
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'nortwind' } });
    const names = () => screen.getAllByTestId(/^command-item-record-/).map((row) => row.getAttribute('data-testid')?.replace('command-item-record-', ''));
    await waitFor(() => expect(names()).toEqual(['invoice-1', 'item-3', 'invoice-2']));
    expect(screen.getByText('Best match · Invoices')).toBeInTheDocument();
    expect(screen.getByText('Why: close to “\u2068northwind\u2069”')).toBeInTheDocument();
    expect(screen.getByText('Northwind').tagName).toBe('MARK');

    const only = screen.getByRole('button', { name: 'Only: Invoices 2' });
    fireEvent.click(only);
    await waitFor(() => expect(names()).toEqual(['invoice-9', 'invoice-2']));
    expect(fetchMock).toHaveBeenLastCalledWith('/api/v1/search?q=nortwind&limit=20&types=invoice', expect.anything());
    expect(only).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(screen.getByRole('button', { name: 'Only: Last month' }));
    await waitFor(() => expect(fetchMock).toHaveBeenLastCalledWith('/api/v1/search?q=nortwind&limit=20&types=invoice&time=last_month', expect.anything()));
    // Enter on a button is that button, not the first result.
    fireEvent.keyDown(only, { key: 'Enter' });
    expect(push).not.toHaveBeenCalled();
    // Other words are another search.
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'orbit' } });
    await waitFor(() => expect(fetchMock).toHaveBeenLastCalledWith('/api/v1/search?q=orbit&limit=5', expect.anything()));
  });

  it('says that nothing is close enough, with only the agent left', async () => {
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ data: [], times: [] }) });
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', metaKey: true });
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'zzzz' } });
    expect(screen.getByRole('status')).toHaveTextContent('Searching…');
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Nothing close enough. Try another word, a name or a month.'));
    expect(screen.getByText('Connect an agent')).toBeInTheDocument();
  });

  it.each([
    ['stopped early', { ok: true, json: async () => ({ data: [], incomplete: true }) }, /stopped before it looked everywhere/],
    ['was refused', { ok: false, status: 500, json: async () => ({}) }, /didn’t work just now/],
  ])('a search that %s never reads as nothing found', async (_what, answer, says) => {
    jest.useFakeTimers();
    fetchMock.mockResolvedValue(answer);
    mockNav = [];
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', metaKey: true });
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'walnut' } });
    await act(async () => {
      jest.advanceTimersByTime(250);
    });
    jest.useRealTimers();
    expect(await screen.findByText(says)).toBeInTheDocument();
    expect(screen.queryByText(/Nothing close enough/)).not.toBeInTheDocument();
    // The next words are a new search: nothing is known of it yet.
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: 'walnuts' } });
    expect(screen.queryByText(says)).not.toBeInTheDocument();
  });

  it('ends the search on its way when the person types on, and names its field to the server', async () => {
    jest.useFakeTimers();
    fetchMock.mockReset();
    fetchMock.mockImplementation(() => new Promise(() => undefined));
    const { unmount } = render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', metaKey: true });
    for (const value of ['harb', 'harbour']) {
      fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value } });
      await act(async () => {
        jest.advanceTimersByTime(250);
      });
    }
    jest.useRealTimers();
    const [first, second] = fetchMock.mock.calls.map((call) => call[1] as { signal: AbortSignal; headers: Record<string, string> });
    expect(first.signal.aborted).toBe(true);
    expect(second.signal.aborted).toBe(false);
    expect(first.headers['X-Search-Field']).toMatch(/^[a-z0-9-]{8,40}$/);
    expect(second.headers['X-Search-Field']).toBe(first.headers['X-Search-Field']);
    unmount();
    expect(second.signal.aborted).toBe(true);
  });
});

/** WHIT-1069: typing / switches to commands. */
describe('AppCommandPalette commands', () => {
  function openWith(text: string) {
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    const input = screen.getByTestId('command-palette-input');
    fireEvent.change(input, { target: { value: text } });
    return input as HTMLInputElement;
  }

  it('lists the commands this person can run after a slash, without searching', () => {
    openWith('/');
    expect(screen.getByTestId('command-palette-mode')).toHaveTextContent('Commands');
    for (const name of ['/new', '/go', '/invite', '/switch', '/theme', '/lang', '/help']) {
      expect(screen.getByText(name)).toBeInTheDocument();
    }
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('hides /invite from people who may not invite', () => {
    mockPermissions = ['tasks:write'];
    openWith('/');
    expect(screen.queryByText('/invite')).not.toBeInTheDocument();
  });

  it('offers only the kinds this person may create', () => {
    openWith('/new ');
    expect(screen.getByText('New task')).toBeInTheDocument();
    expect(screen.getByText('Invite someone')).toBeInTheDocument();
    expect(screen.queryByText('New document')).not.toBeInTheDocument();
    expect(screen.queryByText('New form')).not.toBeInTheDocument();
  });

  it('completes a command on Tab and keeps the palette open', () => {
    const input = openWith('/ne');
    fireEvent.keyDown(input, { key: 'Tab' });
    expect(input.value).toBe('/new ');
    expect(screen.getByTestId('command-palette')).toBeInTheDocument();
  });

  it('hands /new task with its title to the tasks screen', () => {
    const seen: NewIntent[] = [];
    function TasksScreenStub() {
      useNewIntent('task', (intent) => seen.push(intent));
      return null;
    }
    const input = openWith('/new task Order flour');
    expect(screen.getByText('New task: Order flour')).toBeInTheDocument();
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(push).toHaveBeenCalledWith('/tasks');
    expect(screen.queryByTestId('command-palette')).not.toBeInTheDocument();
    render(<TasksScreenStub />);
    expect(seen).toEqual([{ kind: 'task', text: 'Order flour' }]);
  });

  it('opens the invite form filled in, never sending', () => {
    const input = openWith('/invite amro@example.com');
    expect(screen.getByText('Invite amro@example.com')).toBeInTheDocument();
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(push).toHaveBeenCalledWith('/admin/users');
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('answers to Arabic names', () => {
    openWith('/جديد مهمه');
    expect(screen.getByText('New task')).toBeInTheDocument();
  });

  it('enters command mode from the slash key on the Arabic layout', () => {
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    const input = screen.getByTestId('command-palette-input') as HTMLInputElement;
    fireEvent.keyDown(input, { key: 'ظ', code: 'Slash' });
    expect(input.value).toBe('/');
    expect(screen.getByTestId('command-palette-mode')).toBeInTheDocument();
  });

  it('sets the theme and the language', () => {
    let input = openWith('/theme dark');
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(setPreference).toHaveBeenCalledWith('dark');

    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    input = screen.getByTestId('command-palette-input') as HTMLInputElement;
    fireEvent.change(input, { target: { value: '/lang arabic' } });
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(setLanguage).toHaveBeenCalledWith('ar');
  });

  it('switches to another workspace, not the current one', async () => {
    openWith('/switch ');
    expect(screen.queryByText('Example Bakery')).not.toBeInTheDocument();
    fireEvent.click(screen.getByText('Example Clinic'));
    await waitFor(() => expect(switchTenant).toHaveBeenCalledWith(2));
  });

  it('a refused switch says why in plain words, never silently (2026-11-22)', async () => {
    const { WorkspaceSwitchRefused } = jest.requireActual('@/lib/workspace-switch');
    switchTenant.mockRejectedValueOnce(new WorkspaceSwitchRefused(403, 'Access to the requested tenant is forbidden'));
    openWith('/switch ');
    fireEvent.click(screen.getByText('Example Clinic'));
    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(
        'You’re no longer a member of that workspace. Ask one of its owners to add you again.',
        'error',
      ),
    );
  });

  it('goes to a screen from the caller’s own navigation', () => {
    const input = openWith('/go use');
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(push).toHaveBeenCalledWith('/admin/users');
  });

  it('goes to the notifications settings by name (WHIT-1078, now through the settings index)', () => {
    const input = openWith('/go notif');
    fireEvent.keyDown(input, { key: 'Enter' });
    expect(push).toHaveBeenCalledWith('/settings/notifications');
  });

  it('says so when no command matches', () => {
    openWith('/nothing ');
    expect(screen.getByTestId('command-palette-empty')).toHaveTextContent('No command matches');
  });

  it('finds a command by its word without the slash', () => {
    openWith('invite');
    fireEvent.click(screen.getByText('/invite'));
    expect((screen.getByTestId('command-palette-input') as HTMLInputElement).value).toBe('/invite ');
  });

  it('reads out how many rows there are', () => {
    openWith('/');
    expect(screen.getByTestId('command-palette-count')).toHaveTextContent('9 commands');
  });
});

/** WHIT-1070: recent items, /approve (opens, never decides) and /ask. */
describe('AppCommandPalette recent, approve and ask', () => {
  const press = (key: string) => fireEvent.keyDown(screen.getByTestId('command-palette-input'), { key });
  const type = (value: string) => fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value } });
  const openPalette = () => fireEvent.keyDown(window, { key: 'k', ctrlKey: true });

  it('leads the empty box with what was opened and run lately, without the words typed', () => {
    render(<AppCommandPalette />);
    openPalette();
    expect(screen.queryByText('Recent')).not.toBeInTheDocument();

    type('/go users');
    press('Enter');
    openPalette();
    type('/new task Order flour for Example Bakery');
    press('Enter');

    openPalette();
    expect(screen.getByText('Recent')).toBeInTheDocument();
    expect(screen.getByTestId('command-item-recent-page-users')).toHaveTextContent('Users');
    expect(screen.getByTestId('command-item-recent-command-/new task')).toBeInTheDocument();
    expect(window.localStorage.getItem('whity:palette-recent:1:1')).not.toContain('Order flour');

    fireEvent.click(screen.getByTestId('command-item-recent-command-/new task'));
    expect((screen.getByTestId('command-palette-input') as HTMLInputElement).value).toBe('/new task ');
  });

  it('adds the server’s recent documents for someone who may read them', async () => {
    mockPermissions = ['documents:read'];
    apiRoutes['/api/v1/me/recent-documents'] = { data: [{ kind: 'document', id: 42, title: 'INV-1042 Example Clinic' }] };
    render(<AppCommandPalette />);
    openPalette();
    fireEvent.click(await screen.findByText('INV-1042 Example Clinic'));
    expect(push).toHaveBeenCalledWith('/admin/document-library/42');
  });

  it('lists what is waiting under /approve and only opens it', async () => {
    mockNav = [...mockNav, { id: 'approvals', href: '/admin/approvals', label: 'Approvals' }];
    apiRoutes['/api/v1/me/waiting?order=chosen&limit=20'] = {
      data: [
        {
          key: 'proposal:7',
          kind: 'proposal',
          at: '2026-11-14 09:00:00',
          proposal: { id: 7, summary: 'Send INV-1042 to Example Clinic', agent: { name: 'Finance clerk', nameAr: 'كاتب المالية' } },
        },
      ],
      counts: { inbox: 0, proposals: 1, total: 1 },
      unavailable: [],
    };
    render(<AppCommandPalette />);
    openPalette();
    type('/approve ');
    const row = await screen.findByText('Send INV-1042 to Example Clinic');
    expect(screen.getByText('Finance clerk')).toBeInTheDocument();
    fireEvent.click(row);
    expect(push).toHaveBeenCalledWith('/admin/approvals');
    expect(apiMock.mock.calls.map(([url]) => url)).not.toContainEqual(expect.stringContaining('/approve'));
  });

  it('says so when nothing is waiting', async () => {
    apiRoutes['/api/v1/me/waiting?order=chosen&limit=20'] = { data: [], counts: { inbox: 0, proposals: 0, total: 0 }, unavailable: [] };
    render(<AppCommandPalette />);
    openPalette();
    type('/approve');
    type('/approve ');
    expect(await screen.findByText('Nothing is waiting for you')).toBeInTheDocument();
  });

  it('hands /ask to the chat with the chosen agent, unsent', async () => {
    mockNav = [...mockNav, { id: 'chat', href: '/chat', label: 'Chat' }];
    apiRoutes['/api/v1/chat/directory?q='] = {
      data: { people: [], agents: [{ type: 'agent', id: 3, name: 'Finance clerk', name_ar: 'كاتب المالية', role: 'Invoices', role_ar: 'الفواتير' }] },
    };
    const seen: NewIntent[] = [];
    function ChatScreenStub() {
      useNewIntent('ask', (intent) => seen.push(intent));
      return null;
    }
    render(<AppCommandPalette />);
    openPalette();
    type('/ask draft the reminder for INV-1042');
    fireEvent.click(await screen.findByText('Ask Finance clerk: draft the reminder for INV-1042'));
    expect(push).toHaveBeenCalledWith('/chat');
    render(<ChatScreenStub />);
    expect(seen).toEqual([{ kind: 'ask', text: 'draft the reminder for INV-1042', target: 3 }]);
  });

  it('turns the last row into Ask an agent once there is an agent to ask', async () => {
    mockNav = [...mockNav, { id: 'chat', href: '/chat', label: 'Chat' }];
    apiRoutes['/api/v1/chat/directory?q='] = {
      data: { people: [], agents: [{ type: 'agent', id: 3, name: 'Finance clerk', name_ar: '', role: '', role_ar: '' }] },
    };
    render(<AppCommandPalette />);
    openPalette();
    type('overdue invoices');
    fireEvent.click(await screen.findByText('Ask an agent: overdue invoices'));
    expect((screen.getByTestId('command-palette-input') as HTMLInputElement).value).toBe('/ask overdue invoices');
    expect(screen.queryByText('Connect an agent')).not.toBeInTheDocument();
  });
});

describe('TopBar', () => {
  it('opens the palette from its search field', () => {
    render(
      <>
        <TopBar />
        <AppCommandPalette />
      </>,
    );
    fireEvent.click(screen.getByTestId('top-bar-search'));
    expect(screen.getByTestId('command-palette')).toBeInTheDocument();
  });
});

describe('AppCommandPalette: every setting by name (WHIT-1084)', () => {
  function type(text: string) {
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    fireEvent.change(screen.getByTestId('command-palette-input'), { target: { value: text } });
  }

  it('finds Notifications from an Arabic word on an English screen, with where it applies', () => {
    type('إشعارات');
    const row = screen.getByText('Notifications', { selector: '[data-testid="command-palette"] *' });
    expect(row.closest('[role="option"]')?.textContent).toContain('Example Bakery');
    fireEvent.click(row);
    expect(push).toHaveBeenCalledWith('/settings/notifications');
  });

  it('finds a thing on a page, not only the page: text size opens Language and display', () => {
    type('text size');
    fireEvent.click(screen.getByText('Text size'));
    expect(push).toHaveBeenCalledWith('/settings/display');
  });

  it('folds Arabic letter forms, so a hamza typed differently still matches', () => {
    type('اشعارات');
    expect(screen.getByText('Notifications', { selector: '[data-testid="command-palette"] *' })).toBeInTheDocument();
  });

  it('shows the Settings area as one place in Go to, not its pages one by one', () => {
    mockNav = [
      { id: 'users', href: '/admin/users', label: 'Users' },
      { id: 'website-settings', href: '/admin/settings', label: 'Workspace settings', group: 'settings' },
      { id: 'tags', href: '/admin/tags', label: 'Tags' },
    ];
    render(<AppCommandPalette />);
    fireEvent.keyDown(window, { key: 'k', ctrlKey: true });
    const palette = screen.getByTestId('command-palette');
    expect(within(palette).getByText('Settings')).toBeInTheDocument();
    expect(within(palette).queryByText('Workspace settings')).toBeNull();
    expect(within(palette).queryByText('Tags')).toBeNull();
  });
});
