import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';

/**
 * Platform versions on the dashboard (`/admin/stats`).
 *
 * The core and plugin-SDK versions come from `GET /api/v1/platform/version`,
 * which is gated on `settings:manage` AND the system tenant — a STRICTLY
 * NARROWER audience than the `admin` role this page itself requires. So the
 * interesting behaviour is not that the versions render; it is what a viewer
 * outside that narrower gate sees, and these tests exist to pin it:
 *
 *   - a 403 produces ABSENCE — no rows, no error alert, no console output;
 *   - the rest of the System card is unaffected, including the PHP version,
 *     which is sourced from the wider-gated `/api/v1/admin/stats`;
 *   - the two requests fail independently in both directions.
 *
 * Every failure path collapsing to the same silent absence is the design, so
 * each path is asserted separately rather than assumed equivalent.
 */

// ---------------------------------------------------------------------------
// Module mocks
// ---------------------------------------------------------------------------

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ apiClient: mockApiClient }),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

import AdminStats from '@/app/(protected)/admin/stats/page';

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

const STATS = {
  totals: { users: 12, tenants: 3, roles: 4, permissions: 55 },
  breakdown: { users_per_role: [{ name: 'admin', count: 2 }] },
  growth: { users: [{ date: '2026-08-20', count: 1 }], tenants: [] },
  maintenance: { migrations_executed: 102, migrations_total: 102, pending_migrations: 0 },
  database: { size: '24 MB', version: 'PostgreSQL 16.2' },
  system: {
    php_version: '8.3.10',
    memory_usage: '18 MB',
    peak_memory: '22 MB',
    os: 'Linux',
    server: 'FrankenPHP',
  },
};

const PLATFORM = {
  core_version: '0.2.4',
  sdk_version: '1.32.0',
  php_version: '8.3.10',
};

/** A minimal stand-in for the parts of Response the page touches. */
function jsonResponse(body: unknown, ok = true, status = 200) {
  return { ok, status, json: async () => body };
}

/**
 * Route by URL rather than by call order. The page fires two independent
 * requests from two effects, and an ordered mock would pin an ordering that
 * neither effect promises — the exact way a mount-time fetch desyncs a suite.
 */
function routeApi(handlers: { stats?: unknown; platform?: unknown; renderer?: unknown; latest?: unknown; preflight?: unknown }) {
  mockApiClient.mockImplementation((url: string) => {
    if (url.includes('/platform/version/preflight')) {
      const preflight = handlers.preflight;
      if (preflight instanceof Error) return Promise.reject(preflight);
      return Promise.resolve(preflight ?? jsonResponse({ error: 'Insufficient permissions' }, false, 403));
    }
    if (url.includes('/platform/version/latest')) {
      const latest = handlers.latest;
      if (latest instanceof Error) return Promise.reject(latest);
      return Promise.resolve(latest ?? jsonResponse({ error: 'Insufficient permissions' }, false, 403));
    }
    if (url.includes('/platform/renderer')) {
      return Promise.resolve(handlers.renderer ?? jsonResponse({ error: 'Insufficient permissions' }, false, 403));
    }
    if (url.includes('/platform/version')) {
      const platform = handlers.platform;
      if (platform instanceof Error) return Promise.reject(platform);
      return Promise.resolve(platform ?? jsonResponse(PLATFORM));
    }
    const stats = handlers.stats;
    if (stats instanceof Error) return Promise.reject(stats);
    return Promise.resolve(stats ?? jsonResponse({ stats: STATS }));
  });
}

let consoleError: jest.SpyInstance;

beforeEach(() => {
  mockApiClient.mockReset();
  consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});
});

afterEach(() => {
  consoleError.mockRestore();
});

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

