/**
 * Settings › Printers (WHIT-2155).
 *
 * What would go wrong unnoticed: letting a computer in without its number being
 * shown, a printer going on with nobody allowed to use it, a second code ending
 * the first, and a page that says "printed" when only "sent" is known.
 */

import React, { act } from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, within } from '@testing-library/react';

jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string, params: Record<string, unknown> = {}) =>
    Object.entries(params).reduce((text, [name, value]) => text.replace(`{${name}}`, String(value)), fallback);
  return { useTranslation: () => t, useLanguageCode: () => 'en', useLanguageDirection: () => 'ltr' };
});
jest.mock('@whity/features/datetime', () => ({
  useDateDisplay: () => ({ hidden: false, date: (v: string | null) => v, dateTime: (v: string | null) => v, relative: () => 'just now' }),
}));
const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
let mockHeld: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => mockHeld.includes(p), loading: false }) }));
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ apiFetch: (...args: unknown[]) => mockApiFetch(...args) }));

import PrintersPage from '@/app/(protected)/admin/settings/printers/page';
import { positionFrom } from '@/app/(protected)/admin/settings/printers/label-fields';
import { stateText, USUAL_LABEL } from '@/app/(protected)/admin/settings/printers/printers-shared';

const printer = (over: Record<string, unknown> = {}) => ({
  id: 4, name: 'Counter', system_name: 'EPSON TM-T20III', kind: 'receipt', on: true, missing: false, role_ids: [2], max_copies: 10, ...over,
});
const computer = (over: Record<string, unknown> = {}) => ({
  id: 9, name: 'SHOP-PC', status: 'online', check_number: null, platform: 'windows', version: '0.1.0',
  last_seen_at: '2026-12-26T09:00:00Z', created_at: '2026-12-26T08:00:00Z', printers: [printer()], ...over,
});
const job = (over: Record<string, unknown> = {}) => ({
  id: 1, printer_id: 4, printer: 'Counter', computer: 'SHOP-PC', kind: 'test', copies: 1, state: 'sent', reason: null,
  created_at: '2026-12-26T09:00:00Z', ended_at: '2026-12-26T09:00:02Z', ...over,
});
const overview = (over: Record<string, unknown> = {}) => ({
  on: true, computers: [computer()], jobs: [], roles: [{ id: 2, name: 'Counter staff', can_print: true }, { id: 3, name: 'Helper', can_print: false }], ...over,
});

let answers: Record<string, { status?: number; code?: string; data?: unknown }>;
const calls = (method: string, path: string) =>
  mockApiFetch.mock.calls.filter(([p, init]) => p === `/api/v1/printing${path}` && ((init as RequestInit | undefined)?.method ?? 'GET') === method);
const sent = (method: string, path: string) => JSON.parse((calls(method, path)[0][1] as { body: string }).body) as Record<string, unknown>;

beforeEach(() => {
  mockHeld = ['printers:manage'];
  mockToast.mockReset();
  mockApiFetch.mockReset();
  mockApiFetch.mockImplementation((path: string, init?: RequestInit) => {
    const found = answers[`${init?.method ?? 'GET'} ${path.replace('/api/v1/printing', '')}`];
    const status = found === undefined ? 404 : (found.status ?? 200);
    return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve({ data: found?.data ?? null, details: { code: found?.code } }) });
  });
  window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
});

it('asks nothing of the server for someone who may not manage printers', async () => {
  mockHeld = [];
  answers = {};
  await act(async () => void render(<PrintersPage />));
  expect(mockApiFetch).not.toHaveBeenCalled();
  expect(screen.queryByTestId('printing-on')).not.toBeInTheDocument();
});

it('starts off, with no way to add a computer until it is on', async () => {
  answers = { 'GET ': { data: overview({ on: false, computers: [] }) }, 'PATCH ': { data: { on: true } } };
  render(<PrintersPage />);
  const on = await screen.findByTestId('printing-on');
  expect(screen.queryByTestId('add-computer')).not.toBeInTheDocument();
  await userEvent.click(on);
  expect(sent('PATCH', '')).toEqual({ on: true });
});

