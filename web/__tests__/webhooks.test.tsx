/**
 * Webhooks on Settings › Connections (design section 46 §4, WHIT-1505).
 *
 * What would go wrong unnoticed: a secret that is never shown, an event someone
 * can't see being chosen for them, a page that is blank for a person who manages
 * webhooks but has no API keys, and "Send again" on something still being tried.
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
const mockPush = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: mockPush }) }));
const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
let mockHeld: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => mockHeld.includes(p), loading: false }) }));
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ apiFetch: (...args: unknown[]) => mockApiFetch(...args) }));

import ConnectionsPage from '@/app/(protected)/admin/settings/connections/page';
import WebhookPage from '@/app/(protected)/admin/settings/connections/webhooks/[id]/page';
import { answerText } from '@/app/(protected)/admin/settings/connections/webhooks-shared';

const WEBHOOK = {
  id: 7,
  name: 'Online shop',
  host: 'shop.example.com',
  url: 'https://shop.example.com/whity',
  events: ['deal.won'],
  full_record: false,
  owner: { profile_id: 2, name: 'Amro Saleh' },
  status: 'active',
  paused_at: null,
  pause_reason: null,
  old_secret_until: null,
  last_attempt_at: null,
  last_success_at: null,
  created_at: '2026-12-04T09:00:00Z',
};
const delivery = (id: number, event: string, status: string, code: number | null) => ({
  id,
  message_id: `msg_${id}`,
  event,
  record: 'deal',
  record_id: 4,
  status,
  attempts: [{ at: '2026-12-04T09:30:00Z', code, ms: 80, reason: code === null ? 'timeout' : null }],
  next_attempt_at: status === 'pending' ? '2026-12-04T09:31:00Z' : null,
  happened_at: '2026-12-04T09:30:00Z',
});

/** Answers by "METHOD path"; the calls are on `mockApiFetch`. */
function server(answers: Record<string, { status?: number; body: unknown }>) {
  mockApiFetch.mockImplementation((path: string, init?: RequestInit) => {
    const found = answers[`${init?.method ?? 'GET'} ${path.replace('/api/v1/connections', '')}`];
    const status = found === undefined ? 404 : (found.status ?? 200);
    return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(found?.body ?? {}) });
  });
}
const sentBody = (method: string) => JSON.parse((mockApiFetch.mock.calls.find((call) => call[1]?.method === method)?.[1] as { body: string }).body) as unknown;

beforeEach(() => {
  jest.clearAllMocks();
  mockHeld = ['webhooks:manage'];
  window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
});

it('makes a webhook, shows its secret once, and goes to its page', async () => {
  const user = userEvent.setup();
  server({
    'GET /webhooks': { body: { data: [] } },
    'GET /webhooks/events': {
      body: {
        data: [
          { name: 'deal.won', group: 'sales', can_choose: true },
          { name: 'invoice.paid', group: 'money', can_choose: false },
        ],
      },
    },
    'POST /webhooks': { status: 201, body: { data: { ...WEBHOOK, secret: 'whsec_example' } } },
  });
  render(<ConnectionsPage />);
  // A person without API keys gets no key section, and asks for no keys.
  expect(await screen.findByText('No webhooks yet')).toBeInTheDocument();
  expect(screen.queryByText('API keys')).not.toBeInTheDocument();
  expect(mockApiFetch).toHaveBeenCalledTimes(1);

  await user.click(screen.getByTestId('webhook-new'));
  const save = screen.getByTestId('webhook-save');
  await user.type(screen.getByTestId('webhook-name'), 'Online shop');
  await user.type(screen.getByTestId('webhook-url'), 'https://shop.example.com/whity');
  expect(await screen.findByRole('checkbox', { name: 'Invoice paid' })).toBeDisabled();
  expect(save).toBeDisabled();
  await user.click(screen.getByRole('checkbox', { name: 'Deal won' }));
  await user.click(save);

  expect(await screen.findByTestId('webhook-secret')).toHaveTextContent('whsec_example');
  expect(sentBody('POST')).toEqual({ name: 'Online shop', url: 'https://shop.example.com/whity', events: ['deal.won'], full_record: false });
  await user.click(screen.getByTestId('webhook-done'));
  expect(screen.queryByText('whsec_example')).not.toBeInTheDocument();
  expect(mockPush).toHaveBeenCalledWith('/admin/settings/connections/webhooks/7');
});

