import React from 'react';
import { render, screen, waitFor, fireEvent, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Unit/behaviour tests for the settings pages under
 * `app/(protected)/admin/settings/`.
 *
 * The settings area was reorganized (WC-tabs-nav follow-up): General (support
 * email / timezone / main language), Branding (product name, logos, colour), Sign-up
 * governance, Storage, Single sign-on, and Email are now separate routes
 * sharing a tab bar, replacing the old Website Settings / Global Settings
 * split. The product name is on Branding and the language on General
 * (TplAdminBranding, TplSettingsGeneral); "Global defaults" is gone —
 * its General/Integrations fields fold into a "Platform defaults" card on
 * the General page itself (system-tenant + settings:manage only), and its
 * Sign-up/Storage sections became their own top-level pages.
 *
 * Each page consumes the typed client (`api.GET`/`api.PATCH`) and gates its
 * UI on the settings permissions surfaced by `useCapabilities()`:
 *   - settings:read   → may view the page at all (else Access Denied)
 *   - settings:write  → may edit the CURRENT tenant's overrides (else read-only)
 *   - settings:manage → may edit the GLOBAL defaults, AND only from the
 *     system tenant (WC-235) — `setTenant()` below lets a test simulate a
 *     regular tenant admin who also happens to hold settings:manage, to prove
 *     that gate still holds even though a system-tenant admin now sees
 *     platform-wide fields folded onto the same page as their own.
 */

// ---------------------------------------------------------------------------
// Module mocks
// ---------------------------------------------------------------------------

const mockApiGet = jest.fn();
const mockApiPatch = jest.fn();

jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...args: unknown[]) => mockApiGet(...args),
    PATCH: (...args: unknown[]) => mockApiPatch(...args),
  },
}));

// The branding main colour refreshes the server layout after a save.
jest.mock('next/navigation', () => ({
  useRouter: () => ({ refresh: jest.fn() }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast }),
}));

const hasPermission = jest.fn<boolean, [string]>();
const mockCapabilities = { loading: false, permissions: [] as string[], hasPermission };
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => mockCapabilities,
}));

// Configurable tenant id (default: system tenant, 0) so a test can simulate a
// REGULAR tenant admin who also holds settings:manage (WC-235's target case)
// without a whole separate mock module per scenario.
let mockTenantId = 0;
const mockRefreshAuth = jest.fn(() => Promise.resolve());
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({
    user: { id: 1, email: 'admin@example.com', role: 'admin', tenant_id: mockTenantId },
    memberships: [{ tenant_id: 5, tenant_name: 'Example Bakery' }],
    refreshAuth: mockRefreshAuth,
  }),
}));

function setTenant(id: number) {
  mockTenantId = id;
}

// Keep the timezone select small and deterministic regardless of the host ICU
// data: stub Intl.supportedValuesOf so the option list is stable in CI.
beforeAll(() => {
  (Intl as unknown as { supportedValuesOf: (key: string) => string[] }).supportedValuesOf = (
    key: string
  ) => (key === 'timeZone' ? ['UTC', 'Europe/Berlin', 'America/New_York'] : []);
});

import AdminSettingsPage from '@/app/(protected)/admin/settings/page';
// The Branding page only decides who edits which layer; the form has its own
// tests (branding-settings.test.tsx).
jest.mock('@/components/branding-settings', () => ({
  BrandingSettings: ({ scope, canWrite }: { scope: string; canWrite: boolean }) => (
    <div data-testid="branding-form" data-scope={scope} data-can-write={String(canWrite)} />
  ),
}));
// The Theme picker has its own tests (theme-picker.test.tsx).
jest.mock('@/components/theme-picker', () => ({
  ThemePicker: () => <div data-testid="theme-picker" />,
}));
import BrandingSettingsPage from '@/app/(protected)/admin/settings/branding/page';
import SignupSettingsPage from '@/app/(protected)/admin/settings/signup/page';
import FeatureFlagsSettingsPage from '@/app/(protected)/admin/settings/feature-flags/page';

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

const EFFECTIVE = {
  site_name: 'Acme',
  timezone: 'UTC',
  locale: 'en',
  support_email: 'help@acme.test',
  // #1068. In the fixture because it is in the real payload: the display
  // preference is a per-tenant key like any other.
  'ui.hide_dates': 'false',
};

const REGISTRY = [
  { key: 'site_name', type: 'string', default: 'Whity' },
  { key: 'timezone', type: 'string', default: 'UTC', levantMonthZones: ['Asia/Amman'] },
  { key: 'locale', type: 'string', default: 'en' },
  { key: 'support_email', type: 'string', default: '' },
  { key: 'ui.hide_dates', type: 'bool', default: 'false' },
];

const GLOBAL = {
  site_name: 'Whity',
  timezone: 'UTC',
  locale: 'en',
  support_email: '',
};

function settingsResponse(overridden: string[] = ['site_name'], tenantOverridable = true, registry = REGISTRY) {
  return {
    data: {
      data: { effective: EFFECTIVE, registry, overridden, tenant_overridable: tenantOverridable },
    },
    error: undefined,
  };
}

function globalResponse(registry = REGISTRY, global = GLOBAL) {
  return { data: { data: { global, registry } }, error: undefined };
}

const BRANDING_NO_ASSETS = {
  siteName: 'Acme',
  logoWideUrl: null,
  logoSquareUrl: null,
  faviconUrl: null,
};

function brandingResponse() {
  return { data: { data: BRANDING_NO_ASSETS }, error: undefined };
}

/** `<SettingsTabs>`'s own fetch (WC-tabs-nav-be) — a fixed, RBAC-filtered-server-side
 * tab list. The exact set doesn't matter to these page-level tests (nothing here
 * asserts on the tab bar itself), so a static General+Branding pair is enough to
 * keep `SettingsTabs` from crashing on the wrong response shape.
 */