describe('/admin/stats — document renderer (WHIT-1001)', () => {
  it('says the renderer is connected, with its version', async () => {
    routeApi({
      renderer: jsonResponse({
        state: 'ready', ready: true, app_version: '0.2.4', render_version: '0.2.4',
        message: 'The document renderer is connected', fix: '', switched_on: true, printing: true,
      }),
    });
    render(<AdminStats />);

    expect(await screen.findByText('Document renderer')).toBeInTheDocument();
    expect(screen.getByText(/Connected/)).toBeInTheDocument();
  });

  it('names a version mismatch and the exact fix', async () => {
    routeApi({
      renderer: jsonResponse({
        state: 'version_mismatch', ready: false, app_version: '0.2.4', render_version: '0.2.3',
        message: 'The document renderer is version 0.2.3 but this app is 0.2.4',
        fix: 'Run the render image at the app tag.', switched_on: true, printing: false,
      }),
    });
    render(<AdminStats />);

    expect(await screen.findByText(/Version mismatch/)).toBeInTheDocument();
    expect(
      screen.getByText(/does not print for this app's version, 0\.2\.4, so printing is paused.*render:v0\.2\.4 always does.*render:check --url=/)
    ).toBeInTheDocument();
  });

  it('shows nothing about the renderer to someone who may not read it', async () => {
    routeApi({});
    render(<AdminStats />);

    await screen.findByText('Core version');
    expect(screen.queryByText('Document renderer')).toBeNull();
  });
});

describe('/admin/stats — platform versions', () => {
  it('renders the core and plugin-SDK versions for a permitted operator', async () => {
    routeApi({});
    render(<AdminStats />);

    await waitFor(() => {
      expect(screen.getByText('Core version')).toBeInTheDocument();
    });
    expect(screen.getByText('0.2.4')).toBeInTheDocument();
    expect(screen.getByText('Plugin SDK')).toBeInTheDocument();
    expect(screen.getByText('1.32.0')).toBeInTheDocument();

    // Both requests were made; the versions are not smuggled out of the stats
    // payload, which carries no version of its own.
    const urls = mockApiClient.mock.calls.map((call) => call[0] as string);
    expect(urls).toEqual(
      expect.arrayContaining(['/api/v1/admin/stats', '/api/v1/platform/version'])
    );
  });

  it('shows a clean absence — not an error — when the caller lacks settings:manage', async () => {
    routeApi({ platform: jsonResponse({ error: 'Insufficient permissions' }, false, 403) });
    render(<AdminStats />);

    // Wait on a LOADED VALUE, never on a label: the labels are static and are
    // in the document from the first paint, so waiting on one would let the
    // absence assertions below run before either request had settled and pass
    // for the wrong reason. The stats request also takes strictly more ticks to
    // resolve than the denied version request, so its value appearing proves
    // both have finished.
    await waitFor(() => {
      expect(screen.getByText('8.3.10')).toBeInTheDocument();
    });
    expect(screen.getByText('PHP version')).toBeInTheDocument();
    expect(screen.getByText('Memory usage')).toBeInTheDocument();

    // The version rows are simply not there.
    expect(screen.queryByText('Core version')).not.toBeInTheDocument();
    expect(screen.queryByText('Plugin SDK')).not.toBeInTheDocument();

    // And nothing anywhere reports a problem: no error alert, no toast surface,
    // no console noise. A 403 here is the endpoint behaving correctly.
    expect(screen.queryByTestId('stats-fetch-error')).not.toBeInTheDocument();
    expect(consoleError).not.toHaveBeenCalled();
  });

  it('degrades identically when the version request fails at the network level', async () => {
    routeApi({ platform: new Error('network down') });
    render(<AdminStats />);

    await waitFor(() => {
      expect(screen.getByText('8.3.10')).toBeInTheDocument();
    });
    expect(screen.queryByText('Core version')).not.toBeInTheDocument();
    expect(screen.queryByText('Plugin SDK')).not.toBeInTheDocument();
    expect(screen.queryByTestId('stats-fetch-error')).not.toBeInTheDocument();
    expect(consoleError).not.toHaveBeenCalled();
  });

  it('still shows the versions when the stats request itself fails', async () => {
    routeApi({ stats: new Error('stats backend wedged') });
    render(<AdminStats />);

    // The stats failure surfaces on its own alert, as it did before...
    await waitFor(() => {
      expect(screen.getByTestId('stats-fetch-error')).toBeInTheDocument();
    });
    // ...and does not take the version readout down with it. The two requests
    // are independent in both directions, which is the point of not folding
    // them into one payload.
    expect(screen.getByText('Core version')).toBeInTheDocument();
    expect(screen.getByText('0.2.4')).toBeInTheDocument();
  });
});

describe('/admin/stats — latest release (WHIT-587)', () => {
  const RELEASE = {
    status: 'update_available',
    update_available: true,
    repository: 'whity-org/whity-core',
    current_version: '0.2.40',
    latest_version: '0.2.41',
    release_url: 'https://github.com/whity-org/whity-core/releases/tag/v0.2.41',
    published_at: '2026-12-15T10:00:00Z',
    failure_reason: null,
    detail: null,
  };

  it('shows the running and latest versions, the verdict and the release notes', async () => {
    routeApi({ latest: jsonResponse(RELEASE) });
    render(<AdminStats />);

    expect(await screen.findByText('Latest release')).toBeInTheDocument();
    expect(screen.getByText('0.2.40')).toBeInTheDocument();
    expect(screen.getByText('0.2.41')).toBeInTheDocument();
    expect(screen.getByText('Update available')).toBeInTheDocument();
    const link = screen.getByRole('link', { name: 'Release notes' });
    expect(link).toHaveAttribute('href', RELEASE.release_url);
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
  });

  it('says up to date when there is nothing newer', async () => {
    routeApi({
      latest: jsonResponse({ ...RELEASE, status: 'up_to_date', update_available: false, latest_version: '0.2.40' }),
    });
    render(<AdminStats />);

    expect(await screen.findByText('Up to date')).toBeInTheDocument();
    expect(screen.queryByText('Update available')).toBeNull();
  });

  it('never offers a release link that is not a web page', async () => {
    routeApi({ latest: jsonResponse({ ...RELEASE, release_url: 'javascript:alert(1)' }) });
    render(<AdminStats />);

    await screen.findByText('Update available');
    expect(screen.queryByRole('link', { name: 'Release notes' })).toBeNull();
  });

  it('shows "could not check" for a check_failed verdict, never "up to date"', async () => {
    routeApi({
      latest: jsonResponse({
        ...RELEASE, status: 'check_failed', update_available: false, latest_version: null,
        release_url: null, failure_reason: 'unreachable',
      }),
    });
    render(<AdminStats />);

    expect(await screen.findByTestId('latest-release-failed')).toBeInTheDocument();
    expect(screen.getByText('0.2.40')).toBeInTheDocument();
    expect(screen.queryByText('Up to date')).toBeNull();
    expect(screen.queryByText('Update available')).toBeNull();
  });

  it('shows a short message when the request fails, and the page still works', async () => {
    routeApi({ latest: new Error('offline') });
    render(<AdminStats />);

    expect(await screen.findByTestId('latest-release-failed')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getByText('8.3.10')).toBeInTheDocument();
    });
    expect(screen.queryByTestId('stats-fetch-error')).not.toBeInTheDocument();
    expect(consoleError).not.toHaveBeenCalled();
  });

  it('treats a server error the same as a failed request', async () => {
    routeApi({ latest: jsonResponse({ error: 'boom' }, false, 500) });
    render(<AdminStats />);

    expect(await screen.findByTestId('latest-release-failed')).toBeInTheDocument();
  });

  describe('before you update (pre-flight)', () => {
    const PREFLIGHT = {
      status: 'ready',
      current_version: '0.2.40',
      target_version: '0.2.41',
      target_source: 'requested',
      release_status: null,
      release_url: null,
      published_at: null,
      deployment: 'image',
      quarantine_count: 2,
      sdk_checked: false,
      runbook: 'docs/wiki/Core-Update.md',
      plugins: [
        {
          name: 'Elmak', version: '1.0.0', core_constraint: '^0.1', currently_loaded: true,
          verdict: 'quarantined', cause: 'core_constraint', depends_on: null, reason: 'x',
        },
        {
          name: 'ElmakReports', version: '1.0.0', core_constraint: '', currently_loaded: true,
          verdict: 'quarantined', cause: 'dependency', depends_on: 'Elmak', reason: 'x',
        },
        {
          name: 'Glossary', version: '1.0.0', core_constraint: '', currently_loaded: true,
          verdict: 'unaffected', cause: null, depends_on: null, reason: null,
        },
        {
          name: 'AlreadyOff', version: '1.0.0', core_constraint: '^0.1', currently_loaded: false,
          verdict: 'quarantined', cause: 'core_constraint', depends_on: null, reason: 'x',
        },
      ],
    };

    it('asks about the version the card shows and lists the plugins it would stop', async () => {
      routeApi({ latest: jsonResponse(RELEASE), preflight: jsonResponse(PREFLIGHT) });
      render(<AdminStats />);

      expect(await screen.findByTestId('update-preflight-plugins')).toBeInTheDocument();
      expect(screen.getByText('Before you update')).toBeInTheDocument();
      expect(screen.getByText('Version 0.2.41 will stop these plugins from loading:')).toBeInTheDocument();
      expect(screen.getByText('Elmak')).toBeInTheDocument();
      expect(screen.getByText(/Works with core \^0\.1 only/)).toBeInTheDocument();
      expect(screen.getByText(/Needs Elmak, which will also stop/)).toBeInTheDocument();
      // Unaffected, and already not loading, are not "stopped by the update".
      expect(screen.queryByText('Glossary')).toBeNull();
      expect(screen.queryByText('AlreadyOff')).toBeNull();
      expect(screen.getByText(/runs the published images/)).toBeInTheDocument();

      const preflightCall = mockApiClient.mock.calls.find(([url]) => String(url).includes('/platform/version/preflight'));
      expect(String(preflightCall?.[0])).toContain('target=0.2.41');
    });

    it('says plainly when no plugin would stop, and what a source checkout involves', async () => {
      routeApi({
        latest: jsonResponse(RELEASE),
        preflight: jsonResponse({
          ...PREFLIGHT, deployment: 'source', quarantine_count: 0,
          plugins: [PREFLIGHT.plugins[2]],
        }),
      });
      render(<AdminStats />);

      expect(await screen.findByTestId('update-preflight-clear')).toBeInTheDocument();
      expect(screen.getByText(/rebuild the web app/)).toBeInTheDocument();
      expect(screen.getByText(/plugin toolkit can only be checked once/)).toBeInTheDocument();
    });

    it('is not asked for when there is no update', async () => {
      routeApi({
        latest: jsonResponse({ ...RELEASE, status: 'up_to_date', update_available: false, latest_version: '0.2.40' }),
        preflight: jsonResponse(PREFLIGHT),
      });
      render(<AdminStats />);

      await screen.findByText('Up to date');
      expect(screen.queryByTestId('update-preflight')).toBeNull();
      expect(mockApiClient.mock.calls.some(([url]) => String(url).includes('/preflight'))).toBe(false);
    });

    it('shows nothing extra when the pre-flight fails, and the card still works', async () => {
      routeApi({ latest: jsonResponse(RELEASE), preflight: new Error('offline') });
      render(<AdminStats />);

      expect(await screen.findByText('Update available')).toBeInTheDocument();
      await waitFor(() => {
        expect(mockApiClient.mock.calls.some(([url]) => String(url).includes('/preflight'))).toBe(true);
      });
      expect(screen.queryByTestId('update-preflight')).toBeNull();
      expect(consoleError).not.toHaveBeenCalled();
    });
  });

  it('shows no card at all to someone the endpoint refuses', async () => {
    routeApi({});
    render(<AdminStats />);

    await screen.findByText('Core version');
    await waitFor(() => {
      expect(screen.getByText('8.3.10')).toBeInTheDocument();
    });
    expect(screen.queryByTestId('latest-release')).toBeNull();
    expect(screen.queryByText('Latest release')).toBeNull();
  });
});
