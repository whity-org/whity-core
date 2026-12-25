/**
 * The "Connect an AI app" wizard (WHIT-697): pick an app, pick what it may do,
 * get its setup, and see it connect.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ConnectWizard } from '@/app/(protected)/admin/ai-principals/connect-wizard';
import type { McpConnectInfo } from '@/app/(protected)/admin/ai-principals/types';

const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ apiClient: mockApiClient }),
}));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast: mockAddToast }),
}));

const INFO: McpConnectInfo = {
  endpoint: 'https://api.acme.test/mcp',
  serverEnabled: true,
  tenantEnabled: true,
  presets: {
    everything: ['tools:call', 'resources:read', 'prompts:read'],
    readOnly: ['tools:call', 'resources:read', 'prompts:read', 'users:read'],
  },
  areas: [{ area: 'users', permissions: ['users:manage', 'users:read'] }],
};
const TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJqdGkiOiJqLTEifQ.sig';

function json(body: unknown, status = 200): Response {
  return { ok: status < 300, status, json: async () => body } as Response;
}

/** A fake API. `used` flips the issued token to "last used" for the poll. */
function api(info: McpConnectInfo = INFO, toolCount: number | null = null) {
  const state = { used: false, signedIn: false, signedInAll: false, previews: [] as string[][], issued: [] as unknown[], revoked: [] as string[], polls: 0 };
  mockApiClient.mockImplementation(async (path: string, init?: RequestInit) => {
    if (path === '/api/v1/mcp/connect') return json(info);
    if (path === '/api/v1/mcp/connect/preview') {
      const scope = (JSON.parse(String(init?.body)) as { scope: string[] }).scope;
      state.previews.push(scope);
      if (toolCount !== null) {
        return json({ tools: Array.from({ length: toolCount }, (_, i) => ({ name: `tool_${i}`, description: `Tool ${i}` })) });
      }
      return json({
        tools: scope.includes('users:read') && !scope.includes('users:*')
          ? [{ name: 'get_api_users', description: 'List users' }]
          : [
              { name: 'get_api_users', description: 'List users' },
              { name: 'delete_api_users_id', description: 'Delete a user' },
            ],
      });
    }
    if (path === '/api/v1/mcp/connect/sign-ins/gemini') {
      return json({
        workspaces: [
          { id: 3, name: 'Example Bakery', count: 4 },
          { id: 7, name: 'Olive Grove', count: state.signedIn ? 1 : 0 },
        ],
        all: state.signedInAll ? 3 : 2,
      });
    }
    if (path === '/api/v1/mcp/tokens' && init?.method === 'POST') {
      state.issued.push(JSON.parse(String(init.body)));
      return json({ jti: 'j-1', token: TOKEN, name: 'Claude Code', scope: [], expires_at: '2027-01-26T00:00:00Z' }, 201);
    }
    if (path.startsWith('/api/v1/mcp/tokens/') && init?.method === 'DELETE') {
      state.revoked.push(decodeURIComponent(path.slice('/api/v1/mcp/tokens/'.length)));
      return { ok: true, status: 204, json: async () => ({}) } as Response;
    }
    if (path === '/api/v1/mcp/tokens') {
      state.polls += 1;
      return json({ tokens: [{ jti: 'j-1', name: 'Claude Code', last_used_at: state.used ? '2026-10-28 10:00:00' : null }] });
    }
    throw new Error(`unexpected request ${path}`);
  });
  return state;
}

function renderWizard(renew: { jti: string; name: string; scope: string[]; asksFirst?: boolean } | null = null, initialApp: 'gemini' | null = null) {
  const onConnected = jest.fn();
  const { unmount } = render(<ConnectWizard isOpen onOpenChange={jest.fn()} onConnected={onConnected} renew={renew} initialApp={initialApp} />);
  return { onConnected, unmount };
}

beforeEach(() => {
  mockApiClient.mockReset();
  mockAddToast.mockReset();
});

