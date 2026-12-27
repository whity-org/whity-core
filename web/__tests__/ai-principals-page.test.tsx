/**
 * Connected AI apps: anyone signed in sees and manages their own connections
 * (`/api/mcp/tokens`); only a holder of `mcp:tokens:manage` also gets the
 * list of everyone's (`/api/admin/mcp/tokens`) as a tab.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import AiPrincipalsPage from '@/app/(protected)/admin/ai-principals/page';

// The MCP routes are not in the spec, so they go through `apiFetch`; users go through the typed client.
const mockApiFetch = jest.fn();
const mockGet = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => mockGet(...a) },
  apiFetch: (...a: unknown[]) => mockApiFetch(...a),
}));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 7 } }),
}));
const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockAddToast }) }));
let mockManage = false;
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => mockManage }) }));
jest.mock('next/link', () => ({
  __esModule: true,
  default: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));
// The wizard has its own tests.
jest.mock('@/app/(protected)/admin/ai-principals/connect-wizard', () => ({ ConnectWizard: () => null }));

function json(body: unknown, status = 200): Response {
  return { ok: status < 300, status, json: async () => body } as Response;
}

const OWN = {
  jti: 'j-own',
  name: 'My Cursor',
  principal_kind: 'mcp-client',
  scope: ['tools:call', 'resources:read', 'prompts:read'],
  expires_at: '2027-01-01T00:00:00Z',
  created_at: '2026-11-01T00:00:00Z',
  last_used_at: null,
};

function signedInApp(more: object = {}) {
  return {
    id: 3, name: 'Claude', kind: 'oauth', personId: 7, lastUsedAt: '2026-12-01T00:00:00Z', revokedAt: null, revokedBy: null, isKey: false, canAllow: false, asksFirst: false, ...more,
  };
}

function api(calls: string[], { own = {}, required = false, apps = [] as object[] } = {}) {
  mockGet.mockImplementation(async (path: string) => {
    calls.push(`GET ${path}`);
    if (path === '/api/v1/users') {
      return {
        data: { data: [{ id: 9, name: 'Rana Haddad' }], pagination: { page: 1, perPage: 100, total: 1, totalPages: 1 } },
        response: new Response(null, { status: 200 }),
      };
    }
    throw new Error(`unexpected request ${path}`);
  });
  mockApiFetch.mockImplementation(async (path: string, init?: RequestInit) => {
    calls.push(`${init?.method ?? 'GET'} ${path}`);
    if (/^\/api\/v1\/(admin\/)?mcp\/apps$/.test(path)) return json({ apps });
    if (path === '/api/v1/mcp/tokens') return json({ tokens: [{ ...OWN, ...own }], ask_first_required: required });
    if (path === '/api/v1/admin/mcp/ask-first') return json({ required: init?.method === 'PUT' ? true : required });
    if (init?.method === 'PATCH') {
      calls.push(String(init.body));
      return json({});
    }
    if (path.startsWith('/api/v1/mcp/apps/3')) return json({});
    if (path === '/api/v1/mcp/tokens/j-own' && init?.method === 'DELETE') return { ok: true, status: 204, json: async () => ({}) } as Response;
    if (path.startsWith('/api/v1/admin/mcp/tokens')) {
      return json({
        data: [{ id: 1, jti: 'j-other', userId: 9, tenantId: 1, name: 'Their Claude', principalKind: 'mcp-client', scope: [], expiresAt: null, createdAt: null, lastUsedAt: null }],
        pagination: { page: 1, perPage: 100, total: 1, totalPages: 1 },
      });
    }
    throw new Error(`unexpected request ${path}`);
  });
}

beforeEach(() => {
  mockApiFetch.mockReset();
  mockGet.mockReset();
  mockAddToast.mockReset();
  mockManage = false;
});

describe('Connected AI apps', () => {
  it('shows a member their own connections without asking for anyone else’s', async () => {
    const calls: string[] = [];
    api(calls);
    render(<AiPrincipalsPage />);

    expect(await screen.findByText('My Cursor')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Connect an AI app' })).toBeInTheDocument();
    expect(screen.queryByRole('tab', { name: /Everyone/ })).not.toBeInTheDocument();
    expect(calls.some((call) => call.includes('/admin/') || call.includes('/users'))).toBe(false);
  });

  it('disconnects a member’s own app through their own route, after asking', async () => {
    const calls: string[] = [];
    api(calls);
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    await screen.findByText('My Cursor');
    await user.click(screen.getByRole('button', { name: 'More actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Disconnect' }));
    expect(calls).not.toContain('DELETE /api/v1/mcp/tokens/j-own');
    await user.click(await screen.findByRole('button', { name: 'Disconnect app' }));

    await waitFor(() => expect(calls).toContain('DELETE /api/v1/mcp/tokens/j-own'));
  });

  it('lets a removed app in again, and asks before removing one', async () => {
    const calls: string[] = [];
    api(calls, { apps: [signedInApp({ revokedAt: '2026-12-02T00:00:00Z', revokedBy: 'owner', canAllow: true })] });
    const user = userEvent.setup();
    const { unmount } = render(<AiPrincipalsPage />);
    await user.click(await screen.findByRole('button', { name: 'Allow again' }));
    await waitFor(() => expect(calls).toContain('POST /api/v1/mcp/apps/3/allow'));
    unmount();

    api(calls, { apps: [signedInApp(), signedInApp({ id: 4, name: 'By key', isKey: true })] });
    render(<AiPrincipalsPage />);
    await user.click(await screen.findByRole('button', { name: 'Remove access' }));
    expect(calls).not.toContain('DELETE /api/v1/mcp/apps/3');
    expect(screen.queryByText('By key')).not.toBeInTheDocument();
    await user.click(await screen.findByRole('button', { name: 'Remove access' }));
    await waitFor(() => expect(calls).toContain('DELETE /api/v1/mcp/apps/3'));
  });

  it('says who can let in an app an administrator removed', async () => {
    api([], { apps: [signedInApp({ revokedAt: '2026-12-02T00:00:00Z', revokedBy: 'admin' })] });
    render(<AiPrincipalsPage />);
    expect(await screen.findByText('Removed by an administrator. Ask them to allow it again.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Allow again' })).not.toBeInTheDocument();
  });

  it('gives someone who manages connections a tab for everyone’s, with names', async () => {
    mockManage = true;
    const calls: string[] = [];
    api(calls);
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    await screen.findByText('My Cursor');
    await user.click(screen.getByRole('tab', { name: /Everyone/ }));

    expect(await screen.findByText('Their Claude')).toBeInTheDocument();
    expect(await screen.findByText('Rana Haddad')).toBeInTheDocument();
  });

  it('marks an app that doesn’t ask first, and one button makes it ask', async () => {
    const calls: string[] = [];
    api(calls, { own: { principal_kind: 'user', asks_first: true }, apps: [signedInApp(), signedInApp({ id: 5, name: 'Gone', revokedAt: '2026-12-02T00:00:00Z', revokedBy: 'owner' })] });
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    expect(await screen.findByText('Claude')).toBeInTheDocument();
    // A removed app has nothing to ask about.
    expect(screen.getByText('Gone')).toBeInTheDocument();
    expect(screen.getByText('Asks first')).toBeInTheDocument();
    expect(screen.getByText('Doesn’t ask first')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Make it ask first' }));

    await waitFor(() => expect(calls).toContain('PATCH /api/v1/mcp/apps/3'));
    expect(calls).toContain('{"asksFirst":true}');
  });

  it('stops asking only after the person confirms', async () => {
    const calls: string[] = [];
    api(calls, { own: { asks_first: true } });
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    await screen.findByText('My Cursor');
    await user.click(screen.getByRole('button', { name: 'More actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Stop asking me first' }));
    expect(calls.some((call) => call.startsWith('PATCH'))).toBe(false);
    await user.click(await screen.findByRole('button', { name: 'Stop asking me' }));

    await waitFor(() => expect(calls).toContain('PATCH /api/v1/mcp/tokens/j-own/ask-first'));
    expect(calls).toContain('{"asksFirst":false}');
  });

  it('stops an app that signed in from asking only after the person confirms, and only their own', async () => {
    mockManage = true;
    const calls: string[] = [];
    api(calls, { apps: [signedInApp({ asksFirst: true }), signedInApp({ id: 5, name: 'ChatGPT', personId: 9, asksFirst: false })] });
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    await user.click(await screen.findByRole('tab', { name: /Everyone/ }));
    expect(await screen.findByText('ChatGPT')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Make it ask first' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Stop asking me first' }));
    expect(calls.some((call) => call.startsWith('PATCH'))).toBe(false);
    await user.click(await screen.findByRole('button', { name: 'Stop asking me' }));
    await waitFor(() => expect(calls).toContain('PATCH /api/v1/mcp/apps/3'));
    expect(calls).toContain('{"asksFirst":false}');
  });

  it('offers no way to stop asking where the workspace requires it', async () => {
    api([], { own: { asks_first: false }, required: true });
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    expect(await screen.findByText('Asks first')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'More actions' }));
    expect(screen.queryByRole('menuitem', { name: 'Stop asking me first' })).not.toBeInTheDocument();
  });

  it('lets someone who manages connections require it of every app', async () => {
    mockManage = true;
    const calls: string[] = [];
    api(calls);
    const user = userEvent.setup();
    render(<AiPrincipalsPage />);

    await screen.findByText('My Cursor');
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
    await user.click(screen.getByRole('tab', { name: /Everyone/ }));
    await user.click(await screen.findByRole('switch', { name: /Every AI app must ask first/ }));

    await waitFor(() => expect(calls).toContain('PUT /api/v1/admin/mcp/ask-first'));
  });
});