it('asks before turning printing off', async () => {
  answers = { 'GET ': { data: overview() }, 'PATCH ': { data: { on: false } } };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('printing-on'));
  expect(calls('PATCH', '')).toHaveLength(0);
  await userEvent.click(await screen.findByRole('button', { name: 'Turn off' }));
  await waitFor(() => expect(sent('PATCH', '')).toEqual({ on: false }));
});

it('makes one code per opening, and shows the line to run', async () => {
  answers = {
    'GET ': { data: overview({ computers: [] }) },
    'POST /codes': { data: { code: 'ABCDE-FGHJK', expires_at: new Date(Date.now() + 600_000).toISOString(), address: 'https://app.example.com/@bakery' } },
  };
  render(<React.StrictMode><PrintersPage /></React.StrictMode>);
  await userEvent.click(await screen.findByTestId('add-computer'));
  expect(await screen.findByTestId('pair-code')).toHaveTextContent('ABCDE-FGHJK');
  expect(screen.getByText('whity-runner pair https://app.example.com/@bakery')).toBeInTheDocument();
  expect(calls('POST', '/codes')).toHaveLength(1);
});

it('says when the code has run out instead of showing it', async () => {
  answers = {
    'GET ': { data: overview({ computers: [] }) },
    'POST /codes': { data: { code: 'ABCDE-FGHJK', expires_at: new Date(Date.now() - 1000).toISOString(), address: 'https://app.example.com/@bakery' } },
  };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('add-computer'));
  expect(await screen.findByText('This code has run out.')).toBeInTheDocument();
  expect(screen.queryByTestId('pair-code')).not.toBeInTheDocument();
});

it('shows the number to compare, and nothing of a waiting computer’s printers', async () => {
  answers = {
    'GET ': { data: overview({ computers: [computer({ status: 'waiting', check_number: '012345' })] }) },
    'POST /computers/9/approve': { data: {} },
    'DELETE /computers/9': { data: {} },
  };
  render(<PrintersPage />);
  expect(await screen.findByTestId('check-number')).toHaveTextContent('012 345');
  expect(screen.queryByTestId('printer-4')).not.toBeInTheDocument();
  await userEvent.click(screen.getByTestId('approve-9'));
  expect(calls('POST', '/computers/9/approve')).toHaveLength(1);
  await userEvent.click(screen.getByTestId('refuse-9'));
  expect(calls('DELETE', '/computers/9')).toHaveLength(1);
});

it('gives a printer to a plugin only when the admin chooses it', async () => {
  const plugins = [{ key: 'till', name: { en: 'Till', ar: 'الكاشير' } }, { key: 'stock', name: { en: 'Stock', ar: 'المخزون' } }];
  answers = { 'GET ': { data: overview({ plugins, computers: [computer({ printers: [printer({ plugins: ['stock'] })] })] }) }, 'PATCH /printers/4': { data: {} } };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('edit-4'));
  const list = within(await screen.findByTestId('printer-plugins'));
  expect(list.getByRole('checkbox', { name: 'Till' })).not.toBeChecked();
  await userEvent.click(list.getByRole('checkbox', { name: 'Till' }));
  await userEvent.click(list.getByRole('checkbox', { name: 'Stock' }));
  await userEvent.click(screen.getByTestId('printer-save'));
  await waitFor(() => expect(sent('PATCH', '/printers/4')).toMatchObject({ plugins: ['till'] }));
});

it('says nothing about plugins where none prints', async () => {
  answers = { 'GET ': { data: overview() }, 'PATCH /printers/4': { data: {} } };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('edit-4'));
  expect(screen.queryByTestId('printer-plugins')).not.toBeInTheDocument();
  await userEvent.click(await screen.findByTestId('printer-save'));
  await waitFor(() => expect(sent('PATCH', '/printers/4')).not.toHaveProperty('plugins'));
});