function settingsTabsResponse() {
  return {
    data: {
      data: [
        { id: 'general', href: '/admin/settings', label: 'General' },
        { id: 'branding', href: '/admin/settings/branding', label: 'Branding' },
      ],
    },
    error: undefined,
  };
}

/**
 * Default GET router: `/api/v1/settings` → tenant payload,
 * `/api/v1/settings/global` → global payload, `/api/v1/branding` → a
 * no-assets branding payload (BrandingSettings' own fetch, mounted inside
 * BrandingSettingsPage — separately covered by branding-settings.test.tsx),
 * `/api/v1/settings/tabs` → the settings tab bar's own fetch.
 */
function routeGet(overridden: string[] = ['site_name'], tenantOverridable = true, registry = REGISTRY, global = GLOBAL) {
  mockApiGet.mockImplementation((path: string) => {
    if (path === '/api/v1/settings/global') return Promise.resolve(globalResponse(registry, global));
    if (path === '/api/v1/branding') return Promise.resolve(brandingResponse());
    if (path === '/api/v1/settings/tabs') return Promise.resolve(settingsTabsResponse());
    return Promise.resolve(settingsResponse(overridden, tenantOverridable, registry));
  });
}

function grant(...perms: string[]) {
  hasPermission.mockImplementation((slug: string) => perms.includes(slug));
}

beforeEach(() => {
  jest.clearAllMocks();
  mockTenantId = 0;
  mockApiPatch.mockResolvedValue({ data: { data: EFFECTIVE }, error: undefined });
  routeGet();
});

// ---------------------------------------------------------------------------
// General (app/(protected)/admin/settings/page.tsx)
// ---------------------------------------------------------------------------

describe('AdminSettingsPage (General) — RBAC gating', () => {
  it('renders Access Denied when the caller lacks settings:read', () => {
    grant(); // no permissions
    render(<AdminSettingsPage />);
    expect(screen.getByText('You don’t have access to settings')).toBeInTheDocument();
    expect(mockApiGet).not.toHaveBeenCalledWith('/api/v1/settings/global');
  });

  it('renders the tenant form for a settings:read caller (support email, timezone, main language — not the product name)', async () => {
    grant('settings:read');
    render(<AdminSettingsPage />);
    expect(await screen.findByLabelText(/^support email$/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/^timezone$/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/^main language$/i)).toBeInTheDocument();
    // The product name (site_name) is on Branding with the logo and colour.
    expect(document.getElementById('tenant-site_name')).not.toBeInTheDocument();
  });

  it('says beside the time zone which Arabic month names it brings (WHIT-1837)', async () => {
    grant('settings:read');
    const { unmount } = render(<AdminSettingsPage />);
    expect(await screen.findByTestId('tenant-timezone-months')).toHaveTextContent(/^Arabic month names follow this:.*يناير، فبراير … ديسمبر/);
    unmount();

    const usual = mockApiGet.getMockImplementation() as (path: string) => unknown;
    const amman = settingsResponse();
    amman.data.data.effective = { ...EFFECTIVE, timezone: 'Asia/Amman' };
    mockApiGet.mockImplementation((path: string) => (path === '/api/v1/settings' ? Promise.resolve(amman) : usual(path)));
    render(<AdminSettingsPage />);
    expect(await screen.findByTestId('tenant-timezone-months')).toHaveTextContent('كانون الثاني، شباط … كانون الأول');
  });

  it('saves the main language with the rest of the tenant form', async () => {
    setTenant(5);
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    const language = await screen.findByLabelText(/^main language$/i);
    await userEvent.click(language);
    await userEvent.click(screen.getByRole('option', { name: /fr/i }));
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings',
        expect.objectContaining({ body: { settings: expect.objectContaining({ locale: 'fr' }) } })
      )
    );
  });

  it('links a workspace admin to their own workspace record', async () => {
    mockTenantId = 5;
    grant('settings:read', 'tenants:read');
    render(<AdminSettingsPage />);
    expect(await screen.findByRole('link', { name: 'Open workspace record' })).toHaveAttribute('href', '/admin/tenants/5');
  });

  it('gives no workspace record link to the system tenant or without tenants:read', async () => {
    grant('settings:read', 'tenants:read');
    const { unmount } = render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i).catch(() => undefined);
    expect(screen.queryByRole('link', { name: 'Open workspace record' })).not.toBeInTheDocument();
    unmount();

    mockTenantId = 5;
    grant('settings:read');
    render(<AdminSettingsPage />);
    expect(await screen.findByLabelText(/^support email$/i)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Open workspace record' })).not.toBeInTheDocument();
  });

  it('makes the tenant form read-only without settings:write', async () => {
    grant('settings:read');
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);
    expect(supportEmail).toBeDisabled();
    expect(screen.queryByRole('button', { name: /save tenant settings/i })).not.toBeInTheDocument();
  });

  it('enables the tenant form and save with settings:write', async () => {
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);
    expect(supportEmail).toBeEnabled();
    expect(screen.getByRole('button', { name: /save tenant settings/i })).toBeInTheDocument();
  });
});

