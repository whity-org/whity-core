/**
 * Regression tests for plugin UI pending states & feature refresh:
 * - #2523: ConfirmAction respects external loading prop
 * - #2524: useFetch silent refetch, per-plugin Set<string> pending state with try/finally in WorkspaceCodePlugins
 * - #2525: PluginFeaturesProvider imperative refresh() updates features without changing userId
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { PluginFeaturesProvider, usePluginFeatures } from '@/lib/plugin-features-context';
import { fetchPluginFeatures } from '@/lib/plugin-features';
import { useAuth } from '@/lib/auth-context';
import { useFetch } from '@/hooks/useFetch';
import { WorkspaceCodePlugins } from '@/components/plugins/workspace-code-plugins';
import { api } from '@/lib/api/client';

jest.mock('@/lib/plugin-features', () => ({
  fetchPluginFeatures: jest.fn(),
}));

jest.mock('@/lib/auth-context', () => ({
  useAuth: jest.fn(),
}));

jest.mock('@/lib/api/client', () => ({
  api: {
    GET: jest.fn(),
    POST: jest.fn(),
    PUT: jest.fn(),
  },
}));

const mockRefreshNavigation = jest.fn(() => Promise.resolve());
jest.mock('@/lib/navigation-context', () => ({
  useNavigation: () => ({
    refresh: mockRefreshNavigation,
    removeItemsByHref: jest.fn(),
  }),
}));

const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast: mockAddToast }),
}));

jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission: () => true, isLoading: false }),
}));

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn() }),
}));

jest.mock('@whity/features/i18n', () => ({
  useTranslation: () => (_key: string, fallback: string, values: Record<string, unknown> = {}) =>
    fallback.replace(/\{(\w+)\}/g, (whole, name: string) => (name in values ? String(values[name]) : whole)),
  useLanguageCode: () => 'en',
}));

jest.mock('@whity/features/datetime', () => ({
  useDateDisplay: () => ({ date: (v: string) => v, dateTime: (v: string) => v }),
}));

const mockFetchFeatures = fetchPluginFeatures as jest.MockedFunction<typeof fetchPluginFeatures>;
const mockUseAuth = useAuth as jest.MockedFunction<typeof useAuth>;
const mockApiGet = api.GET as jest.MockedFunction<typeof api.GET>;
const mockApiPost = api.POST as jest.MockedFunction<typeof api.POST>;

describe('Plugin UI pending state and feature refresh (#2523, #2524, #2525)', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockUseAuth.mockReturnValue({
      user: { id: 7 },
      isLoading: false,
    } as unknown as ReturnType<typeof useAuth>);
  });

  it('PluginFeaturesProvider.refresh() fetches newly enabled features without hard reload (#2525)', async () => {
    mockFetchFeatures
      .mockResolvedValueOnce({ features: [], dropped: [] })
      .mockResolvedValueOnce({
        features: [
          {
            id: 'crm-deals',
            plugin: 'Crm',
            label: 'Deals',
            icon: null,
            group: 'plugins',
            order: 10,
            screen: 'crud',
            resource: { basePath: '/api/crm/deals', titleField: 'title' },
            action: null,
            embed: null,
            requiredPermission: 'crm:view',
            capabilities: { canCreate: true, canEdit: true, canDelete: true },
          },
        ],
        dropped: [],
      });

    function Probe() {
      const { features, refresh } = usePluginFeatures();
      return (
        <div>
          <span data-testid="feature-ids">{features.map((f) => f.id).join(',')}</span>
          <button type="button" onClick={() => void refresh()}>
            Refresh features
          </button>
        </div>
      );
    }

    render(
      <PluginFeaturesProvider>
        <Probe />
      </PluginFeaturesProvider>
    );

    await waitFor(() => expect(mockFetchFeatures).toHaveBeenCalledTimes(1));
    expect(screen.getByTestId('feature-ids').textContent).toBe('');

    fireEvent.click(screen.getByText('Refresh features'));

    await waitFor(() => expect(screen.getByTestId('feature-ids').textContent).toBe('crm-deals'));
    expect(mockFetchFeatures).toHaveBeenCalledTimes(2);
  });

  it('useFetch silent refetch updates data without flashing loading=true (#2524)', async () => {
    let count = 0;
    const seenLoadingStates: boolean[] = [];

    function Probe() {
      const { data, loading, refetchSilent } = useFetch(async () => {
        count += 1;
        return `v${count}`;
      }, []);
      seenLoadingStates.push(loading);
      return (
        <div>
          <span data-testid="val">{data ?? 'none'}</span>
          <span data-testid="loading">{String(loading)}</span>
          <button type="button" onClick={() => void refetchSilent()}>
            Silent refetch
          </button>
        </div>
      );
    }

    render(<Probe />);
    await waitFor(() => expect(screen.getByTestId('val').textContent).toBe('v1'));

    seenLoadingStates.length = 0;
    fireEvent.click(screen.getByText('Silent refetch'));
    await waitFor(() => expect(screen.getByTestId('val').textContent).toBe('v2'));

    expect(seenLoadingStates).not.toContain(true);
  });

  it('names the plugins as the list does when one can’t be turned off (#3480)', async () => {
    mockFetchFeatures.mockResolvedValue({ features: [], dropped: [] });
    const plugin = { version: '1.0.0', canSwitch: true, paid: false, mayTurnOn: true, state: 'on' };
    mockApiGet.mockImplementation(async (path: string) =>
      ({
        data: {
          data:
            path === '/api/v1/workspace/code-plugins'
              ? [
                  { ...plugin, name: 'StockBase', displayName: 'Stock', enabled: false },
                  { ...plugin, name: 'TillPlus', displayName: 'Till', enabled: false },
                ]
              : [],
        },
        response: { ok: true },
      }) as never
    );
    mockApiPost.mockResolvedValue({ error: { error: 'English only', details: { reason: 'required_by', plugins: ['TillPlus'] } }, response: { status: 409 } } as never);
    render(
      <PluginFeaturesProvider>
        <WorkspaceCodePlugins canEnable canDisable />
      </PluginFeaturesProvider>
    );
    fireEvent.click((await screen.findAllByRole('switch'))[0]);

    await waitFor(() => expect(mockAddToast).toHaveBeenCalledWith('Other plugins need Stock. Turn these off first: Till.', 'error'));
  });

  it('WorkspaceCodePlugins tracks per-plugin pending Set, recovers on error, and refreshes features (#2524, #2525)', async () => {
    mockFetchFeatures.mockResolvedValue({ features: [], dropped: [] });

    const pluginsPayload = [
      {
        name: 'PluginA',
        displayName: 'Plugin A',
        version: '1.0.0',
        enabled: false,
        canSwitch: true,
        paid: false,
        mayTurnOn: true,
        state: 'on',
      },
      {
        name: 'PluginB',
        displayName: 'Plugin B',
        version: '1.0.0',
        enabled: false,
        canSwitch: true,
        paid: false,
        mayTurnOn: true,
        state: 'on',
      },
    ];

    mockApiGet.mockImplementation(async (path: string) => {
      if (path === '/api/v1/workspace/code-plugins') {
        return { data: { data: pluginsPayload }, response: { ok: true } } as never;
      }
      return { data: { data: [] }, response: { ok: true } } as never;
    });

    let resolveA!: (value: unknown) => void;
    let rejectB!: (reason?: unknown) => void;
    mockApiPost.mockImplementation((_path: string, opts?: unknown) => {
      const plugin = (opts as { params?: { path?: { plugin?: string } } })?.params?.path?.plugin;
      if (plugin === 'PluginA') {
        return new Promise((res) => {
          resolveA = res;
        }) as never;
      }
      return new Promise((_res, rej) => {
        rejectB = rej;
      }) as never;
    });

    render(
      <PluginFeaturesProvider>
        <WorkspaceCodePlugins canEnable canDisable />
      </PluginFeaturesProvider>
    );

    const switches = await screen.findAllByRole('switch');
    expect(switches).toHaveLength(2);
    const [switchA, switchB] = switches;

    // Toggle Plugin A — stays disabled while in flight.
    fireEvent.click(switchA);
    await waitFor(() => expect(switchA).toBeDisabled());
    expect(switchB).not.toBeDisabled();

    // Toggle Plugin B while Plugin A is still in flight — BOTH must remain disabled (#2524).
    fireEvent.click(switchB);
    await waitFor(() => expect(switchB).toBeDisabled());
    expect(switchA).toBeDisabled();

    // Plugin B throws a network error — must recover and unlock switchB without unlocking switchA!
    await act(async () => {
      rejectB(new Error('Network offline'));
    });
    await waitFor(() => expect(switchB).not.toBeDisabled());
    expect(switchA).toBeDisabled();

    // Resolve Plugin A — list stays mounted (no skeleton flash), switchA unlocks, features refresh!
    await act(async () => {
      resolveA({ data: { data: { name: 'PluginA', enabled: true } } });
    });
    await waitFor(() => expect(switchA).not.toBeDisabled());
    expect(mockRefreshNavigation).toHaveBeenCalled();
    expect(mockFetchFeatures).toHaveBeenCalledTimes(2);
  });
});
