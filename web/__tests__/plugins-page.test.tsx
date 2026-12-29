/**
 * WC-221: plugins console — per-action RBAC gating, the Upload dialog, version
 * badges, and the optimistic sidenav update.
 *
 * The page is gated at the page level on `plugins:read` (Access Denied without
 * it). Each ACTION is then gated through <PermissionButton>:
 *   - Reload          plugins:reload   (non-destructive: disabled + tooltip)
 *   - Enable/Disable  plugins:enable / plugins:disable, chosen by status
 *   - Re-enable       plugins:enable   (non-destructive)
 *   - Uninstall       plugins:uninstall (DESTRUCTIVE: hidden when unpermitted)
 *   - Upload          plugins:upload   (non-destructive)
 *
 * The Upload dialog POSTs multipart to /api/v1/plugins/upload and refetches the
 * list on success; disabling a plugin optimistically removes its sidebar links
 * and refreshes the nav.
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PluginsPage from '@/app/(protected)/admin/plugins/page';
import { useCapabilities } from '@/hooks/useCapabilities';
import { api } from '@/lib/api/client';
import { uploadPluginPackage } from '@/lib/api/plugin-upload';
import { useNavigation } from '@/lib/navigation-context';
import { usePluginFeatures } from '@/lib/plugin-features-context';
import { useToast } from '@/lib/toast-context';

jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: jest.fn(),
}));
jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn(), POST: jest.fn() },
}));
jest.mock('@/lib/api/plugin-upload', () => ({
  uploadPluginPackage: jest.fn(),
}));
jest.mock('@/lib/navigation-context', () => ({
  useNavigation: jest.fn(),
}));
jest.mock('@/lib/plugin-features-context', () => ({
  usePluginFeatures: jest.fn(),
}));
jest.mock('@/lib/toast-context', () => ({
  useToast: jest.fn(),
}));
const mockRouterPush = jest.fn();
jest.mock('next/navigation', () => ({
  usePathname: () => '/admin/plugins',
  useRouter: () => ({ push: mockRouterPush }),
}));

const mockUseCapabilities = useCapabilities as jest.MockedFunction<
  typeof useCapabilities
>;
const mockUseNavigation = useNavigation as jest.MockedFunction<
  typeof useNavigation
>;
const mockUsePluginFeatures = usePluginFeatures as jest.MockedFunction<
  typeof usePluginFeatures
>;
const mockUseToast = useToast as jest.MockedFunction<typeof useToast>;
const mockUpload = uploadPluginPackage as jest.MockedFunction<
  typeof uploadPluginPackage
>;
const mockApiGet = api.GET as unknown as jest.Mock;
const mockApiPost = api.POST as unknown as jest.Mock;

const addToast = jest.fn();
const refresh = jest.fn(() => Promise.resolve());
const removeItemsByHref = jest.fn();

interface PluginRow {
  id: string;
  name: string;
  enabled: boolean;
  file: string | null;
  status?: string;
  version?: string;
  routes_count?: number;
  permissions_count?: number;
  install?: {
    update_waiting: { version: string; new_permissions: string[]; new_domains: string[] } | null;
  };
}

const ACTIVE_PLUGIN: PluginRow = {
  id: 'hello-world',
  name: 'HelloWorld',
  enabled: true,
  file: 'HelloWorld/Plugin.php',
  status: 'active',
  version: '1.2.0',
  routes_count: 2,
  permissions_count: 1,
};

const DISABLED_PLUGIN: PluginRow = {
  id: 'beta-thing',
  name: 'BetaThing',
  enabled: false,
  file: 'BetaThing.php',
  status: 'disabled',
  version: '0.3.0-beta',
};

/** A jest mock that resolves the typed-client `{ data }` plugin-list shape. */
function mockPluginList(
  plugins: PluginRow[],
  canOperate = true,
  removed: unknown[] = [],
  workspaceCode: unknown[] = [],
  addonPlans: unknown[] = [],
): void {
  mockApiGet.mockImplementation((path: string) => {
    if (path === '/api/v1/plugins') {
      return Promise.resolve({ data: { data: plugins, meta: { can_operate: canOperate } } });
    }
    if (path === '/api/v1/plugins/removed') {
      return Promise.resolve({ data: { data: removed } });
    }
    if (path === '/api/v1/workspace/code-plugins') {
      return Promise.resolve({ data: { data: workspaceCode } });
    }
    if (path === '/api/v1/billing/plans') {
      return Promise.resolve({ data: { data: addonPlans }, response: { ok: true } });
    }
    return Promise.resolve({ data: { data: [] } });
  });
}