describe('AdminSettingsPage — Workspace name (WHIT-1189)', () => {
  it('owners and admins (tenants:write) rename the workspace from General, audited by the server', async () => {
    setTenant(5);
    grant('settings:read', 'settings:write', 'tenants:write');
    render(<AdminSettingsPage />);
    const name = await screen.findByLabelText(/^workspace name$/i);
    expect(name).toHaveValue('Example Bakery');

    fireEvent.change(name, { target: { value: 'Example Bakery Amman' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith('/api/v1/tenants/{id}', {
        params: { path: { id: 5 } },
        body: { name: 'Example Bakery Amman' },
      })
    );
    await waitFor(() => expect(mockRefreshAuth).toHaveBeenCalled());
  });

  it('does not rename when the name is unchanged', async () => {
    setTenant(5);
    grant('settings:read', 'settings:write', 'tenants:write');
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^workspace name$/i);
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    await waitFor(() => expect(mockApiPatch).toHaveBeenCalledWith('/api/v1/settings', expect.anything()));
    expect(mockApiPatch).not.toHaveBeenCalledWith('/api/v1/tenants/{id}', expect.anything());
  });

  it('refuses an empty name before anything is sent', async () => {
    setTenant(5);
    grant('settings:read', 'settings:write', 'tenants:write');
    render(<AdminSettingsPage />);
    fireEvent.change(await screen.findByLabelText(/^workspace name$/i), { target: { value: '   ' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    expect(addToast).toHaveBeenCalledWith('The workspace name cannot be empty.', 'error');
    expect(mockApiPatch).not.toHaveBeenCalled();
  });

  it('is not offered without tenants:write, or to the system tenant', async () => {
    setTenant(5);
    grant('settings:read', 'settings:write');
    const { unmount } = render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i);
    expect(screen.queryByLabelText(/^workspace name$/i)).not.toBeInTheDocument();
    unmount();

    setTenant(0);
    grant('settings:read', 'settings:write', 'tenants:write');
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i);
    expect(screen.queryByLabelText(/^workspace name$/i)).not.toBeInTheDocument();
  });
});

describe('AdminSettingsPage — Platform defaults (WC-235 successor)', () => {
  it('never renders Platform defaults for a non-system tenant, even with settings:manage', async () => {
    setTenant(5); // a regular tenant's own admin can hold settings:manage
    grant('settings:read', 'settings:write', 'settings:manage');
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i);
    expect(screen.queryByRole('heading', { name: /platform defaults/i })).not.toBeInTheDocument();
    expect(mockApiGet).not.toHaveBeenCalledWith('/api/v1/settings/global');
  });

  it('hides Platform defaults for the system tenant without settings:manage', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i);
    expect(screen.queryByRole('heading', { name: /platform defaults/i })).not.toBeInTheDocument();
    expect(mockApiGet).not.toHaveBeenCalledWith('/api/v1/settings/global');
  });

  it('renders Platform defaults for the system tenant with settings:manage, on the SAME page', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i, { selector: '#tenant-support_email' });
    expect(await screen.findByRole('heading', { name: /platform defaults/i })).toBeInTheDocument();
    expect(mockApiGet).toHaveBeenCalledWith('/api/v1/settings/global');
  });

  it('PATCHes /api/v1/settings/global with ONLY the changed key', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    render(<AdminSettingsPage />);
    const platformSiteName = await screen.findByLabelText(/^site name$/i, { selector: '#platform-site_name' });
    fireEvent.change(platformSiteName, { target: { value: 'Platform' } });
    fireEvent.click(screen.getByRole('button', { name: /save platform defaults/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({ body: { settings: { site_name: 'Platform' } } })
      )
    );
  });
});

describe('AdminSettingsPage — plugin-declared settings (#713 item 1)', () => {
  // What the backend publishes for a plugin key: the same key/type/default a
  // core descriptor carries, plus the presentation and attribution core cannot
  // hardcode for a plugin it has never heard of. Only keys whose declaration
  // opted in with `admin => true` are published at all.
  const PLUGIN_REGISTRY = [
    ...REGISTRY,
    {
      key: 'democatalog:sync_mode',
      type: 'enum',
      default: 'incremental',
      options: ['off', 'incremental', 'full'],
      source: 'DemoCatalog',
      label: { en: 'Sync mode', ar: 'وضع المزامنة' },
      description: 'Whether clients sync nothing, only changes, or the whole catalogue.',
    },
    {
      key: 'democatalog:verbose',
      type: 'bool',
      default: 'false',
      source: 'DemoCatalog',
      label: { en: 'Verbose logging' },
    },
  ];

  const PLUGIN_GLOBAL = {
    ...GLOBAL,
    'democatalog:sync_mode': 'incremental',
    'democatalog:verbose': 'false',
  };

  function routeWithPluginKeys() {
    routeGet(['site_name'], true, PLUGIN_REGISTRY, PLUGIN_GLOBAL);
  }

  it('groups plugin keys into their own section rather than scattering them through core sections', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeWithPluginKeys();
    render(<AdminSettingsPage />);

    // An operator needs to see which switches arrived with a plugin, because
    // removing the plugin removes them.
    expect(await screen.findByTestId('settings-section-plugins')).toBeInTheDocument();
    expect(screen.getByTestId('settings-section-general')).toBeInTheDocument();
    // Core's own fields stay where they were.
    expect(screen.getByTestId('settings-section-general')).toContainElement(
      screen.getByLabelText(/^site name$/i, { selector: '#platform-site_name' })
    );
  });

  it('labels a plugin key from its DECLARATION, not from a humanised key', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeWithPluginKeys();
    render(<AdminSettingsPage />);

    await screen.findByTestId('settings-section-plugins');
    // Core has never heard of this key, so the label can only come from the
    // plugin's own declaration.
    expect(screen.getByLabelText(/^sync mode$/i)).toBeInTheDocument();
    expect(
      screen.getByText(/whether clients sync nothing, only changes, or the whole catalogue/i)
    ).toBeInTheDocument();
  });

  it('attributes each plugin control to the plugin that declared it', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeWithPluginKeys();
    render(<AdminSettingsPage />);

    await screen.findByTestId('settings-section-plugins');
    // Both the text control and the bool control carry the badge — the bool
    // branch renders its label separately and is easy to miss.
    expect(screen.getByTestId('setting-source-democatalog:sync_mode')).toHaveTextContent('DemoCatalog');
    expect(screen.getByTestId('setting-source-democatalog:verbose')).toHaveTextContent('DemoCatalog');
    // Core keys carry no attribution badge — they are the platform itself.
    expect(screen.queryByTestId('setting-source-site_name')).not.toBeInTheDocument();
  });

  it('renders a plugin enum as a fixed-choice control from its declared options', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeWithPluginKeys();
    render(<AdminSettingsPage />);

    await screen.findByTestId('settings-section-plugins');
    const control = screen.getByLabelText(/^sync mode$/i);
    // A free-text box here would let an operator type a value the backend
    // refuses; the declared options are what make it a selector.
    expect(control).toHaveAttribute('role', 'combobox');
    // Option labels are humanised by the shared control (`Incremental`), while
    // the VALUE stays exactly what the plugin declared — the backend validates
    // the value, so it must survive the round trip untouched.
    await userEvent.click(control);
    expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['Off', 'Incremental', 'Full']);
  });

  it('PATCHes a changed plugin key under its namespaced key', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeWithPluginKeys();
    render(<AdminSettingsPage />);

    await screen.findByTestId('settings-section-plugins');
    await userEvent.click(screen.getByLabelText(/^sync mode$/i));
    await userEvent.click(screen.getByRole('option', { name: 'Full' }));
    fireEvent.click(screen.getByRole('button', { name: /save platform defaults/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({ body: { settings: { 'democatalog:sync_mode': 'full' } } })
      )
    );
  });

  it('shows no plugin section when no plugin declared an admin-visible key', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    render(<AdminSettingsPage />);

    await screen.findByRole('heading', { name: /platform defaults/i });
    expect(screen.queryByTestId('settings-section-plugins')).not.toBeInTheDocument();
  });
});