it('says in words why an address was refused, and keeps what was typed', async () => {
  const user = userEvent.setup();
  server({
    'GET /webhooks': { body: { data: [] } },
    'GET /webhooks/events': { body: { data: [{ name: 'deal.won', group: 'sales', can_choose: true }] } },
    'POST /webhooks': { status: 422, body: { error: 'English only', details: { field: 'url' } } },
  });
  render(<ConnectionsPage />);
  await user.click(await screen.findByTestId('webhook-new'));
  await user.type(screen.getByTestId('webhook-name'), 'Shop');
  await user.type(screen.getByTestId('webhook-url'), 'https://10.0.0.1/');
  await user.click(await screen.findByRole('checkbox', { name: 'Deal won' }));
  await user.click(screen.getByTestId('webhook-save'));
  expect(await screen.findByText(/can’t send to that address/)).toBeInTheDocument();
  expect(screen.getByTestId('webhook-url')).toHaveValue('https://10.0.0.1/');
});

const open = async (webhook: object) => {
  server({
    'GET /webhooks/7': { body: { data: { ...WEBHOOK, deliveries: [], more: false, ...webhook } } },
    'POST /webhooks/7/deliveries/3/send': { body: { data: delivery(3, 'deal.won', 'sent', 200) } },
    'POST /webhooks/7/resume': { body: { data: WEBHOOK } },
  });
  await act(async () => {
    render(<WebhookPage params={Promise.resolve({ id: '7' })} />);
  });
};

it('offers Send again for what was given up, not for what is still tried or for a test', async () => {
  const user = userEvent.setup();
  await open({ deliveries: [delivery(5, 'webhook.test', 'failed', 404), delivery(4, 'deal.won', 'pending', null), delivery(3, 'deal.won', 'failed', 500)] });
  const rows = await screen.findAllByTestId('webhook-delivery');
  expect(rows[0]).toHaveTextContent('There is nothing at that address (404)');
  expect(within(rows[0]).queryByRole('button', { name: 'Send again' })).not.toBeInTheDocument();
  expect(rows[1]).toHaveTextContent('Still trying');
  expect(within(rows[1]).queryByRole('button', { name: 'Send again' })).not.toBeInTheDocument();
  await user.click(within(rows[2]).getByRole('button', { name: 'Send again' }));
  await waitFor(() => expect(mockToast).toHaveBeenCalledWith('Taken (200)', 'success'));
});

it('says why it is paused, and resumes', async () => {
  const user = userEvent.setup();
  await open({ status: 'paused', pause_reason: 'failing', paused_at: '2026-12-04T09:00:00Z' });
  expect(await screen.findByTestId('webhook-state')).toHaveTextContent('shop.example.com took nothing for 3 days');
  expect(screen.queryByTestId('webhook-pause')).not.toBeInTheDocument();
  await user.click(screen.getByTestId('webhook-resume'));
  await waitFor(() => expect(mockToast).toHaveBeenCalledWith('The webhook is on again', 'success'));
});

it('does not open for someone who manages no webhooks', async () => {
  mockHeld = ['api_keys:use'];
  await open({});
  expect(screen.getByText(/need permission to manage webhooks/)).toBeInTheDocument();
});

it('has words for every way a delivery can fail', () => {
  const t = ((_key: string, fallback: string) => fallback) as unknown as Parameters<typeof answerText>[1];
  const said = [302, 400, 401, 404, 410, 429, 500].map((code) => answerText({ at: '', code, ms: 1, reason: null }, t));
  expect(new Set(said).size).toBe(said.length);
});
