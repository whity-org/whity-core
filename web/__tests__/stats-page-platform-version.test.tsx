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
function routeApi(handlers: { stats?: unknown; platform?: unknown; renderer?: unknown; latest?: unknown }) {
  mockApiClient.mockImplementation((url: string) => {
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
      screen.getByText('The document renderer is version 0.2.3 but this app is 0.2.4. Run the render image at the app tag.')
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
