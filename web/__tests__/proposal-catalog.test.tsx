/**
 * The proposal catalog and price book on the web (WHIT-1476, design section 44
 * §4, §9): a catalog's phases with what waits to be published, an option saved
 * as a draft and published with a note, a refused publish keeping the panel
 * open, publishing every ready draft with what still waits, a price nobody
 * knows sent as null, and read-only people seeing no button that changes
 * anything.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { hoursText, keyFrom, oneLanguageOnly, parseHours, parsePercent, percentText } from '@/lib/proposals/api';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'JOD' }));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
const DELETE = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
    DELETE: (...a: unknown[]) => DELETE(...a),
  },
}));

import CatalogPage from '@/app/(protected)/sales/settings/catalog/[id]/page';
import PriceBookPage from '@/app/(protected)/sales/settings/prices/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const refused = (message: string, status = 422) => ({ data: undefined, error: { error: message, details: {} }, response: new Response(null, { status }) });

const version = (over: Record<string, unknown> = {}) => ({
  id: 31,
  option_id: 5,
  version: 1,
  name: 'App foundation',
  names: { en: 'App foundation', ar: 'أساس التطبيق' },
  summary: {},
  includes: { en: 'Sign-in', ar: 'الدخول' },
  excludes: {},
  limits: {},
  pricing: 'hours',
  default_minutes: 1800,
  fixed_price_minor: null,
  feature_key: 'found',
  always_included: true,
  requires: [],
  replaces: [],
  costs: [],
  published_at: '2026-12-02 09:00:00',
  published_by_profile_id: 11,
  note: 'First version',
  agent_id: null,
  ...over,
});

const found = { id: 5, catalog_id: 2, key: 'found', group_id: 3, position: 0, current_version_id: 31, archived_at: null, current: version(), draft: null, draft_version: null };
const androidDraft = version({ id: 32, option_id: 6, name: 'Android app', names: { en: 'Android app' }, default_minutes: 300, feature_key: null, always_included: false, published_at: null, note: '', requires: [{ option_id: 5, key: 'found' }] });
const android = { id: 6, catalog_id: 2, key: 'android', group_id: 3, position: 1, current_version_id: null, archived_at: null, current: null, draft: androidDraft, draft_version: 1 };

const catalog = {
  id: 2,
  name: 'Apps',
  names: { en: 'Apps', ar: 'التطبيقات' },
  currency: 'JOD',
  round_to_minor: 5000,
  reuse_share_bp: 4000,
  credit_cap_bp: 6000,
  care_bp: null,
  archived_at: null,
  groups: [{ id: 3, catalog_id: 2, key: 'core', name: 'Core platform', names: { en: 'Core platform' }, description: {}, position: 0, is_phase: true, colour: null, archived_at: null }],
  options: [found, android],
  templates: [],
};

const server = {
  id: 9,
  provider: 'Hostinger',
  item: 'KVM 2 server',
  items: { en: 'KVM 2 server' },
  unit: 'month',
  price_minor: 899,
  currency: 'USD',
  free_quantity: null,
  free_unit: '',
  intro_months: 24,
  renewal_price_minor: 1299,
  tier_group: 'kvm',
  capacity: 8,
  capacity_unit: 'GB',
  source_url: 'https://www.hostinger.com/vps-hosting',
  checked_on: '2026-08-01',
  checked_days_ago: 123,
  stale: true,
  missing_price: false,
  used_by: 1,
  note: '',
  archived_at: null,
};

beforeEach(() => {
  for (const mock of [GET, POST, PATCH, DELETE, push, addToast]) mock.mockReset();
  permissions = ['proposals:read', 'proposals:catalog'];
  GET.mockImplementation(async (path: string, init?: { params?: { path?: { id: number } } }) => {
    if (path === '/api/v1/proposals/catalogs/{id}') return ok({ data: catalog });
    if (path === '/api/v1/proposals/options/{id}') return ok({ data: init?.params?.path?.id === 5 ? { ...found, versions: [found.current] } : { ...android, versions: [] } });
    if (path === '/api/v1/proposals/price-book') return ok({ data: [server], stale: 1, missing: 0 });
    return ok({ data: [] });
  });
});

async function openCatalog() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <CatalogPage params={Promise.resolve({ id: '2' })} />
      </Suspense>
    );
  });
}

it('reads hours, shares and keys the way people type them', () => {
  expect([parseHours('30'), parseHours('1.5'), parseHours('120:30'), parseHours('٣٠'), parseHours('soon')]).toEqual([1800, 90, 7230, 1800, null]);
  expect([hoursText(1800), hoursText(95)]).toEqual(['30', '1:35']);
  expect([parsePercent('40'), parsePercent('12.5%'), parsePercent(''), parsePercent('120')]).toEqual([4000, 1250, null, Number.NaN]);
  expect(percentText(1250)).toBe('12.5');
  expect(keyFrom('App foundation (core)')).toBe('app-foundation-core');
  expect([oneLanguageOnly({ en: 'x' }), oneLanguageOnly({ en: 'x', ar: 'س' }), oneLanguageOnly({ en: ' ' })]).toEqual([true, false, false]);
});

it('shows each phase with its options, their hours and what waits to be published', async () => {
  await openCatalog();
  const row = await screen.findByTestId('option-found');
  expect(row).toHaveTextContent('App foundation');
  expect(row).toHaveTextContent('30 hours');
  expect(row).not.toHaveTextContent('Draft');
  expect(screen.getByTestId('option-android')).toHaveTextContent('Android app');
  expect(screen.getByTestId('option-android')).toHaveTextContent('Draft');
  expect(screen.getByTestId('group-3')).toHaveTextContent('Phase');
  expect(screen.getByTestId('catalog-rules')).toHaveTextContent('JOD 5.000');
});

it('saves a change as a draft, and only when something changed', async () => {
  PATCH.mockResolvedValue(ok({ data: { ...found, draft: version({ version: 2 }) } }));
  await openCatalog();
  fireEvent.click(await screen.findByTestId('option-found'));
  const hours = await screen.findByLabelText('Usual hours');
  expect(screen.getByTestId('option-save')).toBeDisabled();
  expect(screen.getByTestId('option-publish')).toBeDisabled();
  expect(screen.getByTestId('option-sheet')).toHaveTextContent('Proposals use version 1');

  fireEvent.change(hours, { target: { value: '35' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('option-save'));
  });
  expect(PATCH).toHaveBeenCalledWith('/api/v1/proposals/options/{id}/draft', {
    params: { path: { id: 5 } },
    body: expect.objectContaining({ default_minutes: 2100, pricing: 'hours', name: { en: 'App foundation', ar: 'أساس التطبيق' }, feature_key: 'found' }),
  });
  await waitFor(() => expect(screen.queryByTestId('option-sheet')).not.toBeInTheDocument());
});

it('publishes a saved draft with a note, and keeps the panel open with the reason when it is refused', async () => {
  POST.mockResolvedValueOnce(refused('Write name in both English and Arabic before publishing'));
  await openCatalog();
  fireEvent.click(await screen.findByTestId('option-android'));
  fireEvent.click(await screen.findByTestId('option-publish'));
  fireEvent.change(await screen.findByLabelText('What changed, in a line'), { target: { value: 'First version' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('option-publish-confirm'));
  });
  expect(PATCH).not.toHaveBeenCalled();
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/options/{id}/publish', { params: { path: { id: 6 } }, body: { note: 'First version' } });
  expect(await screen.findByText('Write name in both English and Arabic before publishing')).toBeInTheDocument();
  expect(screen.getByTestId('option-sheet')).toBeInTheDocument();
});

it('adds an option with a key from its English name', async () => {
  POST.mockResolvedValue(ok({ data: android }, 201));
  await openCatalog();
  fireEvent.click(await screen.findByTestId('option-new'));
  fireEvent.change(await screen.findByLabelText('Name, English'), { target: { value: 'Loyalty points' } });
  expect(screen.getByLabelText('Key')).toHaveValue('loyalty-points');
  expect(screen.getByTestId('option-one-language')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Usual hours'), { target: { value: '12:30' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('option-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/catalogs/{id}/options', {
    params: { path: { id: 2 } },
    body: expect.objectContaining({ key: 'loyalty-points', group_id: 3, default_minutes: 750, name: { en: 'Loyalty points' } }),
  });
});

it('publishes every ready draft and says what the others wait for', async () => {
  POST.mockResolvedValue(ok({ data: { published: [], waiting: [{ option_id: 6, key: 'android', reason: 'Write name in both English and Arabic' }] } }));
  await openCatalog();
  fireEvent.click(await screen.findByTestId('publish-ready'));
  await act(async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Publish them' }));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/catalogs/{id}/publish', { params: { path: { id: 2 } }, body: {} });
  const waiting = await screen.findByTestId('publish-waiting');
  expect(waiting).toHaveTextContent('Android app: Write name in both English and Arabic');
});

it('lists provider prices with the ones to check again, and sends an unknown price as null', async () => {
  POST.mockResolvedValue(ok({ data: server }, 201));
  render(<PriceBookPage />);
  expect(await screen.findByText('KVM 2 server')).toBeInTheDocument();
  expect(screen.getByText('Check it again')).toBeInTheDocument();
  expect(screen.getByText('hostinger.com')).toHaveAttribute('href', 'https://www.hostinger.com/vps-hosting');
  expect(screen.getByTestId('price-stale-filter')).toHaveTextContent('Needs checking (1)');

  fireEvent.click(screen.getByTestId('price-new'));
  const sheet = within(await screen.findByTestId('price-sheet'));
  fireEvent.change(sheet.getByLabelText('Provider'), { target: { value: 'An SMS gateway' } });
  fireEvent.change(sheet.getByLabelText('What you buy, English'), { target: { value: 'Text messages' } });
  await act(async () => {
    fireEvent.click(sheet.getByTestId('price-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/price-book', { body: expect.objectContaining({ provider: 'An SMS gateway', item: { en: 'Text messages' }, price_minor: null, checked_on: null, currency: 'JOD' }) });
});

it('shows someone who only reads no button that changes anything', async () => {
  permissions = ['proposals:read'];
  await openCatalog();
  fireEvent.click(await screen.findByTestId('option-found'));
  await screen.findByLabelText('Usual hours');
  for (const id of ['option-new', 'catalog-change', 'publish-ready', 'group-new', 'template-new', 'option-save', 'option-publish']) {
    expect(screen.queryByTestId(id)).not.toBeInTheDocument();
  }
  expect(screen.getByLabelText('Usual hours')).toBeDisabled();
});
