/**
 * Money on the web, bills and expenses (WHIT-1318, design section 32 §5.3,
 * §11 A3a-A3b): Bills lists supplier bills with their own number beside ours;
 * a draft bill is posted only after asking, and an open one is paid through
 * payments made; an expense claim is paid back, never credited; staff who
 * may only claim see their own claims and no petty cash; and each screen
 * refuses a role without its permission.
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
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: jest.fn(),
  },
}));

import BillsPage from '@/app/(protected)/money/bills/page';
import BillPage from '@/app/(protected)/money/bills/[id]/page';
import ExpensesPage from '@/app/(protected)/money/expenses/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const ACCOUNTANT = ['bills:read', 'bills:write', 'payments:read', 'payments:write', 'expenses:submit', 'accounting:read'];

const bill = (over: Record<string, unknown> = {}) => ({
  id: 30,
  kind: 'purchase',
  number: null,
  supplier_number: 'F-7781',
  status: 'draft',
  contact_id: 12,
  contact_name: 'Example Flour Mill',
  issue_date: '2026-11-20',
  due_date: '2026-12-20',
  overdue: false,
  currency: 'JOD',
  subtotal_minor: 200000,
  tax_minor: 32000,
  total_minor: 232000,
  due_minor: 232000,
  claimant_profile_id: null,
  lines: [
    {
      id: 1,
      line_no: 1,
      description: 'Flour, 50 kg sacks',
      quantity: 10,
      quantity_decimals: 0,
      unit_price_minor: 20000,
      net_minor: 200000,
      tax_code_id: 4,
      tax_rate_bp: 1600,
      tax_minor: 32000,
      total_minor: 232000,
      account_id: 40,
      account_code: '5100',
      account_name: 'Cost of goods sold',
    },
  ],
  allocations: [],
  ...over,
});

async function renderAsync(node: React.ReactElement) {
  await act(async () => {
    render(<Suspense fallback={null}>{node}</Suspense>);
  });
}

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  push.mockReset();
  permissions = [...ACCOUNTANT];
});

it('lists bills with our number and the supplier’s, and offers a new one', async () => {
  GET.mockResolvedValue(ok({ data: [bill({ number: 'BIL-2026-0001', status: 'issued' })] }));
  render(<BillsPage />);

  expect(await screen.findByText('BIL-2026-0001')).toBeInTheDocument();
  expect(screen.getByText('F-7781')).toBeInTheDocument();
  expect(screen.getByText('Example Flour Mill')).toBeInTheDocument();
  expect(screen.getByTestId('invoice-new')).toHaveAttribute('href', '/money/bills/new');
  expect(GET).toHaveBeenCalledWith('/api/v1/accounting/bills', expect.anything());
});

it('refuses Bills to a role without bills:read, and fetches nothing', async () => {
  permissions = ['invoices:read'];
  render(<BillsPage />);
  expect(screen.getByText(/You don’t have access to bills/)).toBeInTheDocument();
  expect(GET).not.toHaveBeenCalled();
});

it('posts a draft bill only after asking', async () => {
  GET.mockResolvedValue(ok({ data: bill() }));
  POST.mockResolvedValue(ok({ data: bill({ status: 'issued', number: 'BIL-2026-0001' }) }));
  await renderAsync(<BillPage params={Promise.resolve({ id: '30' })} />);

  expect(await screen.findByText('Flour, 50 kg sacks')).toBeInTheDocument();
  expect(screen.getByText('Cost of goods sold')).toBeInTheDocument();
  fireEvent.click(screen.getByTestId('invoice-issue'));
  const dialog = await screen.findByRole('alertdialog');
  expect(dialog).toHaveTextContent('you owe Example Flour Mill JOD 232.000');
  await act(async () => {
    fireEvent.click(within(dialog).getByRole('button', { name: 'Post' }));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/accounting/bills/{id}/post', { params: { path: { id: 30 } }, body: {} });
});

it('pays an open bill through payments made', async () => {
  GET.mockResolvedValue(ok({ data: bill({ status: 'issued', number: 'BIL-2026-0001' }) }));
  POST.mockResolvedValue(ok({ data: { id: 9, direction: 'out', number: 'PAY-2026-0001', amount_minor: 232000, currency: 'JOD', method: 'cash', status: 'posted', unallocated_minor: 0, paid_on: '2026-11-30' } }, 201));
  await renderAsync(<BillPage params={Promise.resolve({ id: '30' })} />);

  fireEvent.click(await screen.findByTestId('invoice-record-payment'));
  expect(screen.getByTestId('payment-record-dialog')).toHaveTextContent('It pays bill BIL-2026-0001 from Example Flour Mill');
  await act(async () => {
    fireEvent.click(screen.getByTestId('payment-record-confirm'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
  const [path, request] = POST.mock.calls[0] as [string, { body: Record<string, unknown> }];
  expect(path).toBe('/api/v1/accounting/payments-made');
  expect(request.body).toMatchObject({ contact_id: 12, amount_minor: 232000, invoice_id: 30 });
});

it('warns, without blocking, when paying in cash would take Cash below zero', async () => {
  GET.mockImplementation((path: string) =>
    Promise.resolve(
      path === '/api/v1/accounting/overview'
        ? ok({ data: { as_of: '2026-11-30', currency: 'JOD', money: { cash_minor: 32000, bank_minor: 900000, cheques_to_collect_minor: 0, at_providers_minor: 0 } } })
        : ok({ data: bill({ status: 'issued', number: 'BIL-2026-0001' }) })
    )
  );
  POST.mockResolvedValue(ok({ data: { id: 9, direction: 'out', number: 'PAY-2026-0001', amount_minor: 232000, currency: 'JOD', method: 'cash', status: 'posted', unallocated_minor: 0, paid_on: '2026-11-30' } }, 201));
  await renderAsync(<BillPage params={Promise.resolve({ id: '30' })} />);

  fireEvent.click(await screen.findByTestId('invoice-record-payment'));
  const warning = await screen.findByTestId('money-out-warning');
  expect(warning).toHaveTextContent('more than the books show in cash');
  expect(warning).toHaveTextContent('−JOD 200.000');
  await act(async () => {
    fireEvent.click(screen.getByTestId('payment-record-confirm'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
});

it('names who claimed an expense and shows no tax split when it has none', async () => {
  GET.mockResolvedValue(
    ok({
      data: bill({
        status: 'issued',
        number: 'BIL-2026-0002',
        contact_name: 'Ahmad Khalil',
        claimant_profile_id: 7,
        supplier_number: null,
        subtotal_minor: 7500,
        tax_minor: 0,
        total_minor: 7500,
        lines: [{ ...bill().lines[0], description: 'Taxi', tax_minor: 0, tax_rate_bp: 0, net_minor: 7500, total_minor: 7500 }],
      }),
    })
  );
  await renderAsync(<BillPage params={Promise.resolve({ id: '30' })} />);

  expect(await screen.findByText('Claimed by')).toBeInTheDocument();
  expect(screen.queryByText('Supplier')).toBeNull();
  expect(screen.queryByText('Before tax')).toBeNull();
  expect(screen.queryByText('Sales tax')).toBeNull();
  const account = screen.getByTestId('bill-line-account');
  expect(within(account).getByText('5100')).toBeInTheDocument();
  expect(within(account).getByText('Cost of goods sold')).toBeInTheDocument();
});

it('pays back an expense claim and never offers to credit it', async () => {
  GET.mockResolvedValue(ok({ data: bill({ status: 'issued', number: 'BIL-2026-0002', contact_name: 'Ahmad Khalil', claimant_profile_id: 7, supplier_number: null }) }));
  POST.mockResolvedValue(ok({ data: { id: 10 } }));
  await renderAsync(<BillPage params={Promise.resolve({ id: '30' })} />);

  expect(await screen.findByText(/Expense claim BIL-2026-0002/)).toBeInTheDocument();
  expect(screen.queryByTestId('invoice-credit')).toBeNull();
  fireEvent.click(screen.getByTestId('invoice-record-payment'));
  await act(async () => {
    fireEvent.click(screen.getByTestId('reimburse-confirm'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/accounting/expense-claims/{id}/reimburse', expect.objectContaining({ params: { path: { id: 30 } } }));
});

it('shows a member of staff only their own claims, with no petty cash', async () => {
  permissions = ['expenses:submit'];
  GET.mockResolvedValue(ok({ data: [bill({ status: 'issued', number: 'BIL-2026-0002', contact_name: 'Ahmad Khalil', claimant_profile_id: 7 })] }));
  await renderAsync(<ExpensesPage />);

  expect(await screen.findByText('BIL-2026-0002')).toBeInTheDocument();
  expect(screen.getByText('Your expense claims')).toBeInTheDocument();
  expect(GET).toHaveBeenCalledWith('/api/v1/accounting/expense-claims', { params: { query: { limit: 100 } } });
  expect(GET).not.toHaveBeenCalledWith('/api/v1/accounting/petty-cash', expect.anything());
  expect(screen.queryByTestId('petty-new')).toBeNull();
  expect(screen.getByTestId('claim-new')).toBeInTheDocument();
});

it('sends a claim with each line’s amount in minor units', async () => {
  permissions = ['expenses:submit'];
  GET.mockResolvedValue(ok({ data: [] }));
  POST.mockResolvedValue(ok({ data: bill() }, 201));
  await renderAsync(<ExpensesPage />);

  fireEvent.click(screen.getByTestId('claim-new'));
  const dialog = screen.getByTestId('claim-dialog');
  fireEvent.change(within(dialog).getByLabelText('What for'), { target: { value: 'Taxi to the supplier' } });
  fireEvent.change(within(dialog).getByLabelText('Paid, with tax'), { target: { value: '7.5' } });
  await act(async () => {
    fireEvent.click(within(dialog).getByTestId('expense-save'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
  const [path, request] = POST.mock.calls[0] as [string, { body: Record<string, unknown> }];
  expect(path).toBe('/api/v1/accounting/expense-claims');
  expect(request.body).toMatchObject({ lines: [{ description: 'Taxi to the supplier', amount_minor: 7500 }] });
});

it('sends a claim line at no tax unless its receipt shows a rate', async () => {
  permissions = ['expenses:submit'];
  GET.mockImplementation((path: string) =>
    Promise.resolve(
      path === '/api/v1/accounting/tax-codes'
        ? ok({
            data: [
              { id: 4, code: 'JO-GST-IN-16', name: 'Sales tax on purchases 16%', direction: 'input', rate_bp: 1600, treatment: 'standard', archived: false },
              { id: 5, code: 'JO-GST-IN-0', name: 'Zero-rated purchases', direction: 'input', rate_bp: 0, treatment: 'zero', archived: false },
              { id: 6, code: 'JO-EXEMPT-IN', name: 'Exempt purchases', direction: 'input', rate_bp: 0, treatment: 'exempt', archived: false },
            ],
          })
        : ok({ data: [] })
    )
  );
  POST.mockResolvedValue(ok({ data: bill() }, 201));
  await renderAsync(<ExpensesPage />);

  await act(async () => {
    fireEvent.click(screen.getByTestId('claim-new'));
  });
  await waitFor(() => expect(GET).toHaveBeenCalledWith('/api/v1/accounting/tax-codes', { params: { query: { direction: 'input' } } }));
  const dialog = screen.getByTestId('claim-dialog');
  expect(within(dialog).getByTestId('expense-tax')).toHaveTextContent('No tax');
  fireEvent.change(within(dialog).getByLabelText('What for'), { target: { value: 'Taxi' } });
  fireEvent.change(within(dialog).getByLabelText('Paid, with tax'), { target: { value: '7.5' } });
  await act(async () => {
    fireEvent.click(within(dialog).getByTestId('expense-save'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
  const [, request] = POST.mock.calls[0] as [string, { body: Record<string, unknown> }];
  expect(request.body).toMatchObject({ lines: [{ description: 'Taxi', amount_minor: 7500, tax_code: 6 }] });
});

it('shows an accountant the petty cash box and everyone’s claims', async () => {
  GET.mockImplementation((path: string) =>
    Promise.resolve(path === '/api/v1/accounting/petty-cash' ? ok({ data: { account_id: 3, code: '1120', balance_minor: 45250, currency: 'JOD' } }) : ok({ data: [] }))
  );
  await renderAsync(<ExpensesPage />);

  expect(await screen.findByTestId('petty-cash')).toHaveTextContent('JOD 45.250');
  expect(screen.getByText('Expense claims')).toBeInTheDocument();
  expect(GET).toHaveBeenCalledWith('/api/v1/accounting/expense-claims', { params: { query: { all: 'true', limit: 100 } } });
});

it('refuses Expenses to someone with none of its permissions', () => {
  permissions = ['invoices:read'];
  render(<ExpensesPage />);
  expect(screen.getByText(/You don’t have access to expenses/)).toBeInTheDocument();
});
