/**
 * The books as the web uses them (WHIT-1318, design section 32): invoices and
 * credit notes, payments received, cheques, transfers, statements and the
 * aged view. Types come from the generated schema; every call goes through
 * the typed `api` client, which carries the session cookie and refreshes it.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state);
 * a refused write keeps the server's sentence for 409 and 422, which says what
 * to change (a closed month, an invoice that is no longer a draft), and its
 * `code` for the screen to branch on.
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type Invoice = Schemas['AccountingInvoice'];
export type InvoiceLine = Schemas['AccountingInvoiceLine'];
export type InvoiceRequest = Schemas['AccountingInvoiceRequest'];
export type InvoiceLineRequest = InvoiceRequest['lines'][number];
export type CreditNoteRequest = Schemas['AccountingCreditNoteRequest'];
export type InvoiceStatus = Invoice['status'];
export type InvoiceSettings = Schemas['AccountingInvoiceSettings'];
export type Payment = Schemas['AccountingPayment'];
export type PaymentRequest = Schemas['AccountingPaymentRequest'];
export type PaymentMethod = Payment['method'];
export type TransferRequest = Schemas['AccountingTransferRequest'];
export type TaxCode = Schemas['AccountingTaxCode'];
export type Account = Schemas['AccountingAccount'];
export type CustomerStatement = Schemas['AccountingCustomerStatement'];
export type AgedReceivables = Schemas['AccountingAgedReceivables'];

export const ACCOUNTING_READ = 'accounting:read';
export const ACCOUNTING_POST = 'accounting:post';
export const ACCOUNTING_CLOSE = 'accounting:close';
export const ACCOUNTING_SETTINGS = 'accounting:settings';
export const INVOICES_READ = 'invoices:read';
export const INVOICES_WRITE = 'invoices:write';
export const BILLS_READ = 'bills:read';
export const BILLS_WRITE = 'bills:write';
export const PAYMENTS_READ = 'payments:read';
export const PAYMENTS_WRITE = 'payments:write';

/** The statuses the invoice list filters by; `overdue` is a filter, not a stored status. */
export const INVOICE_FILTERS = ['draft', 'waiting_approval', 'issued', 'partly_paid', 'overdue', 'paid', 'credited', 'cancelled'] as const;
export type InvoiceFilter = (typeof INVOICE_FILTERS)[number];

/** How money arrives, in the order the form offers them. */
export const PAYMENT_METHODS: PaymentMethod[] = ['cash', 'bank_transfer', 'cliq', 'card', 'cheque', 'whity_pay', 'other'];

/** A refused accounting request, with the HTTP status and code the screen branches on. */
export class AccountingRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly code: string | null = null
  ) {
    super(message);
    this.name = 'AccountingRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function serverText(error: unknown): string | null {
  const text = (error as { error?: unknown } | null | undefined)?.error;
  return typeof text === 'string' && text !== '' ? text : null;
}

function serverCode(error: unknown): string | null {
  const e = error as { code?: unknown; details?: { code?: unknown; reason?: unknown } } | null | undefined;
  if (typeof e?.details?.code === 'string') return e.details.code;
  if (typeof e?.details?.reason === 'string') return e.details.reason;
  return typeof e?.code === 'string' ? e.code : null;
}

function refused(result: Result, fallback: string): AccountingRequestError {
  return new AccountingRequestError(fallback, result.response.status, serverText(result.error), serverCode(result.error));
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

/** One key per attempt, so a retried click records a payment once. */
export function idempotencyKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `k${Date.now()}${Math.random().toString(16).slice(2)}`;
}

const none = {} as never;