function setCapabilities(perms: string[]): void {
  const has = (slug: string) => perms.includes(slug);
  mockUseCapabilities.mockReturnValue({
    permissions: perms,
    loading: false,
    has,
    hasAny: (slugs: readonly string[]) => slugs.some(has),
    hasAll: (slugs: readonly string[]) => slugs.every(has),
    hasPermission: has,
  });
}

/** Opens a row's menu and returns the menu element. */
async function openRowMenu(user: ReturnType<typeof userEvent.setup>, name: string) {
  await user.click(screen.getByRole('button', { name: `More actions for ${name}` }));
  return screen.findByRole('menu');
}

beforeEach(() => {
  jest.clearAllMocks();
  mockUseToast.mockReturnValue({
    toasts: [],
    addToast,
    removeToast: jest.fn(),
  });
  mockUseNavigation.mockReturnValue({
    items: [],
    isLoading: false,
    refresh,
    removeItemsByHref,
  });
  mockUsePluginFeatures.mockReturnValue({ features: [], dropped: [], isLoading: false });
  mockApiPost.mockResolvedValue({ data: {}, error: undefined });
});

describe('PluginsPage RBAC page gate', () => {
  it('shows Access Denied when the caller lacks plugins:read', () => {
    setCapabilities([]);
    mockPluginList([]);

    render(<PluginsPage />);

    expect(screen.getByText('You don’t have access to plugins')).toBeInTheDocument();
  });
});

describe('PluginsPage per-action gating (plugins:read only)', () => {
  beforeEach(() => {
    setCapabilities(['plugins:read']);
    mockPluginList([ACTIVE_PLUGIN]);
  });

  it('renders the list once read access resolves', async () => {
    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
  });

  it('shows no operator menu to someone without plugins:upload or plugins:reload', async () => {
    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    expect(screen.queryByRole('button', { name: 'Operator tools' })).not.toBeInTheDocument();
  });

  it('HIDES Turn off when the caller lacks plugins:disable', async () => {
    const user = userEvent.setup();
    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    const menu = await openRowMenu(user, 'HelloWorld');
    expect(within(menu).getByRole('menuitem', { name: 'Details' })).toBeInTheDocument();
    expect(within(menu).queryByRole('menuitem', { name: 'Turn off' })).not.toBeInTheDocument();
  });

  it('HIDES the destructive Uninstall item for a read-only caller', async () => {
    const user = userEvent.setup();
    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    const menu = await openRowMenu(user, 'HelloWorld');
    expect(within(menu).queryByRole('menuitem', { name: 'Uninstall' })).not.toBeInTheDocument();
  });
});

