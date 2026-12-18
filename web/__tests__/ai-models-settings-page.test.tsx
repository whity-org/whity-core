import React from 'react';
import { render, screen, waitFor, fireEvent } from '@testing-library/react';

/**
 * Settings › AI models (WHIT-1631). Keys are write-only: the page only ever
 * learns whether one is stored and its last four characters, sends a typed key
 * once and clears the box. The system workspace sets the operator's keys and
 * sharing; any other workspace its own keys.
 */

const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {},
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast }),
}));

const hasPermission = jest.fn<boolean, [string]>();
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ loading: false, permissions: [], hasPermission }),
}));

let mockTenantId = 0;
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 1, email: 'amro@example.com', role: 'admin', tenant_id: mockTenantId } }),
}));

import AiModelsSettingsPage from '@/app/(protected)/admin/settings/ai-models/page';

const MODELS = { best: 'claude-opus-5-5', balanced: 'claude-sonnet-5-5', fast: 'claude-haiku-5-5' };

function json(body: unknown, status = 200) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) });
}

function operatorStatus(overrides: Record<string, unknown> = {}) {
  return {
    data: {
      providers: [
        { id: 'anthropic', name: 'Anthropic (Claude)', has_key: true, last4: 'AbCd', source: 'instance', models: MODELS },
        { id: 'google', name: 'Google (Gemini)', has_key: false, last4: null, source: null, models: null },
      ],
      local_runner: false,
      share_with_workspaces: false,
      ...overrides,
    },
  };
}

beforeEach(() => {
  mockApiFetch.mockReset();
  addToast.mockReset();
  hasPermission.mockReturnValue(true);
  mockTenantId = 0;
});

test('the operator sees the last four characters, never a key', async () => {
  mockApiFetch.mockImplementation(() => json(operatorStatus()));
  render(<AiModelsSettingsPage />);

  expect(await screen.findByTestId('ai-models-status-anthropic')).toHaveTextContent('Key ends in AbCd');
  expect(screen.getByTestId('ai-models-status-google')).toHaveTextContent('No key');
  expect(mockApiFetch).toHaveBeenCalledWith('/api/v1/settings/ai');
  expect(screen.getByTestId('ai-models-share')).toBeInTheDocument();
});

test('saving sends the typed key once and clears the box', async () => {
  mockApiFetch.mockImplementation((url: string, init?: RequestInit) => {
    if (init?.method === 'PUT') return json({ data: {} });
    return json(operatorStatus());
  });
  render(<AiModelsSettingsPage />);

  const box = (await screen.findByLabelText('API key')) as HTMLInputElement;
  fireEvent.change(box, { target: { value: '  AIzaTEST-not-a-real-key-000000  ' } });
  fireEvent.click(screen.getByTestId('ai-models-save-google'));

  await waitFor(() =>
    expect(mockApiFetch).toHaveBeenCalledWith(
      '/api/v1/settings/ai/keys/google',
      expect.objectContaining({ method: 'PUT', body: JSON.stringify({ key: 'AIzaTEST-not-a-real-key-000000' }) })
    )
  );
  await waitFor(() => expect(box.value).toBe(''));
});

test('a rejected key says so in plain words', async () => {
  mockApiFetch.mockImplementation((url: string) => {
    if (url.endsWith('/test')) return json({ data: { ok: false, reason: 'key_rejected', message: 'x' } });
    return json(operatorStatus());
  });
  render(<AiModelsSettingsPage />);

  fireEvent.click(await screen.findByTestId('ai-models-test-anthropic'));
  expect(await screen.findByTestId('ai-models-result-anthropic')).toHaveTextContent('did not accept this key');
});

test('a workspace uses its own routes and sees its usage', async () => {
  mockTenantId = 7;
  mockApiFetch.mockImplementation(() =>
    json({
      data: {
        providers: [
          { id: 'anthropic', name: 'Anthropic (Claude)', has_key: false, last4: null, source: null, models: MODELS, in_use: 'instance' },
          { id: 'google', name: 'Google (Gemini)', has_key: false, last4: null, source: null, models: null, in_use: null },
        ],
        default_provider: null,
        usage: [{ provider: 'anthropic', model: 'claude-sonnet-5-5', calls: 3, input_tokens: 120, output_tokens: 45 }],
      },
    })
  );
  render(<AiModelsSettingsPage />);

  expect(await screen.findByTestId('ai-models-status-anthropic')).toHaveTextContent('Using the server’s key');
  expect(mockApiFetch).toHaveBeenCalledWith('/api/v1/workspace/ai');
  expect(screen.queryByTestId('ai-models-share')).not.toBeInTheDocument();
  expect(screen.getByTestId('ai-models-usage-card')).toHaveTextContent('claude-sonnet-5-5');
});

test('without settings:manage the page is refused', () => {
  hasPermission.mockReturnValue(false);
  render(<AiModelsSettingsPage />);
  expect(mockApiFetch).not.toHaveBeenCalled();
});
