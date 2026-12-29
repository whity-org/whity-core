/**
 * Money on the web, invoices and payments (WHIT-1318, design section 32
 * §5.2-§5.4, §9.4): the Invoices list shows each invoice's number, customer,
 * total, what is still owed and its state in plain words; a draft is issued
 * after asking; an issued invoice records a payment against itself; a
 * waiting cheque is deposited; a contact shows what they owe; and each
 * screen refuses, in plain words, a person whose role lacks its permission,
 * with no button that changes anything for someone who only reads.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const push = jest.fn();
const replace = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace }),
  useSearchParams: () => new URLSearchParams(),
}));
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast: jest.fn() }),
}));
jest.mock('@/lib/branding-context', () => ({
  useWorkspaceCurrency: () => 'JOD',
}));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({
    has: (p: string) => permissions.includes(p),
    hasPermission: (p: string) => permissions.includes(p),
    loading: false,
  }),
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

import MoneyPage from '@/app/(protected)/money/page';
import InvoicesPage from '@/app/(protected)/money/invoices/page';
import InvoicePage from '@/app/(protected)/money/invoices/[id]/page';
import PaymentsPage from '@/app/(protected)/money/payments/page';
import PaymentPage from '@/app/(protected)/money/payments/[id]/page';
import { ContactMoney } from '@/components/money/contact-money';
import { InvoiceForm } from '@/components/money/invoice-form';
import { RecordPaymentDialog } from '@/components/money/payment-dialogs';

const ok = (data: unknown, status = 200) => ({
  data,
  error: undefined,
  response: new Response(null, { status }),
});

const ALL = ['invoices:read', 'invoices:write', 'payments:read', 'payments:write', 'accounting:read'];

const invoice = (over: Record<string, unknown> = {}) => ({
  id: 12,
  kind: 'sale',
  number: null,
  status: 'draft',
  contact_id: 41,
  contact_name: 'Example Bakery',
  issue_date: '2026-11-30',
  due_date: '2026-12-30',
  overdue: false,
  currency: 'JOD',
  subtotal_minor: 100000,
  tax_minor: 16000,
  total_minor: 116000,
  due_minor: 116000,
  lines: [
    {
      id: 1,
      line_no: 1,
      description: 'Wedding cake',
      quantity: 2,
      quantity_decimals: 0,
      unit_price_minor: 50000,
      discount_bp: 0,
      net_minor: 100000,
      tax_code_id: 3,
      tax_rate_bp: 1600,
      tax_minor: 16000,
      total_minor: 116000,
      account_id: 9,
    },
  ],
  allocations: [],
  ...over,
});

const payment = (over: Record<string, unknown> = {}) => ({
  id: 5,
  direction: 'in',
  number: 'RCV-2026-0001',
  contact_id: 41,
  contact_name: 'Example Bakery',
  paid_on: '2026-11-30',
  amount_minor: 116000,
  currency: 'JOD',
  method: 'cheque',
  cheque_number: '000123',
  cheque_bank: 'Arab Bank',
  cheque_due_on: '2026-12-15',
  cheque_status: 'waiting',
  status: 'posted',
  unallocated_minor: 0,
  allocations: [
    {
      id: 1,
      invoice_id: 12,
      invoice_number: 'INV-2026-0001',
      amount_minor: 116000,
      allocated_on: '2026-11-30',
      released: false,
    },
  ],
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
  replace.mockReset();
  permissions = [...ALL];
});

it('opens the first Money tab the person may see, and refuses someone with none', async () => {
  permissions = ['payments:read'];
  await renderAsync(<MoneyPage />);
  expect(replace).toHaveBeenCalledWith('/money/payments');

  permissions = [];
  await renderAsync(<MoneyPage />);
  expect(screen.getByText(/You don’t have access to money/)).toBeInTheDocument();
});

it('lists invoices with number, customer, totals and a late state, and offers a new one', async () => {
  GET.mockResolvedValue(
    ok({
      data: [
        invoice({
          id: 13,
          number: 'INV-2026-0002',
          status: 'partly_paid',
          overdue: true,
          due_minor: 16000,
        }),
        invoice(),
      ],
    })
  );

  render(<InvoicesPage />);

  expect(await screen.findByText('INV-2026-0002')).toBeInTheDocument();
  expect(screen.getAllByText('Example Bakery')).toHaveLength(2);
  expect(screen.getAllByText('JOD 116.000').length).toBeGreaterThan(0);
  expect(screen.getByText('JOD 16.000')).toBeInTheDocument();
  expect(screen.getAllByTestId('invoice-status').map((b) => b.textContent)).toEqual(['Late', 'Draft']);
  expect(screen.getByTestId('invoice-new')).toHaveAttribute('href', '/money/invoices/new');
  expect(screen.getByTestId('money-tabs')).toHaveTextContent('Payments');
});

it('refuses the invoice screens and hides Payments’ tab for a role without them', async () => {
  permissions = ['payments:read'];
  render(<InvoicesPage />);
  expect(screen.getByText(/You don’t have access to invoices/)).toBeInTheDocument();
  expect(GET).not.toHaveBeenCalledWith('/api/v1/accounting/invoices', expect.anything());

  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);
  expect(screen.getAllByText(/You don’t have access to invoices/).length).toBeGreaterThan(0);
});

it('issues a draft only after asking, and then it is in the books', async () => {
  GET.mockResolvedValue(ok({ data: invoice() }));
  POST.mockResolvedValue(ok({ data: invoice({ status: 'issued', number: 'INV-2026-0001' }) }));
  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);

  expect(await screen.findByText('Wedding cake')).toBeInTheDocument();
  expect(screen.getByTestId('invoice-edit')).toBeInTheDocument();
  fireEvent.click(screen.getByTestId('invoice-issue'));
  expect(POST).not.toHaveBeenCalled();
  const dialog = await screen.findByRole('alertdialog');
  expect(dialog).toHaveTextContent('Example Bakery owes JOD 116.000');
  await act(async () => {
    fireEvent.click(within(dialog).getByRole('button', { name: 'Issue' }));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/accounting/invoices/{id}/issue', {
    params: { path: { id: 12 } },
    body: {},
  });
});

it('shows a reader an issued invoice with no button that changes it', async () => {
  permissions = ['invoices:read'];
  GET.mockResolvedValue(ok({ data: invoice({ status: 'issued', number: 'INV-2026-0001' }) }));
  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);

  expect(await screen.findByText('Wedding cake')).toBeInTheDocument();
  expect(screen.queryByTestId('invoice-record-payment')).toBeNull();
  expect(screen.queryByTestId('invoice-credit')).toBeNull();
  expect(screen.queryByTestId('invoice-issue')).toBeNull();
  expect(screen.queryByTestId('invoice-send')).toBeNull();
  expect(screen.getByTestId('invoice-print')).toBeInTheDocument();
});

it('sends an issued invoice by email to the address shown, which can be changed, in the language chosen (WHIT-1542)', async () => {
  GET.mockImplementation((path: string) =>
    Promise.resolve(
      path.endsWith('/sends')
        ? ok({
            data: {
              suggested_to: 'orders@example-bakery.test',
              language: 'en',
              sends: [
                { id: 1, sent_to: 'old@example-bakery.test', language: 'ar', document_id: 5, attached: true, sent_by_profile_id: 2, sent_by_name: 'Awss Haddad', by_agent: true, sent_at: '2026-12-01 09:00:00' },
              ],
            },
          })
        : ok({ data: invoice({ status: 'issued', number: 'INV-2026-0001' }) })
    )
  );
  POST.mockResolvedValue(ok({ data: { id: 2 } }, 201));
  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);

  const sent = await screen.findByTestId('invoice-sends');
  expect(sent).toHaveTextContent('old@example-bakery.test');
  expect(sent).toHaveTextContent('Proposed by an agent, approved by Awss Haddad');

  fireEvent.click(screen.getByTestId('invoice-send'));
  const to = screen.getByTestId('invoice-send-to') as HTMLInputElement;
  expect(to.value).toBe('orders@example-bakery.test');
  fireEvent.change(to, { target: { value: 'accounts@example-bakery.test' } });
  fireEvent.click(screen.getByTestId('invoice-send-lang-ar'));
  await act(async () => {
    fireEvent.click(screen.getByTestId('invoice-send-confirm'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
  const [path, request] = POST.mock.calls[0] as [string, { params: { path: { id: number } }; body: Record<string, unknown> }];
  expect(path).toBe('/api/v1/accounting/invoices/{id}/send');
  expect(request.params.path.id).toBe(12);
  expect(request.body).toEqual({ to: 'accounts@example-bakery.test', lang: 'ar' });
});

it('offers no sending on a draft', async () => {
  GET.mockResolvedValue(ok({ data: invoice() }));
  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);

  expect(await screen.findByTestId('invoice-issue')).toBeInTheDocument();
  expect(screen.queryByTestId('invoice-send')).toBeNull();
  expect(screen.queryByTestId('invoice-print')).toBeNull();
  expect(GET.mock.calls.some(([path]) => String(path).endsWith('/sends'))).toBe(false);
});

it('records a payment against an issued invoice, for what it still owes', async () => {
  GET.mockResolvedValue(ok({ data: invoice({ status: 'issued', number: 'INV-2026-0001' }) }));
  POST.mockResolvedValue(ok({ data: payment({ method: 'cash', cheque_status: null }) }, 201));
  await renderAsync(<InvoicePage params={Promise.resolve({ id: '12' })} />);

  fireEvent.click(await screen.findByTestId('invoice-record-payment'));
  expect(screen.getByTestId('payment-record-dialog')).toHaveTextContent('It settles invoice INV-2026-0001');
  await act(async () => {
    fireEvent.click(screen.getByTestId('payment-record-confirm'));
  });
  await waitFor(() => expect(POST).toHaveBeenCalled());
  const [path, request] = POST.mock.calls[0] as [string, { body: Record<string, unknown> }];
  expect(path).toBe('/api/v1/accounting/payments');
  expect(request.body).toMatchObject({
    contact_id: 41,
    amount_minor: 116000,
    method: 'cash',
    invoice_id: 12,
  });
  expect(typeof request.body.idempotency_key).toBe('string');
});

it('lists payments and offers Record payment and Move money only to those who may', async () => {
  GET.mockResolvedValue(ok({ data: [payment()] }));
  render(<PaymentsPage />);
  expect(await screen.findByText('RCV-2026-0001')).toBeInTheDocument();
  expect(screen.getByText('Cheque to collect')).toBeInTheDocument();
  expect(screen.getByTestId('payment-new')).toBeInTheDocument();
  expect(screen.getByTestId('transfer-new')).toBeInTheDocument();

  permissions = ['payments:read'];
  render(<PaymentsPage />);
  await waitFor(() => expect(screen.getAllByText('RCV-2026-0001').length).toBe(2));
  expect(screen.getAllByTestId('payment-new')).toHaveLength(1);
});

it('deposits a waiting cheque from its page', async () => {
  GET.mockResolvedValue(ok({ data: payment() }));
  POST.mockResolvedValue(ok({ data: payment({ cheque_status: 'cleared' }) }));
  await renderAsync(<PaymentPage params={Promise.resolve({ id: '5' })} />);

  expect(await screen.findByText('INV-2026-0001')).toBeInTheDocument();
  fireEvent.click(screen.getByTestId('cheque-deposit'));
  await act(async () => {
    fireEvent.click(screen.getByTestId('cheque-deposit-confirm'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/accounting/payments/{id}/deposit', expect.objectContaining({ params: { path: { id: 5 } } }));
});

it('shows on a contact what they owe, with their invoices', async () => {
  GET.mockImplementation((path: string) => {
    if (path === '/api/v1/accounting/reports/aged-receivables') {
      return Promise.resolve(
        ok({
          data: {
            as_of: '2026-11-30',
            currency: 'JOD',
            rows: [
              {
                contact_id: 41,
                contact_name: 'Example Bakery',
                not_due: 100000,
                days_1_30: 16000,
                balance_minor: 116000,
              },
            ],
            totals: { balance_minor: 116000 },
          },
        })
      );
    }
    return Promise.resolve(ok({ data: [invoice({ status: 'issued', number: 'INV-2026-0001' })] }));
  });
  await renderAsync(<ContactMoney contactId={41} />);

  expect(await screen.findByText('INV-2026-0001')).toBeInTheDocument();
  expect(screen.getByTestId('contact-balance')).toHaveTextContent('Owes you JOD 116.000');
  expect(screen.getByTestId('contact-balance')).toHaveTextContent('of which late JOD 16.000');
  expect(screen.getByTestId('contact-new-invoice')).toHaveAttribute('href', '/money/invoices/new?customer=41');
});

it('shows nothing about money on a contact to someone with no money permission', async () => {
  permissions = ['contacts:read'];
  const { container } = render(<ContactMoney contactId={41} />);
  expect(container).toBeEmptyDOMElement();
  expect(GET).not.toHaveBeenCalled();
});

it('says which branches a list covers, and only to someone who works with some', async () => {
  const covers = [{ id: 71, name: 'North shop' }];
  GET.mockResolvedValue(ok({ data: [invoice({ number: 'INV-2026-0002' })], covers }));
  const { unmount } = render(<InvoicesPage />);
  expect(await screen.findByTestId('covers-note')).toHaveTextContent('North shop');
  unmount();

  GET.mockResolvedValue(ok({ data: [payment()], covers }));
  const payments = render(<PaymentsPage />);
  expect(await screen.findByTestId('covers-note')).toBeInTheDocument();
  expect(screen.queryByTestId('transfer-new')).toBeNull();
  payments.unmount();

  GET.mockResolvedValue(ok({ data: [invoice({ number: 'INV-2026-0002' })] }));
  render(<InvoicesPage />);
  expect(await screen.findByText('INV-2026-0002')).toBeInTheDocument();
  expect(screen.queryByTestId('covers-note')).toBeNull();
});

it('asks someone who works with some branches which invoice a payment is for', async () => {
  GET.mockResolvedValue(ok({ data: [invoice({ status: 'issued', number: 'INV-2026-0001' })], covers: [{ id: 71, name: 'North shop' }] }));
  await renderAsync(<RecordPaymentDialog currency="JOD" customerId={41} onOpenChange={() => {}} onRecorded={() => {}} />);
  expect(await screen.findByTestId('payment-settles')).toBeInTheDocument();
  await act(async () => {
    fireEvent.click(screen.getByTestId('payment-record-confirm'));
  });
  expect(screen.getByText('Choose the invoice this pays.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
});

it('asks someone who writes for several branches which one an invoice is for', async () => {
  const save = jest.fn().mockResolvedValue(undefined);
  const branches = [
    { id: 71, name: 'North shop' },
    { id: 72, name: 'South shop' },
  ];
  GET.mockImplementation((path: string) => Promise.resolve(ok({ data: path.endsWith('invoice-settings') ? { branches } : [] })));
  const form = (ouId: number | null) => (
    <InvoiceForm
      invoice={invoice({ lines: invoice().lines.map((l) => ({ ...l, ou_id: ouId })) }) as never}
      currency="JOD"
      saveLabel="Save"
      onSave={save}
      onCancel={() => {}}
    />
  );
  const first = render(form(null));
  expect(await screen.findByTestId('invoice-branch')).toBeInTheDocument();
  fireEvent.click(screen.getByTestId('invoice-save'));
  expect(await screen.findByText('Choose the branch.')).toBeInTheDocument();
  expect(save).not.toHaveBeenCalled();
  first.unmount();

  render(form(72));
  expect(await screen.findByTestId('invoice-branch')).toHaveTextContent('South shop');
  fireEvent.click(screen.getByTestId('invoice-save'));
  await waitFor(() => expect(save).toHaveBeenCalled());
  expect(save.mock.calls[0][0].lines[0].ou_id).toBe(72);
});
