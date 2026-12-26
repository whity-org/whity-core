/**
 * WHIT-2124: letting people create their own workspaces shows "Create
 * workspace" in the menu at once, without a reload, and hides it again when
 * the setting is switched off. A save that failed changes nothing.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true, loading: false }) }));
const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockAddToast }) }));
const mockAuth = { user: { id: 7, tenant_id: 0 }, memberships: [{ tenant_id: 0, kind: 'staff' }] };
jest.mock('@/lib/auth-context', () => ({ useAuth: () => mockAuth }));
jest.mock('@/components/admin/admin-header', () => ({ AdminHeader: ({ title }: { title: string }) => <h1>{title}</h1> }));

import SignupSettingsPage from '@/app/(protected)/admin/settings/signup/page';
import { useCanOfferWorkspaceCreate } from '@/lib/use-workspace-create';

const KEY = 'workspaces.self_create_enabled';
let stored = 'false';
let refuse = false;

function json(status: number, body: unknown) {
  return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

function Menu() {
  return <nav>{useCanOfferWorkspaceCreate() ? 'Create workspace' : 'Only your workspaces'}</nav>;
}

beforeEach(() => {
  stored = 'false';
  refuse = false;
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (url.startsWith('/api/v1/workspaces/new')) {
      return json(200, { data: { allowed: stored === 'true', reason: stored === 'true' ? null : 'disabled' } });
    }
    if (init?.method === 'PATCH') {
      if (refuse) return json(422, { error: 'No' });
      stored = JSON.parse(String(init.body)).settings[KEY];
      return json(200, { data: {} });
    }
    return json(200, {
      data: {
        global: { [KEY]: stored },
        registry: [{ key: KEY, type: 'bool', default: 'false', tenantOverridable: false, label: KEY, description: '' }],
      },
    });
  });
});

async function flipAndSave() {
  fireEvent.click(await screen.findByRole('switch'));
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: /save sign-up settings/i }));
  });
}

test('the menu follows the setting without a reload', async () => {
  render(<><Menu /><SignupSettingsPage /></>);
  await screen.findByRole('switch');
  expect(screen.getByRole('navigation')).toHaveTextContent('Only your workspaces');

  await flipAndSave();
  await waitFor(() => expect(screen.getByRole('navigation')).toHaveTextContent('Create workspace'));

  await flipAndSave();
  await waitFor(() => expect(screen.getByRole('navigation')).toHaveTextContent('Only your workspaces'));
});

test('a save that was refused asks for nothing new', async () => {
  render(<><Menu /><SignupSettingsPage /></>);
  await screen.findByRole('switch');
  const asked = () => mockApiClient.mock.calls.filter(([url]) => String(url).startsWith('/api/v1/workspaces/new')).length;
  const before = asked();
  refuse = true;
  await flipAndSave();
  expect(asked()).toBe(before);
});