it('does not turn a printer on until it has a role, and warns about a role that can’t print', async () => {
  answers = { 'GET ': { data: overview({ computers: [computer({ printers: [printer({ name: null, on: false, role_ids: [] })] })] }) }, 'PATCH /printers/4': { data: {} } };
  render(<PrintersPage />);
  expect(await screen.findByTestId('edit-4')).toHaveTextContent('Set up');
  expect(screen.queryByTestId('test-4')).not.toBeInTheDocument();
  await userEvent.click(screen.getByTestId('edit-4'));
  const sheet = await screen.findByTestId('printer-sheet');
  expect(within(sheet).getByTestId('printer-save')).toBeDisabled();
  await userEvent.click(within(sheet).getByLabelText('Helper'));
  expect(within(sheet).getByText(/This role can’t print yet/)).toBeInTheDocument();
  await userEvent.click(within(sheet).getByTestId('printer-kind-label'));
  await userEvent.click(within(sheet).getByTestId('printer-save'));
  // The usual number of copies for labels, not the one for receipts.
  await waitFor(() => expect(sent('PATCH', '/printers/4')).toEqual({ name: 'EPSON TM-T20III', kind: 'label', on: true, role_ids: [3], max_copies: null, label: USUAL_LABEL }));
});

it('sends a test page with a key of its own, and not while one is under way', async () => {
  answers = { 'GET ': { data: overview() }, 'POST /printers/4/test': { status: 201, data: job({ state: 'waiting' }) } };
  const { unmount } = render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('test-4'));
  expect(String(sent('POST', '/printers/4/test').key).length).toBeGreaterThanOrEqual(8);
  unmount();

  answers['GET '] = { data: overview({ jobs: [job({ state: 'waiting', ended_at: null })], computers: [computer({ status: 'offline' })] }) };
  render(<PrintersPage />);
  expect(await screen.findByTestId('test-4')).toBeDisabled();
  expect(screen.getByText('Test print: waiting, the computer is offline')).toBeInTheDocument();
});

it('asks before removing a computer, and says so when it failed', async () => {
  answers = { 'GET ': { data: overview() }, 'DELETE /computers/9': { status: 500 } };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('remove-9'));
  expect(calls('DELETE', '/computers/9')).toHaveLength(0);
  await userEvent.click(await screen.findByRole('button', { name: 'Remove computer' }));
  await waitFor(() => expect(mockToast).toHaveBeenCalledWith('The computer wasn’t removed. Try again.', 'error'));
  expect(screen.getByTestId('computer-9')).toBeInTheDocument();
});

it('never says that something was printed for certain', () => {
  const t = (_key: string, fallback: string) => fallback;
  expect(stateText({ state: 'sent', reason: null }, t)).toBe('Sent to the printer');
  expect(stateText({ state: 'unknown', reason: 'no_answer' }, t)).toBe('May have printed. Check the printer.');
  expect(stateText({ state: 'failed', reason: 'something_new' }, t)).toBe('Not printed');
});

it('saves the size of the labels, and only sizes a printer can hold', async () => {
  answers = { 'GET ': { data: overview() }, 'PATCH /printers/4': { data: {} } };
  await act(async () => void render(<PrintersPage />));
  await userEvent.click(screen.getByTestId('edit-4'));
  expect(screen.queryByTestId('label-width_mm')).not.toBeInTheDocument();
  await userEvent.click(screen.getByTestId('printer-kind-label'));
  const type = async (field: string, text: string) => {
    await userEvent.clear(screen.getByTestId(field));
    await userEvent.type(screen.getByTestId(field), text);
  };
  await type('label-width_mm', '300');
  expect(screen.getByText('From 10 to 120.')).toBeInTheDocument();
  expect(screen.getByTestId('printer-save')).toBeDisabled();
  await type('label-width_mm', '57.5');
  await userEvent.click(screen.getByTestId('label-between-nothing'));
  expect(screen.queryByTestId('label-between_mm')).not.toBeInTheDocument();
  await userEvent.click(screen.getByTestId('printer-save'));
  expect(sent('PATCH', '/printers/4')).toMatchObject({
    kind: 'label', max_copies: null,
    label: { width_mm: 57.5, height_mm: 30, print_width_mm: 76, move_right_mm: 0, move_down_mm: 0, between: 'nothing', between_mm: 0, dpi: 203, darkness: 8, speed: 3, turned: false },
  });
});