describe('PluginsPage per-action gating (matching perms)', () => {
  it('shows Upload plugin and Reload plugins in the operator menu', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:reload', 'plugins:upload', 'plugins:disable']);
    mockPluginList([ACTIVE_PLUGIN]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    await user.click(screen.getByRole('button', { name: 'Operator tools' }));
    const menu = await screen.findByRole('menu');
    expect(within(menu).getByRole('menuitem', { name: /Upload plugin/i })).toBeInTheDocument();
    expect(within(menu).getByRole('menuitem', { name: /Reload plugins/i })).toBeInTheDocument();
  });

  it('says why a plugin was refused, and offers no second try (WHIT-1526)', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:enable', 'plugins:disable']);
    // What the API answers for a plugin the loader refused: it never loaded, so
    // `status` is only "the file is there" and `state` carries the failure.
    const refused = {
      ...ACTIVE_PLUGIN,
      status: 'enabled',
      state: 'failed',
      consecutive_errors: 0,
      last_error: { type: 'quarantine', message: "requires plugin SDK '^1.300', but the host provides 1.192.0", trace: '' },
    };
    mockPluginList([refused]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    expect(screen.getByText('Failed')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /More actions for HelloWorld/ }));
    expect(screen.queryByRole('menuitem', { name: 'Turn on' })).not.toBeInTheDocument();
    expect(screen.queryByRole('menuitem', { name: 'Try again' })).not.toBeInTheDocument();
    await user.click(await screen.findByRole('menuitem', { name: 'Details' }));

    expect((await screen.findAllByText(/requires plugin SDK/))[0]).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Try again' })).not.toBeInTheDocument();
  });

  it('offers Turn on for a turned-off plugin only with plugins:enable', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:disable']);
    mockPluginList([DISABLED_PLUGIN]);

    render(<PluginsPage />);
    await screen.findByText('BetaThing');

    const menu = await openRowMenu(user, 'BetaThing');
    expect(within(menu).queryByRole('menuitem', { name: 'Turn on' })).not.toBeInTheDocument();
  });

  it.each([
    [{ workspaces: 0, all: true }, 'No workspace uses it. It turns off now'],
    [{ workspaces: 1, all: true }, '1 workspace uses it. Its admins get a notice in their Inbox. It turns off now'],
    [{ workspaces: 4, all: false }, '4 workspaces use it. Their admins get a notice in their Inbox. It turns off now'],
    [{ workspaces: 4, all: true }, 'It is on for all 4 workspaces. Their admins get a notice in their Inbox. It turns off now'],
  ])('Uninstall says who uses it: %j', async (usedBy, words) => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:uninstall']);
    mockPluginList([{ ...ACTIVE_PLUGIN, used_by: usedBy }]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Uninstall' }));

    expect(await screen.findByRole('alertdialog')).toHaveTextContent(words);
  });

  it('Uninstall asks first, naming what happens, then posts', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:uninstall']);
    mockPluginList([ACTIVE_PLUGIN]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Uninstall' }));
    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText('Uninstall HelloWorld?')).toBeInTheDocument();
    expect(mockApiPost).not.toHaveBeenCalled();

    await user.click(within(dialog).getByRole('button', { name: 'Uninstall plugin' }));
    await waitFor(() =>
      expect(mockApiPost).toHaveBeenCalledWith(
        '/api/v1/plugins/{id}/uninstall',
        expect.objectContaining({ params: { path: { id: 'hello-world' } } })
      )
    );
  });
});

describe('PluginsPage version badges', () => {
  it('renders a Stable badge for a 1.x plugin and Beta for a 0.x-beta plugin', async () => {
    setCapabilities(['plugins:read']);
    mockPluginList([ACTIVE_PLUGIN, DISABLED_PLUGIN]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    expect(screen.getByText('Stable')).toBeInTheDocument();
    expect(screen.getByText('Beta')).toBeInTheDocument();
  });
});

describe('PluginsPage upload dialog', () => {
  it('uploads multipart and refetches the list on success', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:upload']);
    mockPluginList([ACTIVE_PLUGIN]);
    mockUpload.mockResolvedValue({ data: { data: DISABLED_PLUGIN } });

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    const listCalls = () => mockApiGet.mock.calls.filter(([path]) => path === '/api/v1/plugins').length;
    expect(listCalls()).toBe(1);

    await user.click(screen.getByRole('button', { name: 'Operator tools' }));
    await user.click(await screen.findByRole('menuitem', { name: /Upload plugin/i }));

    const dialog = await screen.findByRole('dialog');
    const file = new File(['<?php'], 'demo.php', { type: 'text/x-php' });
    const input = dialog.querySelector(
      'input[type="file"]'
    ) as HTMLInputElement;
    expect(input).toBeTruthy();
    expect(input).toHaveAttribute('accept', '.zip,.php');
    await user.upload(input, file);

    await user.click(
      within(dialog).getByRole('button', { name: /^Upload$/i })
    );

    await waitFor(() => expect(mockUpload).toHaveBeenCalledTimes(1));
    expect(mockUpload).toHaveBeenCalledWith(file);
    // Success refetches the plugin list (the staged plugin lands disabled).
    await waitFor(() => expect(listCalls()).toBe(2));
  });

  it('rejects an oversized file before uploading', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:upload']);
    mockPluginList([ACTIVE_PLUGIN]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    await user.click(screen.getByRole('button', { name: 'Operator tools' }));
    await user.click(await screen.findByRole('menuitem', { name: /Upload plugin/i }));
    const dialog = await screen.findByRole('dialog');

    // 33 MiB > the 32 MiB cap.
    const huge = new File(['x'], 'huge.zip', { type: 'application/zip' });
    Object.defineProperty(huge, 'size', { value: 33 * 1024 * 1024 });
    const input = dialog.querySelector(
      'input[type="file"]'
    ) as HTMLInputElement;
    await user.upload(input, huge);
    await user.click(
      within(dialog).getByRole('button', { name: /^Upload$/i })
    );

    expect(mockUpload).not.toHaveBeenCalled();
    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(
        expect.stringMatching(/too large|32/i),
        'error'
      )
    );
  });
});