describe('AdminSettingsPage — trusted plugin stores', () => {
  const STORE_REGISTRY = [
    ...REGISTRY,
    { key: 'plugins.store_allowed_hosts', type: 'string', default: '' },
  ];

  it('offers the field, in plain words, to the platform operator and saves what they type', async () => {
    setTenant(0);
    grant('settings:read', 'settings:write', 'settings:manage');
    routeGet(['site_name'], true, STORE_REGISTRY, { ...GLOBAL, 'plugins.store_allowed_hosts': '' });
    render(<AdminSettingsPage />);

    const section = await screen.findByTestId('settings-section-plugin-store');
    // Not the raw key, and not under "Other settings".
    expect(within(section).getByLabelText('Trusted plugin stores')).toBeInTheDocument();
    expect(screen.queryByTestId('settings-section-other')).not.toBeInTheDocument();

    fireEvent.change(within(section).getByLabelText('Trusted plugin stores'), {
      target: { value: 'store.example.com' },
    });
    fireEvent.click(screen.getByRole('button', { name: /save platform defaults/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({
          body: { settings: { 'plugins.store_allowed_hosts': 'store.example.com' } },
        })
      )
    );
  });
});

describe('AdminSettingsPage — overridden vs inherited indicator', () => {
  it('marks overridden keys distinctly from inherited ones', async () => {
    grant('settings:read', 'settings:write');
    routeGet(['support_email']); // only support_email is overridden
    render(<AdminSettingsPage />);
    await screen.findByLabelText(/^support email$/i);
    expect(screen.getByTestId('status-support_email')).toHaveTextContent(/overridden/i);
    expect(screen.getByTestId('status-timezone')).toHaveTextContent(/inherited/i);
  });
});

describe('AdminSettingsPage — save flow', () => {
  it('PATCHes /api/v1/settings with the changed value and refetches', async () => {
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: 'help@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    expect(mockApiPatch).toHaveBeenCalledWith(
      '/api/v1/settings',
      expect.objectContaining({ body: { settings: expect.objectContaining({ support_email: 'help@example.com' }) } })
    );

    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(expect.any(String), 'success')
    );
    await waitFor(() => {
      const getCalls = mockApiGet.mock.calls.filter((c) => c[0] === '/api/v1/settings');
      expect(getCalls.length).toBeGreaterThanOrEqual(2);
    });
  });

  // WHIT-2114: a plugin warns about its own setting; nothing is saved until the person confirms.
  it('shows a plugin\'s warning and saves again with the key confirmed', async () => {
    grant('settings:read', 'settings:write');
    mockApiPatch
      .mockResolvedValueOnce({
        data: undefined,
        error: {
          error: 'Confirm this change first.',
          confirm_needed: [{ key: 'support_email', message: 'Stored amounts keep their currency.' }],
        },
      })
      .mockResolvedValueOnce({ data: { data: EFFECTIVE }, error: undefined });
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: 'help@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    expect(await screen.findByText('Stored amounts keep their currency.')).toBeInTheDocument();
    expect(addToast).not.toHaveBeenCalledWith(expect.any(String), 'error');
    expect(mockApiPatch).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByRole('button', { name: /save the change/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalledTimes(2));
    expect(mockApiPatch.mock.calls[1][1].body).toEqual(
      expect.objectContaining({ confirm: ['support_email'], settings: expect.objectContaining({ support_email: 'help@example.com' }) })
    );
    await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.any(String), 'success'));
  });

  it('shows a plugin\'s refusal in its own words and saves nothing', async () => {
    grant('settings:read', 'settings:write');
    mockApiPatch.mockResolvedValueOnce({
      data: undefined,
      error: { error: 'This change was not saved.', details: { support_email: 'Clear the limits first.' } },
      response: { status: 409 },
    });
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: 'help@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.stringContaining('Clear the limits first.'), 'error'));
    expect(screen.queryByRole('button', { name: /save the change/i })).not.toBeInTheDocument();
  });

  it('sends an empty string to clear an overridden field', async () => {
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    const body = mockApiPatch.mock.calls[0][1].body as { settings: Record<string, string | null> };
    expect(body.settings.support_email === '' || body.settings.support_email === null).toBe(true);
  });

  it('blocks save and surfaces a validation error for a malformed email', async () => {
    grant('settings:read', 'settings:write');
    render(<AdminSettingsPage />);
    const email = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(email, { target: { value: 'not-an-email' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(expect.any(String), 'error')
    );
    expect(mockApiPatch).not.toHaveBeenCalled();
  });

  it('surfaces a server error envelope from a failed PATCH', async () => {
    grant('settings:read', 'settings:write');
    mockApiPatch.mockResolvedValue({ data: undefined, error: { error: 'Validation failed' }, response: { status: 422 } });
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: 'other@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith('Validation failed', 'error')
    );
  });
});

