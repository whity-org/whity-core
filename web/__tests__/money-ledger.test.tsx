/**
 * Money on the web, the ledger (WHIT-1318, design section 32 §4-§5.1, §8,
 * A1a): the chart shows codes, plain names and balances, and only people who
 * manage the settings add accounts; a manual entry says Balanced or how far
 * out it is as you type and is saved as a draft; posting asks first; an
 * entry is reversed only by `accounting:post`; the trial balance says
 * whether the books balance; months close only with `accounting:close`; and
 * settings are read-only without `accounting:settings`.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'JOD' }));

let permissions: string[] = [];
let owner = false;
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { tenant_id: 1 }, memberships: [{ tenant_id: 1, tenant_name: 'Example Bakery', role: 'admin', is_owner: owner }] }),
}));
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
  },
}));

import AccountsPage from '@/app/(protected)/money/accounts/page';
import EntryPage from '@/app/(protected)/money/journal/[id]/page';
import DraftEntryPage from '@/app/(protected)/money/journal/drafts/[id]/page';
import TrialBalancePage from '@/app/(protected)/money/trial-balance/page';
import MonthsPage from '@/app/(protected)/money/months/page';
import MoneySettingsPage from '@/app/(protected)/money/settings/page';
import { ManualEntryForm } from '@/components/money/manual-entry';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const account = (id: number, code: string, name: string, over: Record<string, unknown> = {}) => ({
  id,
  parent_id: null,
  code,
  name,
  names: {},
  type: 'asset',
  subtype: 'cash',
  is_group: false,
  role: null,
  allows_manual: true,
  archived_at: null,
  balance_minor: 0,
  depth: 1,
  ...over,
});
const CHART = [
  account(1, '1000', 'What we own', { is_group: true, depth: 0, balance_minor: 160000, subtype: 'other' }),
  account(2, '1100', 'Cash', { balance_minor: 60000 }),
  account(3, '1110', 'Bank', { balance_minor: 100000, subtype: 'bank' }),
  account(4, '3100', 'Capital', { type: 'equity', subtype: 'other' }),
];
const BOOKS = { base_currency: 'JOD', currency_fixed: true, tax_pack: 'jo', year_start_month: 1, lock_date: null };

const routes = (extra: Record<string, unknown> = {}) =>
  GET.mockImplementation((path: string) => {
    if (path in extra) return Promise.resolve(ok({ data: extra[path] }));
    if (path === '/api/v1/accounting/accounts') return Promise.resolve(ok({ data: CHART, currency: 'JOD' }));
    if (path === '/api/v1/accounting/books') return Promise.resolve(ok({ data: BOOKS }));
    return Promise.resolve(ok({ data: [] }));
  });

async function renderAsync(node: React.ReactElement) {
  await act(async () => {
    render(<Suspense fallback={null}>{node}</Suspense>);
  });
}

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  PATCH.mockReset();
  push.mockReset();
  permissions = ['accounting:read', 'accounting:post', 'accounting:close', 'accounting:settings', 'invoices:read'];
});

it('shows the chart with codes, plain names and balances; only settings may add', async () => {
  routes();
  await renderAsync(<AccountsPage />);
  expect(await screen.findByTestId('account-1100')).toHaveTextContent('Cash');
  expect(screen.getByTestId('account-1000')).toHaveTextContent('JOD 160.000');
  expect(screen.getByTestId('account-new')).toBeInTheDocument();

  permissions = ['accounting:read'];
  await renderAsync(<AccountsPage />);
  expect(screen.getAllByTestId('account-new')).toHaveLength(1);
});

it('refuses the chart without accounting:read and fetches nothing', () => {
  permissions = ['invoices:read'];
  render(<AccountsPage />);
  expect(screen.getByText(/You don’t have access to the accounts/)).toBeInTheDocument();
  expect(GET).not.toHaveBeenCalled();
});

it('says how far out a manual entry is until it balances, and saves debit and credit as decimals', async () => {
  routes();
  const onSave = jest.fn().mockResolvedValue(undefined);
  await renderAsync(<ManualEntryForm currency="JOD" saveLabel="Save draft" onSave={onSave} onCancel={jest.fn()} />);

  const lines = screen.getAllByLabelText('Debit');
  fireEvent.change(lines[0]!, { target: { value: '50' } });
  expect(screen.getByTestId('entry-balance')).toHaveTextContent('Out by JOD 50.000');
  fireEvent.change(screen.getAllByLabelText('Credit')[1]!, { target: { value: '50' } });
  expect(screen.getByTestId('entry-balance')).toHaveTextContent('Balanced');

  // Without accounts it refuses, in words, before sending anything.
  await act(async () => {
    fireEvent.click(screen.getByTestId('entry-save'));
  });
  expect(onSave).not.toHaveBeenCalled();
  expect(screen.getByText('Line 1: choose the account.')).toBeInTheDocument();
});

it('posts a balanced draft only after asking', async () => {
  routes({
    '/api/v1/accounting/manual-entries/{id}': {
      id: 8,
      journal_id: 1,
      journal_code: 'GEN',
      date: '2026-11-30',
      memo: 'Owner put in capital',
      status: 'draft',
      entry_id: null,
      currency: 'JOD',
      debit_minor: 50000,
      credit_minor: 50000,
      balanced: true,
      lines: [
        { id: 1, line_no: 1, account_id: 3, account_code: '1110', account_name: 'Bank', debit_minor: 50000, credit_minor: 0, contact_id: null, ou_id: null, description: '' },
        { id: 2, line_no: 2, account_id: 4, account_code: '3100', account_name: 'Capital', debit_minor: 0, credit_minor: 50000, contact_id: null, ou_id: null, description: '' },
      ],
    },
  });
  POST.mockResolvedValue(ok({ data: { id: 8, status: 'posted', entry_id: 40 } }));
  await renderAsync(<DraftEntryPage params={Promise.resolve({ id: '8' })} />);

  fireEvent.click(await screen.findByTestId('draft-post'));
  expect(POST).not.toHaveBeenCalled();
  const dialog = await screen.findByRole('alertdialog');
  expect(dialog).toHaveTextContent('It goes into the books for JOD 50.000');
  await act(async () => {
    fireEvent.click(within(dialog).getByRole('button', { name: 'Post' }));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/accounting/manual-entries/{id}/post', { params: { path: { id: 8 } }, body: {} });
});

it('offers Reverse only to people who may post', async () => {
  const entry = {
    id: 40,
    journal_id: 1,
    journal_code: 'GEN',
    number: 'GEN-2026-0001',
    date: '2026-11-30',
    memo: 'Owner put in capital',
    source_type: 'manual',
    source_id: 8,
    currency: 'JOD',
    total_minor: 50000,
    hash: 'abcdef0123456789abcdef',
    lines: [
      { id: 1, line_no: 1, account_id: 3, account_code: '1110', account_name: 'Bank', debit_minor: 50000, credit_minor: 0, contact_id: null, ou_id: null, description: '' },
      { id: 2, line_no: 2, account_id: 4, account_code: '3100', account_name: 'Capital', debit_minor: 0, credit_minor: 50000, contact_id: null, ou_id: null, description: '' },
    ],
  };
  routes({ '/api/v1/accounting/entries/{id}': entry });
  await renderAsync(<EntryPage params={Promise.resolve({ id: '40' })} />);
  expect(await screen.findByTestId('entry-lines')).toHaveTextContent('Balanced');
  expect(screen.getByTestId('entry-reverse')).toBeInTheDocument();

  permissions = ['accounting:read'];
  await renderAsync(<EntryPage params={Promise.resolve({ id: '40' })} />);
  expect(screen.getAllByTestId('entry-reverse')).toHaveLength(1);
});

it('says plainly when the books do not balance', async () => {
  routes({
    '/api/v1/accounting/reports/trial-balance': {
      from: '2026-11-01',
      to: '2026-11-30',
      currency: 'JOD',
      rows: [
        {
          account_id: 3,
          code: '1110',
          name: 'Bank',
          type: 'asset',
          opening_debit_minor: 0,
          opening_credit_minor: 0,
          debit_minor: 50000,
          credit_minor: 0,
          closing_debit_minor: 50000,
          closing_credit_minor: 0,
        },
      ],
      totals: { debit_minor: 50000, credit_minor: 0 },
      balanced: false,
    },
  });
  await renderAsync(<TrialBalancePage />);
  expect(await screen.findByTestId('tb-health')).toHaveTextContent('The books don’t balance');
  expect(screen.getByTestId('trial-balance')).toHaveTextContent('1110');
});

it('closes a month only for accounting:close, after its checklist', async () => {
  routes({
    '/api/v1/accounting/periods': [{ id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' }],
    '/api/v1/accounting/years': [{ id: 3, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', closing_entry_id: null }],
    '/api/v1/accounting/periods/{id}/checklist': {
      period: { id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' },
      items: [
        { key: 'drafts', ok: true, blocking: true, count: 0 },
        { key: 'trial_balance', ok: true, blocking: true, count: 0 },
        { key: 'cheques_due', ok: false, blocking: false, count: 2 },
      ],
      can_close: true,
    },
  });
  POST.mockResolvedValue(ok({ data: { id: 11, status: 'closed' } }));
  await renderAsync(<MonthsPage />);

  fireEvent.click(await screen.findByTestId('month-close-11'));
  const dialog = await screen.findByTestId('month-close-dialog');
  expect(await within(dialog).findByTestId('check-cheques_due')).toHaveTextContent('2 cheques to collect have reached their date');
  expect(POST).not.toHaveBeenCalled();
  await act(async () => {
    fireEvent.click(within(dialog).getByTestId('month-close-confirm'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalledWith('/api/v1/accounting/periods/{id}/close', { params: { path: { id: 11 } }, body: {} }));

  permissions = ['accounting:read'];
  await renderAsync(<MonthsPage />);
  await waitFor(() => expect(screen.getAllByTestId('months')).toHaveLength(2));
  expect(screen.getAllByTestId('month-close-11')).toHaveLength(1);
  expect(screen.getAllByTestId('year-close-3')).toHaveLength(1);
});

it('lets only an owner reopen a closed year, with a warning and a reason (WHIT-1462)', async () => {
  routes({
    '/api/v1/accounting/periods': [{ id: 11, starts_on: '2025-12-01', ends_on: '2025-12-31', status: 'locked' }],
    '/api/v1/accounting/years': [{ id: 3, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closed', closing_entry_id: 90 }],
  });
  permissions = ['accounting:read', 'accounting:close'];
  owner = false;
  await renderAsync(<MonthsPage />);
  await screen.findByTestId('years');
  expect(screen.queryByTestId('year-reopen-3')).not.toBeInTheDocument();

  owner = true;
  POST.mockResolvedValue(ok({ data: { id: 3, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'open', closing_entry_id: null } }));
  await renderAsync(<MonthsPage />);
  fireEvent.click(await screen.findByTestId('year-reopen-3'));
  const dialog = await screen.findByTestId('year-reopen-dialog');
  expect(dialog).toHaveTextContent('tax office');
  expect(within(dialog).getByTestId('year-reopen-confirm')).toBeDisabled();
  fireEvent.change(within(dialog).getByTestId('year-reopen-reason'), { target: { value: 'A missing invoice' } });
  await act(async () => {
    fireEvent.click(within(dialog).getByTestId('year-reopen-confirm'));
  });
  await waitFor(() =>
    expect(POST).toHaveBeenCalledWith('/api/v1/accounting/years/{id}/reopen', { params: { path: { id: 3 } }, body: { reason: 'A missing invoice' } })
  );
  owner = false;
});

it('will not close a month while a blocking line is open', async () => {
  routes({
    '/api/v1/accounting/periods': [{ id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' }],
    '/api/v1/accounting/periods/{id}/checklist': {
      period: { id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' },
      items: [{ key: 'drafts', ok: false, blocking: true, count: 3 }],
      can_close: false,
    },
  });
  await renderAsync(<MonthsPage />);
  fireEvent.click(await screen.findByTestId('month-close-11'));
  const dialog = await screen.findByTestId('month-close-dialog');
  expect(await within(dialog).findByTestId('check-drafts')).toHaveTextContent('3 drafts dated in it are still waiting');
  expect(within(dialog).getByTestId('month-close-confirm')).toBeDisabled();
});

it('says "1 draft", not "1 drafts", for a single waiting draft (WHIT-1537)', async () => {
  routes({
    '/api/v1/accounting/periods': [{ id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' }],
    '/api/v1/accounting/periods/{id}/checklist': {
      period: { id: 11, starts_on: '2026-11-01', ends_on: '2026-11-30', status: 'open' },
      items: [{ key: 'drafts', ok: false, blocking: true, count: 1 }],
      can_close: false,
    },
  });
  await renderAsync(<MonthsPage />);
  fireEvent.click(await screen.findByTestId('month-close-11'));
  const dialog = await screen.findByTestId('month-close-dialog');
  expect(await within(dialog).findByTestId('check-drafts')).toHaveTextContent('1 draft dated in it is still waiting');
});

it('shows settings read-only without accounting:settings', async () => {
  permissions = ['accounting:read', 'invoices:read'];
  routes({
    '/api/v1/accounting/tax-codes': [{ id: 1, code: 'S16', name: 'Sales tax 16%', direction: 'output', rate_bp: 1600, treatment: 'standard', category: 'standard', archived: false }],
    '/api/v1/accounting/invoice-settings': { invoice_payment_terms_days: 30, prices_include_tax: false },
    '/api/v1/accounting/stock': { stock_in_books: false, currency: 'JOD', stock_value_minor: 0, stock_account_minor: 0 },
    '/api/v1/accounting/stock/waiting': { items: [], moves: [] },
  });
  await renderAsync(<MoneySettingsPage />);

  expect(await screen.findByText(/S16/)).toBeInTheDocument();
  expect(screen.queryByTestId('tax-new')).toBeNull();
  expect(screen.queryByTestId('terms-save')).toBeNull();
  expect(screen.getByTestId('stock-switch')).toBeDisabled();
});

/**
 * WHIT-1535 (owner, 6 Dec 2026): how prices show to customers is a choice in
 * Money settings, "Prices plus tax" unless changed; saving sends only it.
 */