describe('PluginsPage optimistic sidenav on disable', () => {
  it('optimistically removes the plugin nav links and refreshes the sidebar', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:disable']);
    mockPluginList([ACTIVE_PLUGIN]);
    // The active plugin contributes one feature -> /admin/x/hello-greetings.
    mockUsePluginFeatures.mockReturnValue({
      features: [
        {
          id: 'hello-greetings',
          plugin: 'HelloWorld',
          label: 'Greetings',
          icon: null,
          group: 'plugins',
          order: 10,
          screen: 'crud',
          resource: { basePath: '/api/v1/hello/greetings', titleField: 'message' },
          action: null,
          embed: null,
          requiredPermission: 'hello:view',
          capabilities: { canCreate: true, canEdit: true, canDelete: true },
        },
      ],
      dropped: [],
      isLoading: false,
    });
    mockApiPost.mockResolvedValue({ data: {}, error: undefined });

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Turn off' }));
    await user.click(await screen.findByRole('button', { name: 'Turn off plugin' }));

    await waitFor(() => expect(mockApiPost).toHaveBeenCalled());
    // Optimistic removal targets the plugin's contributed nav hrefs...
    await waitFor(() =>
      expect(removeItemsByHref).toHaveBeenCalledWith([
        '/admin/x/hello-greetings',
      ])
    );
    // ...and a refresh reconciles with the server.
    await waitFor(() => expect(refresh).toHaveBeenCalled());
  });
});

/**
 * #953 — a frontend feature the host REFUSED must be visible to the
 * administrator, not merely absent from the navigation.
 *
 * The refusal rules are right and are not relaxed; what changes is that the
 * reason, which the server already had, now reaches a screen. The console is
 * already gated on `plugins:read` — the same permission the server applies
 * before it will send `dropped` at all — so no extra gate is needed here.
 */
describe('PluginsPage turning off a plugin with approved core permissions', () => {
  it('says first that they end, and does nothing until confirmed', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:disable']);
    mockPluginList([ACTIVE_PLUGIN]);
    mockApiPost.mockClear();

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Turn off' }));

    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText(/Core permissions you approved for it end now\..*approve them again/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    expect(mockApiPost).not.toHaveBeenCalled();
  });

  it('shows it when they could not be taken back', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read', 'plugins:disable']);
    mockPluginList([ACTIVE_PLUGIN]);
    mockApiPost.mockResolvedValue({ data: { data: { message: 'x', state: 'disabled', warning: 'x' } }, error: undefined });

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Turn off' }));
    await user.click(await screen.findByRole('button', { name: 'Turn off plugin' }));

    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(expect.stringMatching(/could not be taken back yet/), 'warning', 10000)
    );
  });
});