describe('AdminSettingsPage — system-tenant gating (WC-224)', () => {
  it('hides the editable tenant form and Save when tenant_overridable is false', async () => {
    grant('settings:read', 'settings:write', 'settings:manage');
    routeGet(['site_name'], false);
    render(<AdminSettingsPage />);

    expect(await screen.findByTestId('tenant-no-override-notice')).toBeInTheDocument();
    // Scoped to the tenant field's id: settings:manage is also granted here,
    // so the (correctly-shown) Platform defaults card has its own fields.
    expect(document.getElementById('tenant-support_email')).not.toBeInTheDocument();
    expect(
      screen.queryByRole('button', { name: /save tenant settings/i })
    ).not.toBeInTheDocument();
  });

  it('renders the editable tenant form when tenant_overridable is true', async () => {
    grant('settings:read', 'settings:write');
    routeGet(['site_name'], true);
    render(<AdminSettingsPage />);

    expect(await screen.findByLabelText(/^support email$/i)).toBeEnabled();
    expect(
      screen.getByRole('button', { name: /save tenant settings/i })
    ).toBeInTheDocument();
    expect(screen.queryByTestId('tenant-no-override-notice')).not.toBeInTheDocument();
  });
});

describe('AdminSettingsPage — errorMessage details fallback (WC-224)', () => {
  it('surfaces a per-field detail message from a 422 envelope, not the generic error', async () => {
    grant('settings:read', 'settings:write');
    mockApiPatch.mockResolvedValue({
      data: undefined,
      error: {
        error: 'Validation failed',
        details: {
          support_email: 'The system tenant has no per-tenant override layer; edit the global default instead.',
        },
      },
      response: { status: 422 },
    });
    render(<AdminSettingsPage />);
    const supportEmail = await screen.findByLabelText(/^support email$/i);

    fireEvent.change(supportEmail, { target: { value: 'other@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() =>
      expect(addToast).toHaveBeenCalledWith(
        'The system tenant has no per-tenant override layer; edit the global default instead.',
        'error'
      )
    );
    expect(addToast).not.toHaveBeenCalledWith('Validation failed', 'error');
  });
});

// ---------------------------------------------------------------------------
// Branding (app/(protected)/admin/settings/branding/page.tsx)
// ---------------------------------------------------------------------------

describe('BrandingSettingsPage — gating', () => {
  it('renders Access Denied when the caller lacks settings:read', () => {
    grant();
    render(<BrandingSettingsPage />);
    expect(screen.getByText('You don’t have access to branding')).toBeInTheDocument();
  });

  it('a workspace edits its own branding with settings:write', () => {
    setTenant(5);
    grant('settings:read', 'settings:write');
    render(<BrandingSettingsPage />);
    const form = screen.getByTestId('branding-form');
    expect(form).toHaveAttribute('data-scope', 'tenant');
    expect(form).toHaveAttribute('data-can-write', 'true');
  });

  it('is read-only without settings:write', () => {
    setTenant(5);
    grant('settings:read');
    render(<BrandingSettingsPage />);
    expect(screen.getByTestId('branding-form')).toHaveAttribute('data-can-write', 'false');
  });

  it('the system tenant edits the platform defaults, which takes settings:manage', () => {
    setTenant(0);
    grant('settings:read', 'settings:write');
    const { unmount } = render(<BrandingSettingsPage />);
    expect(screen.getByTestId('branding-form')).toHaveAttribute('data-scope', 'global');
    expect(screen.getByTestId('branding-form')).toHaveAttribute('data-can-write', 'false');
    unmount();

    grant('settings:read', 'settings:write', 'settings:manage');
    render(<BrandingSettingsPage />);
    expect(screen.getByTestId('branding-form')).toHaveAttribute('data-can-write', 'true');
  });
});

// ---------------------------------------------------------------------------
// Sign-up (app/(protected)/admin/settings/signup/page.tsx — formerly part of
// the standalone Global Settings page's registry-driven form)
// ---------------------------------------------------------------------------

describe('SignupSettingsPage — RBAC gating (system tenant + settings:manage)', () => {
  it('renders Access Denied for a non-system tenant, even with settings:manage', () => {
    setTenant(5);
    grant('settings:manage');
    render(<SignupSettingsPage />);
    expect(screen.getByRole('heading', { name: /access denied/i })).toBeInTheDocument();
  });

  it('renders Access Denied for the system tenant without settings:manage', () => {
    setTenant(0);
    grant();
    render(<SignupSettingsPage />);
    expect(screen.getByRole('heading', { name: /access denied/i })).toBeInTheDocument();
  });
});

describe('SignupSettingsPage — registry-driven form', () => {
  it('renders a bool-typed registry key as a toggle and sends true/false', async () => {
    setTenant(0);
    grant('settings:manage');
    const registry = [
      ...REGISTRY,
      { key: 'auth.self_registration_enabled', type: 'bool', default: 'false' },
    ];
    const global = { ...GLOBAL, 'auth.self_registration_enabled': 'false' };
    routeGet(['site_name'], true, registry, global);

    render(<SignupSettingsPage />);
    const toggle = await screen.findByTestId('setting-switch-auth.self_registration_enabled');
    expect(toggle).toHaveAttribute('aria-checked', 'false');

    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute('aria-checked', 'true');
    fireEvent.click(screen.getByRole('button', { name: /save sign-up settings/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({
          body: { settings: { 'auth.self_registration_enabled': 'true' } },
        })
      )
    );
  });

  it('does not render General/Storage/SSO registry sections on the Sign-up page', async () => {
    setTenant(0);
    grant('settings:manage');
    const registry = [
      ...REGISTRY,
      { key: 'auth.self_registration_enabled', type: 'bool', default: 'false' },
      { key: 'storage.driver', type: 'string', default: 'local' },
    ];
    routeGet(['site_name'], true, registry, GLOBAL);
    render(<SignupSettingsPage />);

    await screen.findByTestId('settings-section-signup');
    expect(screen.queryByTestId('settings-section-general')).not.toBeInTheDocument();
    expect(screen.queryByTestId('settings-section-storage')).not.toBeInTheDocument();
  });
});

// ---------------------------------------------------------------------------
// Feature Flags (app/(protected)/admin/settings/feature-flags/page.tsx)
//
// A generic admin surface over the registry's curated `isFlag`-marked boolean
// settings (SettingsRegistry::FEATURE_FLAG_KEYS / isFeatureFlag()). The flag
// set is NOT hardcoded on the client — these tests pin that the page renders
// whatever the registry marks `isFlag: true`, and nothing else, mirroring the
// backend contract rather than a fixed key list.
// ---------------------------------------------------------------------------

describe('FeatureFlagsSettingsPage — RBAC gating (system tenant + settings:manage)', () => {
  it('renders Access Denied for a non-system tenant, even with settings:manage', () => {
    setTenant(5);
    grant('settings:manage');
    render(<FeatureFlagsSettingsPage />);
    expect(screen.getByRole('heading', { name: /access denied/i })).toBeInTheDocument();
  });

  it('renders Access Denied for the system tenant without settings:manage', () => {
    setTenant(0);
    grant();
    render(<FeatureFlagsSettingsPage />);
    expect(screen.getByRole('heading', { name: /access denied/i })).toBeInTheDocument();
  });
});

describe('FeatureFlagsSettingsPage — registry-driven, isFlag-filtered form', () => {
  it('renders only entries the registry marks isFlag, as toggles', async () => {
    setTenant(0);
    grant('settings:manage');
    const registry = [
      ...REGISTRY, // site_name/timezone/locale/support_email — none flagged
      { key: 'mail.events.welcome_enabled', type: 'bool', default: 'true' }, // bool, NOT a flag
      { key: 'storage.driver', type: 'string', default: 'local' }, // not bool, not a flag
      { key: 'mcp.enabled', type: 'bool', default: 'false', isFlag: true },
      { key: 'auth.sso_enabled', type: 'bool', default: 'true', isFlag: true },
    ];
    const global = {
      ...GLOBAL,
      'mail.events.welcome_enabled': 'true',
      'storage.driver': 'local',
      'mcp.enabled': 'false',
      'auth.sso_enabled': 'true',
    };
    routeGet(['site_name'], true, registry, global);

    render(<FeatureFlagsSettingsPage />);

    expect(await screen.findByTestId('setting-switch-mcp.enabled')).toBeInTheDocument();
    expect(screen.getByTestId('setting-switch-auth.sso_enabled')).toBeInTheDocument();
    // Non-flagged keys (bool or not) never render on this page.
    expect(screen.queryByTestId('setting-row-mail.events.welcome_enabled')).not.toBeInTheDocument();
    expect(screen.queryByTestId('setting-row-storage.driver')).not.toBeInTheDocument();
    expect(screen.queryByTestId('setting-row-site_name')).not.toBeInTheDocument();
  });

  it('toggles a flag and PATCHes /api/v1/settings/global with true/false', async () => {
    setTenant(0);
    grant('settings:manage');
    const registry = [...REGISTRY, { key: 'mcp.enabled', type: 'bool', default: 'false', isFlag: true }];
    const global = { ...GLOBAL, 'mcp.enabled': 'false' };
    routeGet(['site_name'], true, registry, global);

    render(<FeatureFlagsSettingsPage />);
    const toggle = await screen.findByTestId('setting-switch-mcp.enabled');
    expect(toggle).toHaveAttribute('aria-checked', 'false');

    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute('aria-checked', 'true');
    fireEvent.click(screen.getByRole('button', { name: /save feature flags/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({ body: { settings: { 'mcp.enabled': 'true' } } })
      )
    );
    await waitFor(() => expect(addToast).toHaveBeenCalledWith(expect.any(String), 'success'));
  });

  /**
   * The i18n master switch is a feature flag like any other — which is the
   * point: turning the product's whole language surface off is one toggle on
   * this page, not a deploy. Pinned here because the value it sends is the
   * LITERAL 'false', not '0': a boolean setting that round-trips through the
   * wrong literal reads back as unset and displays as ON while behaving as OFF.
   */
  it('offers the i18n master switch, ON by default, and switches it off as the literal false', async () => {
    setTenant(0);
    grant('settings:manage');
    // Default 'true' — a shipped feature is never switched off by an upgrade.
    const registry = [...REGISTRY, { key: 'i18n.enabled', type: 'bool', default: 'true', isFlag: true }];
    const global = { ...GLOBAL, 'i18n.enabled': 'true' };
    routeGet(['site_name'], true, registry, global);

    render(<FeatureFlagsSettingsPage />);

    const toggle = await screen.findByTestId('setting-switch-i18n.enabled');
    expect(toggle).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByText('Multiple languages')).toBeInTheDocument();

    fireEvent.click(toggle);
    expect(toggle).toHaveAttribute('aria-checked', 'false');
    fireEvent.click(screen.getByRole('button', { name: /save feature flags/i }));

    await waitFor(() =>
      expect(mockApiPatch).toHaveBeenCalledWith(
        '/api/v1/settings/global',
        expect.objectContaining({ body: { settings: { 'i18n.enabled': 'false' } } })
      )
    );
  });

  it('shows an empty state and a disabled Save when no keys are flagged', async () => {
    setTenant(0);
    grant('settings:manage');
    routeGet(['site_name'], true, REGISTRY, GLOBAL); // no entry carries isFlag
    render(<FeatureFlagsSettingsPage />);

    expect(await screen.findByText(/no feature flags are published/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /save feature flags/i })).toBeDisabled();
  });
});

/**
 * WHIT-788: the company details a workspace's documents and invoices print.
 */
describe('AdminSettingsPage - the company details', () => {
  const COMPANY_REGISTRY = [
    ...REGISTRY,
    { key: 'company.name', type: 'string', default: '' },
    { key: 'company.address', type: 'string', default: '' },
    { key: 'company.tax_id', type: 'string', default: '' },
    { key: 'company.phone', type: 'string', default: '' },
    { key: 'company.email', type: 'string', default: '' },
    { key: 'billing.default_currency', type: 'string', default: 'USD' },
  ];

  it('lists them on the tenant card, in their own group', async () => {
    grant('settings:read');
    setTenant(5);
    routeGet(['site_name'], true, COMPANY_REGISTRY);
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-company-settings');
    for (const label of ['Company name', 'Address', 'Tax number', 'Phone', 'Email']) {
      expect(within(group).getByLabelText(new RegExp(`^${label}`))).toBeInTheDocument();
    }
  });

  it('keeps numbers and codes left to right, and lets a name follow its text', async () => {
    grant('settings:read');
    setTenant(5);
    routeGet(['site_name'], true, COMPANY_REGISTRY);
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-company-settings');
    expect(within(group).getByLabelText(/^Phone/)).toHaveAttribute('dir', 'ltr');
    expect(within(group).getByLabelText(/^Tax number/)).toHaveAttribute('dir', 'ltr');
    expect(within(group).getByLabelText(/^Email/)).toHaveAttribute('type', 'email');
    expect(within(group).getByLabelText(/^Company name/)).toHaveAttribute('dir', 'auto');
  });

  // CU.4: the workspace currency sits with the company details, a code left to right.
  it('offers the workspace currency', async () => {
    grant('settings:read');
    setTenant(5);
    routeGet(['site_name'], true, COMPANY_REGISTRY);
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-company-settings');
    expect(within(group).getByLabelText(/^Currency/)).toHaveAttribute('dir', 'ltr');
  });

  it('writes only the field the person changed', async () => {
    grant('settings:read', 'settings:write');
    setTenant(5);
    routeGet(['site_name'], true, COMPANY_REGISTRY);
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-company-settings');
    fireEvent.change(within(group).getByLabelText(/^Phone/), { target: { value: '+962 6 555 0100' } });
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    const call = mockApiPatch.mock.calls.find(
      (args: unknown[]) => args[0] === '/api/v1/settings'
    );
    const body = (call as unknown[])[1] as { body: { settings: Record<string, unknown> } };
    expect(body.body.settings['company.phone']).toBe('+962 6 555 0100');
    expect(body.body.settings).not.toHaveProperty('company.name');
  });
});

/** WHIT-1812: what a workspace's people start with, and whether they are asked. */
describe('AdminSettingsPage - easy mode', () => {
  const EASY_REGISTRY = [
    ...REGISTRY,
    { key: 'easy_mode.start', type: 'string', default: 'full' },
    { key: 'easy_mode.ask', type: 'bool', default: 'false' },
  ];
  const saved = () =>
    (mockApiPatch.mock.calls.find((args: unknown[]) => args[0] === '/api/v1/settings')?.[1] as { body: { settings: Record<string, unknown> } } | undefined)?.body
      .settings;

  function open() {
    grant('settings:read', 'settings:write');
    setTenant(5);
    routeGet(['site_name'], true, EASY_REGISTRY);
    const settings = mockApiGet.getMockImplementation() as (...args: unknown[]) => unknown;
    mockApiGet.mockImplementation((path: string, ...rest: unknown[]) =>
      path === '/api/v1/roles'
        ? Promise.resolve({ data: { data: [{ id: 3, name: 'reception' }, { id: 18, name: 'baker' }] }, response: { ok: true } })
        : settings(path, ...rest)
    );
    render(<AdminSettingsPage />);
    return screen.findByTestId('tenant-easy-mode-settings');
  }

  it('starts with full and asks nobody, and saves only what was changed', async () => {
    const group = await open();
    expect(within(group).getByLabelText('People here start with')).toHaveTextContent('Full');
    const ask = within(group).getByRole('switch', { name: 'Ask people after they sign in' });
    expect(ask).not.toBeChecked();
    fireEvent.click(ask);
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    await waitFor(() => expect(saved()?.['easy_mode.ask']).toBe('true'));
    expect(saved()).not.toHaveProperty('easy_mode.start');
  });

  it('starts only the ticked roles with easy mode, and asks for at least one', async () => {
    const group = await open();
    within(group).getByLabelText('People here start with').focus();
    await userEvent.keyboard('{Enter}');
    await userEvent.click(await screen.findByRole('option', { name: 'Easy for some roles' }));

    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    expect(addToast).toHaveBeenLastCalledWith('Choose at least one role that starts with easy mode.', 'error');
    expect(saved()).toBeUndefined();

    fireEvent.click(await within(group).findByRole('checkbox', { name: 'Reception' }));
    fireEvent.click(within(group).getByRole('checkbox', { name: 'Baker' }));
    fireEvent.click(within(group).getByRole('checkbox', { name: 'Reception' }));
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));
    await waitFor(() => expect(saved()?.['easy_mode.start']).toBe('roles:18'));
  });
});