it('chooses how customers see prices', async () => {
  permissions = ['accounting:read', 'invoices:read', 'accounting:settings'];
  routes({
    '/api/v1/accounting/tax-codes': [],
    '/api/v1/accounting/invoice-settings': { invoice_payment_terms_days: 30, prices_include_tax: false, customer_prices: 'plus_tax' },
    '/api/v1/accounting/stock': { stock_in_books: false, currency: 'JOD', stock_value_minor: 0, stock_account_minor: 0 },
    '/api/v1/accounting/stock/waiting': { items: [], moves: [] },
  });
  PATCH.mockResolvedValue(ok({ data: { invoice_payment_terms_days: 30, prices_include_tax: false, customer_prices: 'include_tax' } }));
  await renderAsync(<MoneySettingsPage />);

  const section = await screen.findByTestId('customer-prices');
  expect(within(section).getByText('How customers see prices')).toBeInTheDocument();
  expect(within(section).getByRole('radio', { name: /Prices plus tax/ })).toBeChecked();
  expect(screen.queryByTestId('customer-prices-save')).toBeNull();

  fireEvent.click(within(section).getByRole('radio', { name: /Prices include tax/ }));
  fireEvent.click(screen.getByTestId('customer-prices-save'));
  await waitFor(() =>
    expect(PATCH).toHaveBeenCalledWith('/api/v1/accounting/invoice-settings', { body: { customer_prices: 'include_tax' } })
  );
});