describe('PluginsPage store Verified marks (WHIT-1014)', () => {
  it('shows Verified and who reviewed it only when the server says so', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read']);
    mockPluginList([
      {
        ...ACTIVE_PLUGIN,
        trust: 'verified',
        mark: { host: 'app.whity.dev', reviewed_at: '2026-11-07T10:00:00+00:00', checked_at: '2026-11-08T07:00:00+00:00', offline: false },
      } as PluginRow,
      { ...DISABLED_PLUGIN, trust: 'unverified', mark: null } as PluginRow,
    ]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    expect(screen.getByText('Verified')).toBeInTheDocument();
    expect(screen.getByText('Not verified')).toBeInTheDocument();

    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Details' }));
    expect(await screen.findByText(/^Reviewed on app\.whity\.dev on .+; its code runs on your server\.$/)).toBeInTheDocument();
  });

  it('never shows Verified for a plugin without a mark', async () => {
    setCapabilities(['plugins:read']);
    mockPluginList([{ ...ACTIVE_PLUGIN, trust: 'unverified', mark: null } as PluginRow]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    expect(screen.queryByText('Verified')).toBeNull();
  });
});

describe('PluginsPage rejected screens (#953)', () => {
  const DROPPED = {
    plugin: 'HelloWorld',
    featureId: 'hello-blocks',
    reason:
      "data-bound block source '/api/v1/hello/things?status=open' is not a GET route this plugin registered",
  };

  function withDropped(dropped: (typeof DROPPED)[]): void {
    mockUsePluginFeatures.mockReturnValue({ features: [], dropped, isLoading: false });
  }

  it('marks the owning plugin in the list, so the hunt does not start at zero', async () => {
    setCapabilities(['plugins:read']);
    mockPluginList([ACTIVE_PLUGIN]);
    withDropped([DROPPED]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    expect(screen.getByText('1 rejected screen(s)')).toBeInTheDocument();
  });

  it('names the screen and the exact reason in the detail panel', async () => {
    const user = userEvent.setup();
    setCapabilities(['plugins:read']);
    mockPluginList([ACTIVE_PLUGIN]);
    withDropped([DROPPED]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');
    const menu = await openRowMenu(user, 'HelloWorld');
    await user.click(within(menu).getByRole('menuitem', { name: 'Details' }));

    expect(await screen.findByText('Rejected screens')).toBeInTheDocument();
    // The screen's id is a technical detail, shown only when asked for.
    expect(screen.queryByText('hello-blocks')).toBeNull();
    // Verbatim: this is the string that used to exist only in a container log.
    expect(screen.getByText(DROPPED.reason)).toBeInTheDocument();
  });

  it('says nothing at all when the plugin had nothing refused', async () => {
    setCapabilities(['plugins:read']);
    mockPluginList([ACTIVE_PLUGIN]);
    // A refusal belonging to a DIFFERENT plugin must not be attributed here.
    withDropped([{ ...DROPPED, plugin: 'SomeOtherPlugin' }]);

    render(<PluginsPage />);
    await screen.findByText('HelloWorld');

    expect(screen.queryByText(/rejected screen/i)).toBeNull();
  });

  describe('install-wide lifecycle (Q4)', () => {
    it('offers a workspace its own switch, never the operator tools (WHIT-1124)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:upload', 'plugins:reload', 'plugins:uninstall', 'plugins:enable', 'plugins:disable']);
      mockPluginList([ACTIVE_PLUGIN], false, [], [
        { name: 'HelloWorld', displayName: 'HelloWorld', version: '1.2.0', access: 'choose', canSwitch: true, enabled: false, changedAt: null, changedBy: null, reads: ['calendars', 'documents'] },
        { name: 'AlwaysThere', displayName: 'AlwaysThere', version: '2.0.0', access: 'all', canSwitch: false, enabled: true, changedAt: null, changedBy: null },
      ]);
      mockApiPost.mockResolvedValue({ data: { data: { name: 'HelloWorld', enabled: true } } });

      render(<PluginsPage />);
      await screen.findByText('HelloWorld');

      expect(screen.queryByRole('button', { name: 'Operator tools' })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'More actions for HelloWorld' })).not.toBeInTheDocument();
      // What of people's own it can read is said before it is turned on, and only for the plugin that can.
      expect(screen.getAllByText('Can read the calendars of people who switch it on for themselves.')).toHaveLength(1);
      expect(screen.getAllByText('Can read the finished documents of people who switch it on for themselves, and only those each of them may see.')).toHaveLength(1);
      expect(screen.getByText('Always on')).toBeInTheDocument();

      await user.click(screen.getByRole('switch', { name: 'Use HelloWorld in this workspace' }));
      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/workspace/code-plugins/{plugin}/enable', {
          params: { path: { plugin: 'HelloWorld' } },
        }),
      );
    });

    it('names a plugin by its display name, while the switch still acts on its id (WHIT-1198)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:enable', 'plugins:disable']);
      mockPluginList([ACTIVE_PLUGIN], false, [], [
        { name: 'Salons', displayName: 'Whity for Salons', version: '0.1.0', access: 'choose', canSwitch: true, enabled: false, changedAt: null, changedBy: null },
      ]);
      mockApiPost.mockResolvedValue({ data: { data: { name: 'Salons', enabled: true } } });

      render(<PluginsPage />);
      await screen.findByText('Whity for Salons');
      expect(screen.queryByText('Salons')).not.toBeInTheDocument();

      await user.click(screen.getByRole('switch', { name: 'Use Whity for Salons in this workspace' }));
      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/workspace/code-plugins/{plugin}/enable', {
          params: { path: { plugin: 'Salons' } },
        }),
      );
    });
  });

  describe('recently removed (S.7)', () => {
    it('lists a kept plugin and reinstalls it', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList([], true, [
        { name: 'CakeOrders', version: '1.0.0', removed_by: 'Rana', removed_at: '2026-11-01 10:00:00', purge_after: '2026-12-01 10:00:00', purge_failed: false, purge_blocked: false },
      ]);
      mockApiPost.mockResolvedValue({ data: { data: { message: 'ok' } } });

      render(<PluginsPage />);
      await screen.findByText('CakeOrders');
      expect(screen.getByText(/Removed by Rana/)).toBeInTheDocument();

      await user.click(screen.getByRole('button', { name: 'Reinstall' }));

      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/plugins/{name}/reinstall', {
          params: { path: { name: 'CakeOrders' } },
        }),
      );
    });

    it('says why a blocked plugin keeps its data (WHIT-2087)', async () => {
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList([], true, [
        { name: 'CakeOrders', version: '1.0.0', removed_by: 'Rana', removed_at: '2026-11-01 10:00:00', purge_after: '2026-12-01 10:00:00', purge_failed: true, purge_blocked: true },
      ]);

      render(<PluginsPage />);

      expect(await screen.findByText(/Whity has blocked this plugin/)).toBeInTheDocument();
      expect(screen.queryByText(/will keep trying/)).not.toBeInTheDocument();
    });

    it('offers a paid plugin a trial and Buy instead of the switch (WHIT-1127)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:enable', 'plugins:disable', 'billing:pay']);
      mockPluginList(
        [ACTIVE_PLUGIN],
        false,
        [],
        [
          {
            name: 'FrontOffice', displayName: 'FrontOffice', version: '0.8.0', access: 'choose', canSwitch: true, enabled: false, changedAt: null, changedBy: null,
            state: 'off', reason: null, graceUntil: null, trialEndsAt: null, paid: true, product: 'plugin.front-office',
            trialDays: 14, trialAvailable: true, mayTurnOn: false,
          },
        ],
        [{ plan_key: 'plugin.front-office.monthly', is_addon: true, unit_amount: 2900, currency: 'USD', billing_period: 'month' }],
      );
      mockApiPost.mockResolvedValue({ data: { data: { name: 'FrontOffice', enabled: true, trialEndsAt: '2026-11-30 10:00:00' } } });

      render(<PluginsPage />);
      await screen.findByText('FrontOffice');

      expect(screen.queryByRole('switch', { name: 'Use FrontOffice in this workspace' })).not.toBeInTheDocument();
      expect(await screen.findByRole('button', { name: 'Buy' })).toBeInTheDocument();
      expect(screen.getByText(/For this workspace: .*a month/)).toBeInTheDocument();
      // WHIT-2163: the coins and the words, never "Paid" alone, which reads like a settled invoice.
      expect(screen.getByText('Paid add-on').querySelector('svg')).toBeInTheDocument();
      expect(screen.queryByText('Paid')).not.toBeInTheDocument();

      await user.click(screen.getByRole('button', { name: 'Start 14-day trial' }));
      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/workspace/code-plugins/{plugin}/trial', {
          params: { path: { plugin: 'FrontOffice' } },
        }),
      );
    });

    it('does not call a paid plugin paid where the platform gives it to every workspace free (WHIT-2163)', async () => {
      setCapabilities(['plugins:read']);
      mockPluginList([ACTIVE_PLUGIN], false, [], [
        {
          name: 'FrontOffice', displayName: 'FrontOffice', version: '0.8.0', access: 'choose', canSwitch: true, enabled: true, changedAt: null, changedBy: null,
          state: 'on', reason: 'free_for_all', graceUntil: null, trialEndsAt: null, paid: true, product: 'plugin.front-office',
          trialDays: 0, trialAvailable: false, mayTurnOn: true,
        },
      ]);

      render(<PluginsPage />);

      expect(await screen.findByText('Free for every workspace on this platform')).toBeInTheDocument();
      expect(screen.queryByText('Paid add-on')).not.toBeInTheDocument();
    });

    it('offers each billing period when a plugin is sold monthly, every 6 months and yearly (WHIT-1149)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:enable', 'billing:pay']);
      mockPluginList(
        [ACTIVE_PLUGIN],
        false,
        [],
        [
          {
            name: 'Salons', displayName: 'Salons', version: '0.1.0', access: 'choose', canSwitch: true, enabled: false, changedAt: null, changedBy: null,
            state: 'off', reason: null, graceUntil: null, trialEndsAt: null, paid: true, product: 'plugin.salons',
            trialDays: 14, trialAvailable: false, mayTurnOn: false, onboarding: true, dependsOn: [],
            seats: { count: 3, unit: { en: 'chair', ar: 'كرسي' }, units: { en: 'chairs', ar: 'كراسي' } },
          },
        ],
        [
          { plan_key: 'plugin.salons.yearly', is_addon: true, unit_amount: 100000, currency: 'JOD', billing_period: 'year' },
          { plan_key: 'plugin.salons.monthly', is_addon: true, unit_amount: 15000, currency: 'JOD', billing_period: 'month' },
          { plan_key: 'plugin.salons.half_year', is_addon: true, unit_amount: 60000, currency: 'JOD', billing_period: 'half_year' },
        ],
      );
      mockApiPost.mockResolvedValue({ data: { data: { url: '' } }, response: { ok: false } });

      render(<PluginsPage />);
      await screen.findByText('Salons');
      expect(await screen.findByText(/a month · .*every 6 months · .*a year/)).toBeInTheDocument();
      expect(screen.getByText(/3 chairs × JOD 15\.000 = JOD 45\.000 a month/)).toBeInTheDocument();

      await user.click(screen.getByRole('button', { name: 'Buy' }));
      await user.click(await screen.findByRole('menuitem', { name: /every 6 months/ }));
      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/billing/checkout', {
          body: { plan_key: 'plugin.salons.half_year', billing_period: 'half_year' },
        }),
      );
    });

    it('opens the guided setup once a plugin that has one is turned on (WHIT-1148)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:enable', 'plugins:disable']);
      mockPluginList([ACTIVE_PLUGIN], false, [], [
        {
          name: 'Salons', displayName: 'Salons', version: '0.1.0', access: 'choose', canSwitch: true, enabled: false, changedAt: null, changedBy: null,
          state: 'off', reason: null, graceUntil: null, trialEndsAt: null, paid: false, product: null,
          trialDays: 0, trialAvailable: false, mayTurnOn: true, onboarding: true, dependsOn: ['Appointments'],
        },
      ]);
      mockApiPost.mockResolvedValue({ data: { data: { name: 'Salons', enabled: true } } });
      mockRouterPush.mockClear();

      render(<PluginsPage />);
      await screen.findByText('Salons');
      await user.click(screen.getByRole('switch', { name: 'Use Salons in this workspace' }));

      await waitFor(() => expect(mockRouterPush).toHaveBeenCalledWith('/admin/setup/Salons'));
    });

    it('shows a workspace nothing removed', async () => {
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList(
        [ACTIVE_PLUGIN],
        false,
        [{ name: 'CakeOrders', version: null, removed_by: null, removed_at: 'x', purge_after: 'y', purge_failed: false, purge_blocked: false }],
        [{ name: 'HelloWorld', displayName: 'HelloWorld', version: '1.2.0', access: 'all', canSwitch: false, enabled: true, changedAt: null, changedBy: null }],
      );

      render(<PluginsPage />);
      await screen.findByText('HelloWorld');

      expect(screen.queryByText('CakeOrders')).not.toBeInTheDocument();
    });
  });

  describe('update approval (S.6)', () => {
    it('names what is new and approves only when asked', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList([
        { ...ACTIVE_PLUGIN, install: { update_waiting: { version: '2.0.0', new_permissions: ['hello:delete'], new_domains: ['api.example.com'] } } },
      ]);
      mockApiPost.mockResolvedValue({ data: { data: { status: 'updated' } } });

      render(<PluginsPage />);
      await screen.findByText(/HelloWorld 2\.0\.0 asks for more access/);
      expect(mockApiPost).not.toHaveBeenCalled();

      await user.click(screen.getByRole('button', { name: 'Review access' }));
      const dialog = await screen.findByRole('dialog');
      expect(within(dialog).getByText(/sends data to api\.example\.com/)).toBeInTheDocument();
      expect(within(dialog).getByText('New permissions it asks for: 1')).toBeInTheDocument();

      await user.click(within(dialog).getByRole('button', { name: 'Allow and update' }));

      await waitFor(() =>
        expect(mockApiPost).toHaveBeenCalledWith('/api/v1/plugins/{name}/update/approve', {
          params: { path: { name: 'HelloWorld' } },
          body: { version: '2.0.0', new_permissions: ['hello:delete'], new_domains: ['api.example.com'] },
        }),
      );
    });

    it('shows the update that waits now when it changed, and approves that one on the next press', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList([
        { ...ACTIVE_PLUGIN, install: { update_waiting: { version: '2.0.0', new_permissions: ['hello:delete'], new_domains: [] } } },
      ]);
      mockApiPost.mockResolvedValueOnce({
        error: {
          error: 'The update changed. Look at it again.',
          details: { code: 'update_changed', version: '2.1.0', new_permissions: ['hello:delete', 'hello:export'], new_domains: ['api.example.com'] },
        },
      });
      mockApiPost.mockResolvedValue({ data: { data: { status: 'updated' } } });

      render(<PluginsPage />);
      await user.click(await screen.findByRole('button', { name: 'Review access' }));
      await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Allow and update' }));

      const dialog = await screen.findByRole('dialog', { name: 'HelloWorld 2.1.0 asks for more access' });
      expect(within(dialog).getByText('New permissions it asks for: 2')).toBeInTheDocument();
      expect(within(dialog).getByText(/sends data to api\.example\.com/)).toBeInTheDocument();

      await user.click(within(dialog).getByRole('button', { name: 'Allow and update' }));
      await waitFor(() =>
        expect(mockApiPost).toHaveBeenLastCalledWith('/api/v1/plugins/{name}/update/approve', {
          params: { path: { name: 'HelloWorld' } },
          body: { version: '2.1.0', new_permissions: ['hello:delete', 'hello:export'], new_domains: ['api.example.com'] },
        }),
      );
    });

    it('closes and loads the list again when the files of the update are gone (WHIT-2116)', async () => {
      const user = userEvent.setup();
      setCapabilities(['plugins:read', 'plugins:install']);
      mockPluginList([
        { ...ACTIVE_PLUGIN, install: { update_waiting: { version: '2.0.0', new_permissions: ['hello:delete'], new_domains: [] } } },
      ]);
      mockApiPost.mockResolvedValue({
        error: { error: 'This update has to be fetched again. The plugin was not changed.', details: { reason: 'update_gone' } },
      });

      render(<PluginsPage />);
      await user.click(await screen.findByRole('button', { name: 'Review access' }));
      mockPluginList([ACTIVE_PLUGIN]);
      await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Allow and update' }));

      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      await waitFor(() => expect(screen.queryByText(/asks for more access/)).not.toBeInTheDocument());
    });
  });
});
