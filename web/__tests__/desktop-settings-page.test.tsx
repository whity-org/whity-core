/** WHIT-1699: Settings › Desktop app, where each desktop module starts. */

import React from 'react';
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));

let mockCanWrite = true;
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission: (c: string) => c !== 'settings:write' || mockCanWrite, loading: false }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'ar',
  useTranslation: () => (_key: string, fallback: string, values?: Record<string, string>) =>
    fallback.replace(/\{(\w+)\}/g, (_m: string, name: string) => values?.[name] ?? ''),
}));

jest.mock('@/components/admin/admin-header', () => ({
  AdminHeader: ({ title }: { title: string }) => <h1>{title}</h1>,
}));

import DesktopSettingsPage from '@/app/(protected)/admin/settings/desktop/page';

function json(body: unknown, status = 200): Response {
  return { ok: status < 400, status, json: async () => body } as unknown as Response;
}

const MODULES = [
  { name: 'FrontDesk', label: { en: 'Front desk', ar: 'الاستقبال' }, start: null },
  { name: 'Labels', label: { en: 'Labels', ar: 'الملصقات' }, start: 'off' },
];

function serve(modules: unknown[], putStatus = 200) {
  mockApiClient.mockImplementation(async (_url: string, init?: RequestInit) =>
    init?.method === 'PUT' ? json({ data: { modules } }, putStatus) : json({ data: { modules } })
  );
}

const putBody = () => {
  const call = mockApiClient.mock.calls.find(([, init]) => init?.method === 'PUT');
  return call ? JSON.parse(String(call[1].body)) : null;
};

beforeEach(() => {
  mockApiClient.mockReset();
  addToast.mockReset();
  mockCanWrite = true;
});

it('shows Ask first for a module nobody set, and sends only what changed', async () => {
  serve(MODULES);
  render(<DesktopSettingsPage />);
  const row = await screen.findByTestId('desktop-module-FrontDesk');
  expect(row).toHaveTextContent('الاستقبال');
  expect(within(row).getByText('Ask first').closest('button')).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(within(row).getByText('Allowed'));
  fireEvent.click(await screen.findByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith('Desktop app settings saved', 'success'));
  expect(putBody()).toEqual({ modules: { FrontDesk: 'allowed' } });
});

it('says so when saving fails and keeps the change', async () => {
  serve(MODULES, 500);
  render(<DesktopSettingsPage />);
  const row = await screen.findByTestId('desktop-module-Labels');
  fireEvent.click(within(row).getByText('Allowed'));
  fireEvent.click(await screen.findByRole('button', { name: 'Save changes' }));
  expect(await screen.findByText('The settings weren’t saved. Try again.')).toBeInTheDocument();
  expect(within(row).getByText('Allowed').closest('button')).toHaveAttribute('aria-pressed', 'true');
});

it('is read-only without settings:write', async () => {
  mockCanWrite = false;
  serve(MODULES);
  render(<DesktopSettingsPage />);
  const row = await screen.findByTestId('desktop-module-Labels');
  for (const button of within(row).getAllByRole('button')) expect(button).toBeDisabled();
});

it('says when the workspace has no desktop modules', async () => {
  serve([]);
  render(<DesktopSettingsPage />);
  expect(await screen.findByText(/No plugin in this workspace has a desktop module yet/)).toBeInTheDocument();
});