/**
 * #1730: what the public check of a document's QR code tells a holder, on the
 * tenant card: the level, each in plain words, and the names switch, which only
 * means something at the `signed` level and so only appears there.
 */
describe('AdminSettingsPage - the document check', () => {
  const CHECK_REGISTRY = [
    ...REGISTRY,
    {
      key: 'documents.qr_public_detail',
      type: 'enum',
      default: 'minimal',
      options: ['undated', 'minimal', 'stage', 'described', 'signed'],
    },
    { key: 'documents.qr_public_signer_names', type: 'bool', default: 'false' },
  ];

  function routeCheck(level: string) {
    mockApiGet.mockImplementation((path: string) => {
      if (path === '/api/v1/settings/tabs') return Promise.resolve(settingsTabsResponse());
      return Promise.resolve({
        data: {
          data: {
            effective: {
              ...EFFECTIVE,
              'documents.qr_public_detail': level,
              'documents.qr_public_signer_names': 'false',
            },
            registry: CHECK_REGISTRY,
            overridden: ['site_name'],
            tenant_overridable: true,
          },
        },
        error: undefined,
      });
    });
  }

  it('names the level in plain words and hides the names switch below signed', async () => {
    grant('settings:read', 'settings:write');
    setTenant(5);
    routeCheck('minimal');
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-document-check-settings');
    expect(within(group).getByLabelText(/^What the check shows/)).toHaveTextContent('Basic');
    expect(within(group).getByTestId('qr-detail-level-help')).toHaveTextContent(
      'Says that the document is genuine, who issued it and when.'
    );
    expect(within(group).queryByTestId('setting-switch-documents.qr_public_signer_names')).not.toBeInTheDocument();
  });

  it('describes signed and offers the names switch there, writing only what changed', async () => {
    grant('settings:read', 'settings:write');
    setTenant(5);
    routeCheck('signed');
    render(<AdminSettingsPage />);

    const group = await screen.findByTestId('tenant-document-check-settings');
    expect(within(group).getByLabelText(/^What the check shows/)).toHaveTextContent('Signed');
    expect(within(group).getByTestId('qr-detail-level-help')).toHaveTextContent(
      'Adds who signed as their roles, with dates, and warns when the signing record was changed.'
    );
    expect(within(group).getByText('Show the names of people who signed')).toBeInTheDocument();

    fireEvent.click(within(group).getByTestId('setting-switch-documents.qr_public_signer_names'));
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    const call = mockApiPatch.mock.calls.find((args: unknown[]) => args[0] === '/api/v1/settings');
    const body = (call as unknown[])[1] as { body: { settings: Record<string, unknown> } };
    expect(body.body.settings['documents.qr_public_signer_names']).toBe('true');
    expect(body.body.settings).not.toHaveProperty('documents.qr_public_detail');
  });
});