it('works the position out from the numbers on the test label', async () => {
  const label = { ...USUAL_LABEL, width_mm: 80, height_mm: 50, move_right_mm: 0.5 };
  answers = { 'GET ': { data: overview({ computers: [computer({ printers: [printer({ kind: 'label', label })] })] }) }, 'PATCH /printers/4': { data: {} } };
  await act(async () => void render(<PrintersPage />));
  expect(screen.getByTestId('test-4')).toHaveTextContent('Print a test label');
  await userEvent.click(screen.getByTestId('edit-4'));
  expect(screen.getByText('It can’t print the outer 2 mm on the left and on the right.')).toBeInTheDocument();
  await userEvent.type(screen.getByTestId('seen-left'), '2');
  await userEvent.type(screen.getByTestId('seen-right'), '3');
  await userEvent.type(screen.getByTestId('seen-top'), '1');
  expect(screen.getByTestId('seen-use')).toBeDisabled();
  await userEvent.type(screen.getByTestId('seen-bottom'), '0');
  await userEvent.click(screen.getByTestId('seen-use'));
  expect(screen.getByTestId('label-move_right_mm')).toHaveValue('-0.5');
  await userEvent.click(screen.getByTestId('printer-save'));
  expect(sent('PATCH', '/printers/4')).toMatchObject({ label: { print_width_mm: 76, move_right_mm: -0.5, move_down_mm: 1 } });
});

it('finds where the printer doesn’t print when both sides are missing', () => {
  const was = { ...USUAL_LABEL, move_down_mm: 9.5 };
  expect(positionFrom({ left: 0, right: 0, top: 0, bottom: 0 }, was)).toEqual({ print_width_mm: 76, move_right_mm: 0, move_down_mm: 9.5 });
  expect(positionFrom({ left: 1, right: 3, top: 2, bottom: 0 }, was)).toEqual({ print_width_mm: 48, move_right_mm: -2, move_down_mm: 10 });
});

it('says what is missing when no code can be made, and only offers to try again when that may help', async () => {
  answers = { 'GET ': { data: overview({ computers: [] }) }, 'POST /codes': { status: 409, code: 'no_handle' } };
  const { unmount } = render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('add-computer'));
  expect(await screen.findByRole('link', { name: 'Go to my workspaces' })).toHaveAttribute('href', '/workspaces');
  expect(screen.queryByText('Try again')).not.toBeInTheDocument();
  unmount();
  answers['POST /codes'] = { status: 500 };
  render(<PrintersPage />);
  await userEvent.click(await screen.findByTestId('add-computer'));
  expect(await screen.findByText('Try again')).toBeInTheDocument();
});

it('goes on looking until a computer that was just let in has sent its printers', async () => {
  jest.useFakeTimers();
  try {
    answers = { 'GET ': { data: overview({ computers: [computer({ printers: [] })] }) } };
    await act(async () => void render(<PrintersPage />));
    answers['GET '] = { data: overview() };
    await act(async () => void (await jest.advanceTimersByTimeAsync(3100)));
    expect(screen.getByTestId('printer-4')).toBeInTheDocument();
    const asked = calls('GET', '').length;
    await act(async () => void (await jest.advanceTimersByTimeAsync(9000)));
    expect(calls('GET', '')).toHaveLength(asked);
  } finally {
    jest.useRealTimers();
  }
});