export const accountingApi = {
  // ── Invoices and credit notes (A2a) ─────────────────────────────────────
  invoices: async (
    p: {
      status?: InvoiceFilter | null;
      kind?: 'sale' | 'sale_credit';
      contactId?: number;
      q?: string;
      limit?: number;
      offset?: number;
    } = {}
  ) =>
    read<Invoice[]>(
      await api.GET('/api/v1/accounting/invoices', {
        params: {
          query: {
            ...(p.status ? { status: p.status } : {}),
            ...(p.kind ? { kind: p.kind } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
            ...(p.q ? { q: p.q } : {}),
            limit: p.limit ?? 100,
            ...(p.offset ? { offset: p.offset } : {}),
          },
        },
      }),
      'The invoices could not be loaded'
    ),
  invoice: async (id: number) =>
    read<Invoice>(
      await api.GET('/api/v1/accounting/invoices/{id}', {
        params: { path: { id } },
      }),
      'The invoice could not be loaded'
    ),
  createInvoice: async (body: InvoiceRequest) => send<Invoice>(await api.POST('/api/v1/accounting/invoices', { body }), 'The invoice could not be saved'),
  updateInvoice: async (id: number, body: Partial<InvoiceRequest>) =>
    send<Invoice>(
      await api.PATCH('/api/v1/accounting/invoices/{id}', {
        params: { path: { id } },
        body,
      }),
      'The invoice could not be saved'
    ),
  issueInvoice: async (id: number) =>
    send<Invoice>(
      await api.POST('/api/v1/accounting/invoices/{id}/issue', {
        params: { path: { id } },
        body: none,
      }),
      'The invoice could not be issued'
    ),
  cancelInvoice: async (id: number) =>
    send<Invoice>(
      await api.POST('/api/v1/accounting/invoices/{id}/cancel', {
        params: { path: { id } },
        body: none,
      }),
      'The draft could not be cancelled'
    ),
  creditInvoice: async (id: number, body: CreditNoteRequest) =>
    send<Invoice>(
      await api.POST('/api/v1/accounting/invoices/{id}/credit-notes', {
        params: { path: { id } },
        body,
      }),
      'The credit note could not be issued'
    ),
  invoiceSettings: async () => read<InvoiceSettings>(await api.GET('/api/v1/accounting/invoice-settings', {}), 'The invoice settings could not be loaded'),
  taxCodes: async (direction?: 'output' | 'input') =>
    read<TaxCode[]>(
      await api.GET('/api/v1/accounting/tax-codes', {
        params: { query: direction ? { direction } : {} },
      }),
      'The tax codes could not be loaded'
    ),

  // ── Payments received, cheques and transfers (A2b) ───────────────────────
  payments: async (
    p: {
      direction?: 'in' | 'out' | 'transfer' | null;
      contactId?: number;
      method?: PaymentMethod | null;
      chequeStatus?: 'waiting' | 'cleared' | 'bounced' | null;
      q?: string;
      limit?: number;
    } = {}
  ) =>
    read<Payment[]>(
      await api.GET('/api/v1/accounting/payments', {
        params: {
          query: {
            ...(p.direction ? { direction: p.direction } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
            ...(p.method ? { method: p.method } : {}),
            ...(p.chequeStatus ? { cheque_status: p.chequeStatus } : {}),
            ...(p.q ? { q: p.q } : {}),
            limit: p.limit ?? 100,
          },
        },
      }),
      'The payments could not be loaded'
    ),
  payment: async (id: number) =>
    read<Payment>(
      await api.GET('/api/v1/accounting/payments/{id}', {
        params: { path: { id } },
      }),
      'The payment could not be loaded'
    ),
  receive: async (body: PaymentRequest) => send<Payment>(await api.POST('/api/v1/accounting/payments', { body }), 'The payment could not be recorded'),
  allocate: async (id: number, invoiceId: number, amountMinor?: number) =>
    send<Payment>(
      await api.POST('/api/v1/accounting/payments/{id}/allocations', {
        params: { path: { id } },
        body: {
          invoice_id: invoiceId,
          ...(amountMinor !== undefined ? { amount_minor: amountMinor } : {}),
        },
      }),
      'The invoice could not be settled'
    ),
  deposit: async (id: number, depositedOn?: string) =>
    send<Payment>(
      await api.POST('/api/v1/accounting/payments/{id}/deposit', {
        params: { path: { id } },
        body: depositedOn ? { deposited_on: depositedOn } : {},
      }),
      'The cheque could not be deposited'
    ),
  bounce: async (id: number, body: { bounced_on?: string; fee_minor?: number; note?: string }) =>
    send<Payment>(
      await api.POST('/api/v1/accounting/payments/{id}/bounce', {
        params: { path: { id } },
        body,
      }),
      'The bounce could not be recorded'
    ),
  transfer: async (body: TransferRequest) => send<Payment>(await api.POST('/api/v1/accounting/transfers', { body }), 'The transfer could not be recorded'),

  // ── Reading the books ───────────────────────────────────────────────────
  accounts: async (p: { archived?: boolean } = {}) =>
    read<Account[]>(
      await api.GET('/api/v1/accounting/accounts', {
        params: { query: p.archived ? { archived: 'true' } : {} },
      }),
      'The accounts could not be loaded'
    ),
  customerStatement: async (contactId: number, range: { from?: string; to?: string } = {}) =>
    read<CustomerStatement>(
      await api.GET('/api/v1/accounting/customers/{id}/statement', {
        params: { path: { id: contactId }, query: range },
      }),
      'The statement could not be loaded'
    ),
  agedReceivables: async (p: { asOf?: string; contactId?: number } = {}) =>
    read<AgedReceivables>(
      await api.GET('/api/v1/accounting/reports/aged-receivables', {
        params: {
          query: {
            ...(p.asOf ? { as_of: p.asOf } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
          },
        },
      }),
      'What customers owe could not be loaded'
    ),
};

/** The server's sentence for a refusal worth showing (409, 422), else our own words. */
export function accountingErrorText(error: unknown): string {
  if (error instanceof AccountingRequestError) {
    return (error.status === 422 || error.status === 409) && error.serverMessage !== null ? error.serverMessage : error.message;
  }
  return error instanceof Error ? error.message : String(error);
}

/** Today as YYYY-MM-DD in the person's own time zone. */
export function today(): string {
  return isoDay(new Date());
}

export function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/** Cash and bank accounts money can be in or move between (not groups, not archived). */
export function moneyAccounts(accounts: Account[]): Account[] {
  return accounts.filter((a) => a.type === 'asset' && !a.is_group && a.archived_at === null && ['bank', 'cash'].includes(a.subtype));
}