/**
 * #1068: the display preference on the tenant settings card.
 *
 * Rendered from the SERVER's registry descriptor rather than from a hard-coded
 * control, so the type (a toggle, because the key is a bool) and the default
 * come from the one place that defines them.
 */
describe('AdminSettingsPage - the hide-dates display preference', () => {
  it('renders it as a toggle, off, and marked inherited until it is set', async () => {
    grant('settings:read');
    routeGet(['site_name']);
    render(<AdminSettingsPage />);

    const toggle = await screen.findByTestId('setting-switch-ui.hide_dates');
    expect(toggle).toHaveAttribute('aria-checked', 'false');
    expect(screen.getByTestId('status-ui.hide_dates')).toHaveTextContent(/inherited/i);
  });

  it('does not write an override for a toggle nobody touched', async () => {
    // The assertion that matters. Sending the EFFECTIVE value of an untouched
    // toggle would create a per-tenant override for something nobody chose, and
    // "inherited" versus "overridden" is exactly what the badge beside it
    // reports.
    grant('settings:read', 'settings:write');
    routeGet(['site_name']);
    render(<AdminSettingsPage />);

    await screen.findByTestId('setting-switch-ui.hide_dates');
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    const call = mockApiPatch.mock.calls.find(
      (args: unknown[]) => args[0] === '/api/v1/settings'
    );
    expect(call).toBeDefined();
    const body = (call as unknown[])[1] as { body: { settings: Record<string, unknown> } };
    expect(body.body.settings).not.toHaveProperty('ui.hide_dates');
  });

  it('sends the literal string true when the reader turns it on', async () => {
    grant('settings:read', 'settings:write');
    routeGet(['site_name']);
    render(<AdminSettingsPage />);

    fireEvent.click(await screen.findByTestId('setting-switch-ui.hide_dates'));
    fireEvent.click(screen.getByRole('button', { name: /save tenant settings/i }));

    await waitFor(() => expect(mockApiPatch).toHaveBeenCalled());
    const call = mockApiPatch.mock.calls.find(
      (args: unknown[]) => args[0] === '/api/v1/settings'
    );
    expect(call).toBeDefined();
    const body = (call as unknown[])[1] as { body: { settings: Record<string, unknown> } };
    // The literal string, not a JSON boolean: the registry stores 'true'/'false'
    // as TEXT and refuses anything else.
    expect(body.body.settings['ui.hide_dates']).toBe('true');
  });
});