describe('ConnectWizard', () => {
  it('walks from app to setup, then shows Connected once the app calls', async () => {
    const state = api();
    const user = userEvent.setup();
    const { onConnected } = renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Claude Code' }));
    expect(await screen.findByText('Actions the app will be able to use: 2. For example:')).toBeInTheDocument();
    expect(state.previews[0]).toEqual(INFO.presets.everything);

    await user.click(screen.getByRole('radio', { name: /Read only/ }));
    expect(await screen.findByText('Actions the app will be able to use: 1. For example:')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Create connection' }));

    expect(state.issued).toEqual([{ name: 'Claude Code', scope: INFO.presets.readOnly, asksFirst: true }]);
    expect(onConnected).toHaveBeenCalled();
    expect(
      await screen.findByText(
        `claude mcp add --transport http claude-code "https://api.acme.test/mcp" --header "Authorization: Bearer ${TOKEN}"`
      )
    ).toBeInTheDocument();
    expect(screen.getByText('Waiting for Claude Code to connect…')).toBeInTheDocument();

    state.used = true;
    expect(await screen.findByText('Connected', {}, { timeout: 5000 })).toBeInTheDocument();
  }, 15_000);

  it('asks before changing anything unless the person chooses otherwise', async () => {
    const state = api();
    const user = userEvent.setup();
    renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Claude Code' }));
    expect(await screen.findByRole('radio', { name: /Ask me before changing anything/ })).toBeChecked();
    await user.click(screen.getByRole('radio', { name: /Change things without asking me/ }));
    await user.click(screen.getByRole('button', { name: 'Create connection' }));

    await waitFor(() => expect(state.issued).toEqual([{ name: 'Claude Code', scope: INFO.presets.everything, asksFirst: false }]));
  });

  it('offers no choice where the workspace makes every app ask', async () => {
    const state = api({ ...INFO, askFirstRequired: true });
    const user = userEvent.setup();
    renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Claude Code' }));
    expect(await screen.findByText(/This workspace requires that of every AI app/)).toBeInTheDocument();
    expect(screen.queryByRole('radio', { name: /without asking me/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Create connection' }));

    await waitFor(() => expect(state.issued).toEqual([{ name: 'Claude Code', scope: INFO.presets.everything, asksFirst: true }]));
  });

  it('keeps the choice of a connection it renews', async () => {
    const state = api();
    const user = userEvent.setup();
    renderWizard({ jti: 'old-jti', name: 'Work laptop', scope: ['tools:call'], asksFirst: false });

    await user.click(await screen.findByRole('button', { name: 'Cursor' }));
    await waitFor(() => expect(state.issued).toEqual([{ name: 'Work laptop', scope: ['tools:call'], asksFirst: false }]));
  });

  it('renews with the same name and scope, and revokes the old key only once the new one connects', async () => {
    const state = api();
    const user = userEvent.setup();
    renderWizard({ jti: 'old-jti', name: 'Work laptop', scope: ['tools:call', 'users:read'] });

    expect(await screen.findByText('Renew Work laptop')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Cursor' }));

    await waitFor(() => expect(state.issued).toEqual([{ name: 'Work laptop', scope: ['tools:call', 'users:read'], asksFirst: true }]));
    expect(state.previews).toEqual([]);
    expect(await screen.findByText('Waiting for Cursor to connect…')).toBeInTheDocument();
    // Let a poll see the new key still unused: nothing may be revoked yet.
    await waitFor(() => expect(state.polls).toBeGreaterThan(0), { timeout: 5000 });
    expect(state.revoked).toEqual([]);
    expect(screen.queryByText('Connected')).not.toBeInTheDocument();

    state.used = true;
    expect(await screen.findByText('The old key has been turned off.', {}, { timeout: 5000 })).toBeInTheDocument();
    expect(state.revoked).toEqual(['old-jti']);
  }, 15_000);

  it('connects to the plain endpoint, which searches for actions, by default', async () => {
    api(INFO, 50);
    const user = userEvent.setup();
    renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Cursor' }));
    expect(await screen.findByRole('checkbox', { name: /every action at once/ })).not.toBeChecked();
    // Cursor is reported to drop tools past 40; this access exposes 50.
    expect(screen.getByText(/Not recommended: Cursor works best/)).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Create connection' }));
    expect(await screen.findByText(/"url": "https:\/\/api\.acme\.test\/mcp"/)).toBeInTheDocument();
    expect(screen.queryByText(/tools=/)).not.toBeInTheDocument();
  });

  it('loads every action when the user asks for it', async () => {
    api(INFO, 50);
    const user = userEvent.setup();
    renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Cursor' }));
    await user.click(await screen.findByRole('checkbox', { name: /every action at once/ }));
    await user.click(screen.getByRole('button', { name: 'Create connection' }));

    expect(await screen.findByText(/"url": "https:\/\/api\.acme\.test\/mcp\?tools=full"/)).toBeInTheDocument();
  });

  it('offers sign-in-only apps as coming, not as choices', async () => {
    api();
    renderWizard();

    expect(await screen.findByRole('button', { name: /Claude\s*Coming soon/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /ChatGPT/ })).toBeDisabled();
  });

  it('walks through Gemini: copies the address, opens its page, and names the workspace once signed in', async () => {
    const state = api({ ...INFO, signIn: true });
    const user = userEvent.setup();
    const copied = jest.spyOn(navigator.clipboard, 'writeText');
    renderWizard();

    await waitFor(() => expect(screen.getByRole('button', { name: 'Gemini' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Gemini' }));

    const open = screen.getByRole('link', { name: 'Copy the address and open Gemini' });
    expect(open).toHaveAttribute('href', 'https://gemini.google.com/apps');
    expect(open).toHaveAttribute('target', '_blank');
    await user.click(open);
    expect(copied).toHaveBeenCalledWith('https://api.acme.test/mcp');
    // No key is made, and sign-ins from before this opened don't count.
    expect(state.issued).toEqual([]);
    expect(screen.getByText('Waiting for Gemini to connect…')).toBeInTheDocument();

    state.signedIn = true;
    expect(await screen.findByText('Gemini is connected to Olive Grove', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Done' })).toBeInTheDocument();
  }, 15_000);

  it('says Gemini is connected to all your workspaces when it signed in for all of them', async () => {
    const state = api({ ...INFO, signIn: true });
    const user = userEvent.setup();
    renderWizard();

    await waitFor(() => expect(screen.getByRole('button', { name: 'Gemini' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Gemini' }));
    // Google lets custom apps be added only on the web, so the steps say where.
    expect(screen.getByText(/Do this on a computer/)).toBeInTheDocument();
    expect(screen.getByText(/Choose “All my workspaces”/)).toBeInTheDocument();
    expect(await screen.findByText('Waiting for Gemini to connect…')).toBeInTheDocument();

    state.signedInAll = true;
    expect(await screen.findByText('Gemini is connected to all your workspaces', {}, { timeout: 8000 })).toBeInTheDocument();
    expect(screen.getByText(/ask it to list your workspaces/)).toBeInTheDocument();
  }, 15_000);

  it('opens on Gemini from a link, but not where sign-in is off', async () => {
    api({ ...INFO, signIn: true });
    const { unmount } = renderWizard(null, 'gemini');
    expect(await screen.findByRole('link', { name: 'Copy the address and open Gemini' })).toBeInTheDocument();
    unmount();

    api(INFO);
    renderWizard(null, 'gemini');
    expect(await screen.findByRole('button', { name: /Gemini\s*Sign-in is not set up/ })).toBeDisabled();
    expect(screen.queryByRole('link', { name: /open Gemini/ })).not.toBeInTheDocument();
  });

  it('leaves Gemini out of a renewal, which replaces a key', async () => {
    api({ ...INFO, signIn: true });
    renderWizard({ jti: 'old-jti', name: 'Work laptop', scope: ['tools:call'] });

    expect(await screen.findByRole('button', { name: 'Cursor' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Gemini' })).not.toBeInTheDocument();
  });

  it('refuses a custom choice with no area, which would otherwise mean everything', async () => {
    api();
    const user = userEvent.setup();
    renderWizard();

    await user.click(await screen.findByRole('button', { name: 'Cursor' }));
    await user.click(screen.getByRole('radio', { name: /Choose areas/ }));

    expect(screen.getByText('Pick at least one area.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Create connection' })).toBeDisabled();
  });

  it('says in plain words when the server has MCP off, and blocks creating', async () => {
    api({ ...INFO, serverEnabled: false });
    const user = userEvent.setup();
    renderWizard();

    expect(await screen.findByText('AI apps are turned off on this server')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Cursor' }));
    expect(screen.getByRole('button', { name: 'Create connection' })).toBeDisabled();
  });

  it('points to settings when the organization has MCP off', async () => {
    api({ ...INFO, tenantEnabled: false });
    renderWizard();

    expect(await screen.findByText('AI apps are turned off for this organization')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open settings' })).toHaveAttribute('href', '/admin/settings');
  });

  it('warns when the server does not know its own address', async () => {
    api({ ...INFO, endpoint: null });
    renderWizard();

    expect(await screen.findByText(/APP_URL is not set/)).toBeInTheDocument();
  });
});
