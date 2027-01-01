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
import { api, apiFetch } from '@/lib/api/client';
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
export type TaxCodeItems = Schemas['AccountingTaxCodeItems'];
export type Account = Schemas['AccountingAccount'];
export type CustomerStatement = Schemas['AccountingCustomerStatement'];
export type AgedReceivables = Schemas['AccountingAgedReceivables'];
export type BillRequest = Schemas['AccountingBillRequest'];
export type BillSettings = Schemas['AccountingBillSettings'];
export type ExpenseClaimRequest = Schemas['AccountingExpenseClaimRequest'];
export type PettyCash = Schemas['AccountingPettyCash'];
export type ReimburseRequest = Schemas['AccountingReimburseRequest'];
export type Books = Schemas['AccountingBooks'];
export type AccountRequest = Schemas['AccountingAccountRequest'];
export type AccountChanges = Schemas['AccountingAccountChanges'];
export type Statement = Schemas['AccountingStatement'];
export type Journal = Schemas['AccountingJournal'];
export type Entry = Schemas['AccountingEntry'];
export type ManualEntry = Schemas['AccountingManualEntry'];
export type ManualEntryRequest = Schemas['AccountingManualEntryRequest'];
export type Period = Schemas['AccountingPeriod'];
export type TrialBalance = Schemas['AccountingTrialBalance'];
export type TaxCodeRequest = Schemas['AccountingTaxCodeRequest'];
export type StockStatus = Schemas['AccountingStockStatus'];
export type Overview = Schemas['AccountingOverview'];
export type ProfitAndLoss = Schemas['AccountingProfitAndLoss'];
export type BalanceSheet = Schemas['AccountingBalanceSheet'];
export type CashFlow = Schemas['AccountingCashFlow'];
export type MonthChecklist = Schemas['AccountingMonthChecklist'];
export type Year = Schemas['AccountingYear'];
export type YearChecklist = Schemas['AccountingYearChecklist'];
export type ChecklistItem = MonthChecklist['items'][number];
export interface StockWaiting {
  items: { variant_id: number; item_id: number; item_name: string; quantity: number }[];
  moves: { move_id: number; variant_id: number; item_name: string; quantity: number; source_type: string; source_id: number | null; occurred_at: string }[];
}
/** Sales (invoices to customers) or purchases (bills from suppliers): one record shape, two sides. */
export type Side = 'sale' | 'purchase';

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
export const EXPENSES_SUBMIT = 'expenses:submit';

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
    public readonly code: string | null = null,
    /** What the server says about the refusal: `why`, `field` and what the sentence names. */
    public readonly about: Readonly<Record<string, unknown>> = {}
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
  return new AccountingRequestError(fallback, result.response.status, serverText(result.error), serverCode(result.error), (result.error as { details?: Record<string, unknown> } | null | undefined)?.details ?? {});
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

/** A list, with the branches it covers for someone who works with some of them. */
export type Covered<T> = T[] & { covers?: { id: number; name: string }[] };

function readCovered<T>(result: Result, fallback: string): Covered<T> {
  const rows = read<T[]>(result, fallback);
  const covers = (result.data as { covers?: { id: number; name: string }[] }).covers;
  return covers ? Object.assign(rows, { covers }) : rows;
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
    readCovered<Invoice>(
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
    readCovered<Payment>(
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

  // ── Supplier bills and payments made (A3a) ──────────────────────────────
  bills: async (p: { status?: InvoiceFilter | null; kind?: 'purchase' | 'purchase_credit'; contactId?: number; q?: string; limit?: number } = {}) =>
    readCovered<Invoice>(
      await api.GET('/api/v1/accounting/bills', {
        params: {
          query: {
            ...(p.status ? { status: p.status } : {}),
            ...(p.kind ? { kind: p.kind } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
            ...(p.q ? { q: p.q } : {}),
            limit: p.limit ?? 100,
          },
        },
      }),
      'The bills could not be loaded'
    ),
  bill: async (id: number) => read<Invoice>(await api.GET('/api/v1/accounting/bills/{id}', { params: { path: { id } } }), 'The bill could not be loaded'),
  createBill: async (body: BillRequest) => send<Invoice>(await api.POST('/api/v1/accounting/bills', { body }), 'The bill could not be saved'),
  updateBill: async (id: number, body: Partial<BillRequest>) =>
    send<Invoice>(await api.PATCH('/api/v1/accounting/bills/{id}', { params: { path: { id } }, body }), 'The bill could not be saved'),
  postBill: async (id: number) => send<Invoice>(await api.POST('/api/v1/accounting/bills/{id}/post', { params: { path: { id } }, body: none }), 'The bill could not be posted'),
  cancelBill: async (id: number) =>
    send<Invoice>(await api.POST('/api/v1/accounting/bills/{id}/cancel', { params: { path: { id } }, body: none }), 'The draft could not be cancelled'),
  creditBill: async (id: number, body: CreditNoteRequest) =>
    send<Invoice>(await api.POST('/api/v1/accounting/bills/{id}/credits', { params: { path: { id } }, body: body as never }), 'The supplier credit could not be recorded'),
  billSettings: async () => read<BillSettings>(await api.GET('/api/v1/accounting/bill-settings', {}), 'The bill settings could not be loaded'),
  pay: async (body: PaymentRequest) => send<Payment>(await api.POST('/api/v1/accounting/payments-made', { body }), 'The payment could not be recorded'),
  agedPayables: async (p: { asOf?: string; contactId?: number; basis?: AgedBasis } = {}) =>
    read<AgedReceivables>(
      await api.GET('/api/v1/accounting/reports/aged-payables', {
        params: {
          query: {
            ...(p.asOf ? { as_of: p.asOf } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
            ...(p.basis && p.basis !== 'due_date' ? { basis: p.basis } : {}),
          },
        },
      }),
      'What is owed to suppliers could not be loaded'
    ),
  supplierStatement: async (contactId: number, range: { from?: string; to?: string } = {}) =>
    read<CustomerStatement>(
      await api.GET('/api/v1/accounting/suppliers/{id}/statement', { params: { path: { id: contactId }, query: range } }),
      'The statement could not be loaded'
    ),

  // ── Expense claims and petty cash (A3b) ─────────────────────────────────
  expenseClaims: async (p: { all?: boolean; limit?: number } = {}) =>
    readCovered<Invoice>(
      await api.GET('/api/v1/accounting/expense-claims', { params: { query: { ...(p.all ? { all: 'true' } : {}), limit: p.limit ?? 100 } } }),
      'The expense claims could not be loaded'
    ),
  submitClaim: async (body: ExpenseClaimRequest) =>
    send<Invoice>(await api.POST('/api/v1/accounting/expense-claims', { body }), 'The expense claim could not be sent'),
  reimburse: async (id: number, body: ReimburseRequest) =>
    send<Payment>(
      await api.POST('/api/v1/accounting/expense-claims/{id}/reimburse', { params: { path: { id } }, body }),
      'The claim could not be paid back'
    ),
  pettyCash: async () => read<PettyCash>(await api.GET('/api/v1/accounting/petty-cash', {}), 'Petty cash could not be loaded'),
  pettySpend: async (body: ExpenseClaimRequest) =>
    send<{ bill: Invoice; payment: Payment }>(await api.POST('/api/v1/accounting/petty-cash/spends', { body }), 'The spend could not be recorded'),

  // ── The ledger: chart, journal, manual entries, months (A1a) ────────────
  books: async () => read<Books>(await api.GET('/api/v1/accounting/books', {}), 'The books could not be loaded'),
  account: async (id: number) => read<Account>(await api.GET('/api/v1/accounting/accounts/{id}', { params: { path: { id } } }), 'The account could not be loaded'),
  createAccount: async (body: AccountRequest) => send<Account>(await api.POST('/api/v1/accounting/accounts', { body }), 'The account could not be added'),
  updateAccount: async (id: number, body: AccountChanges) =>
    send<Account>(await api.PATCH('/api/v1/accounting/accounts/{id}', { params: { path: { id } }, body }), 'The account could not be saved'),
  archiveAccount: async (id: number) =>
    send<Account>(await api.POST('/api/v1/accounting/accounts/{id}/archive', { params: { path: { id } }, body: none }), 'The account could not be archived'),
  restoreAccount: async (id: number) =>
    send<Account>(await api.POST('/api/v1/accounting/accounts/{id}/restore', { params: { path: { id } }, body: none }), 'The account could not be restored'),
  accountStatement: async (id: number, p: { from?: string; to?: string; afterDate?: string; afterLine?: number } = {}) =>
    read<Statement>(
      await api.GET('/api/v1/accounting/accounts/{id}/statement', {
        params: {
          path: { id },
          query: {
            ...(p.from ? { from: p.from } : {}),
            ...(p.to ? { to: p.to } : {}),
            ...(p.afterDate ? { after_date: p.afterDate } : {}),
            ...(p.afterLine ? { after_line: p.afterLine } : {}),
          },
        },
      }),
      'The statement could not be loaded'
    ),
  journals: async () => read<Journal[]>(await api.GET('/api/v1/accounting/journals', {}), 'The journals could not be loaded'),
  entries: async (p: { journalId?: number; from?: string; to?: string; beforeId?: number; limit?: number } = {}) =>
    read<Entry[]>(
      await api.GET('/api/v1/accounting/entries', {
        params: {
          query: {
            ...(p.journalId ? { journal_id: p.journalId } : {}),
            ...(p.from ? { from: p.from } : {}),
            ...(p.to ? { to: p.to } : {}),
            ...(p.beforeId ? { before_id: p.beforeId } : {}),
            limit: p.limit ?? 50,
          },
        },
      }),
      'The entries could not be loaded'
    ),
  entry: async (id: number) => read<Entry>(await api.GET('/api/v1/accounting/entries/{id}', { params: { path: { id } } }), 'The entry could not be loaded'),
  reverseEntry: async (id: number, body: { note?: string; date?: string }) =>
    send<Entry>(await api.POST('/api/v1/accounting/entries/{id}/reverse', { params: { path: { id } }, body }), 'The entry could not be reversed'),
  manualEntries: async (status?: 'draft' | 'posted' | 'cancelled') =>
    read<ManualEntry[]>(
      await api.GET('/api/v1/accounting/manual-entries', { params: { query: { ...(status ? { status } : {}), limit: 100 } } }),
      'The manual entries could not be loaded'
    ),
  manualEntry: async (id: number) =>
    read<ManualEntry>(await api.GET('/api/v1/accounting/manual-entries/{id}', { params: { path: { id } } }), 'The entry could not be loaded'),
  createManualEntry: async (body: ManualEntryRequest) =>
    send<ManualEntry>(await api.POST('/api/v1/accounting/manual-entries', { body }), 'The entry could not be saved'),
  updateManualEntry: async (id: number, body: ManualEntryRequest) =>
    send<ManualEntry>(await api.PATCH('/api/v1/accounting/manual-entries/{id}', { params: { path: { id } }, body }), 'The entry could not be saved'),
  postManualEntry: async (id: number) =>
    send<ManualEntry>(await api.POST('/api/v1/accounting/manual-entries/{id}/post', { params: { path: { id } }, body: none }), 'The entry could not be posted'),
  cancelManualEntry: async (id: number) =>
    send<ManualEntry>(await api.POST('/api/v1/accounting/manual-entries/{id}/cancel', { params: { path: { id } }, body: none }), 'The draft could not be cancelled'),
  periods: async (year?: number) =>
    read<Period[]>(await api.GET('/api/v1/accounting/periods', { params: { query: year ? { year } : {} } }), 'The months could not be loaded'),
  closePeriod: async (id: number) =>
    send<Period>(await api.POST('/api/v1/accounting/periods/{id}/close', { params: { path: { id } }, body: none }), 'The month could not be closed'),
  reopenPeriod: async (id: number, reason: string) =>
    send<Period>(await api.POST('/api/v1/accounting/periods/{id}/reopen', { params: { path: { id } }, body: { reason } }), 'The month could not be reopened'),
  trialBalance: async (p: { from?: string; to?: string } = {}) =>
    read<TrialBalance>(
      await api.GET('/api/v1/accounting/reports/trial-balance', { params: { query: { ...(p.from ? { from: p.from } : {}), ...(p.to ? { to: p.to } : {}) } } }),
      'The trial balance could not be loaded'
    ),

  // ── Settings: tax codes, invoice and bill settings, stock in the books ──
  createTaxCode: async (body: TaxCodeRequest) => send<TaxCode>(await api.POST('/api/v1/accounting/tax-codes', { body }), 'The tax code could not be added'),
  taxCodeItems: async (id: number) =>
    read<TaxCodeItems>(await api.GET('/api/v1/accounting/tax-codes/{id}/items', { params: { path: { id } } }), 'The items could not be counted'),
  /** Its items keep it, unless they are moved to another code. */
  archiveTaxCode: async (id: number, moveItemsTo: number | null = null) =>
    send<TaxCode & { items_moved: number }>(
      await api.POST('/api/v1/accounting/tax-codes/{id}/archive', { params: { path: { id } }, body: moveItemsTo === null ? {} : { move_items_to: moveItemsTo } }),
      'The tax code could not be archived'
    ),
  restoreTaxCode: async (id: number) =>
    send<TaxCode>(await api.POST('/api/v1/accounting/tax-codes/{id}/restore', { params: { path: { id } }, body: none }), 'The tax code could not be restored'),
  allTaxCodes: async () =>
    read<TaxCode[]>(await api.GET('/api/v1/accounting/tax-codes', { params: { query: { archived: 'true' } } }), 'The tax codes could not be loaded'),
  updateInvoiceSettings: async (body: InvoiceSettings) =>
    send<InvoiceSettings>(await api.PATCH('/api/v1/accounting/invoice-settings', { body }), 'The invoice settings could not be saved'),
  stock: async () => read<StockStatus>(await api.GET('/api/v1/accounting/stock', {}), 'Stock in the books could not be loaded'),
  setStock: async (on: boolean) =>
    send<StockStatus>(await api.PATCH('/api/v1/accounting/stock', { body: { stock_in_books: on } as never }), 'Stock in the books could not be changed'),
  stockWaiting: async () => read<StockWaiting>(await api.GET('/api/v1/accounting/stock/waiting', {}), 'What is waiting for a cost could not be loaded'),
  stockCost: async (body: { variant_id: number; unit_cost_minor: number }) =>
    send<unknown>(await api.POST('/api/v1/accounting/stock/costs', { body: body as never }), 'The cost could not be saved'),

  // ── Reports and closing (A5) ────────────────────────────────────────────
  overview: async () => read<Overview>(await api.GET('/api/v1/accounting/overview', {}), 'The overview could not be loaded'),
  /** The branches to report on; `limited` for someone who works with those and not the whole company. */
  branches: async (): Promise<{ list: Branch[]; limited: boolean }> => {
    const result = await api.GET('/api/v1/accounting/branches', {});
    return { list: read<Branch[]>(result, 'The branches could not be loaded'), limited: result.data?.limited === true };
  },
  profitAndLoss: async (p: { from: string; to: string; compare?: 'previous_period' | 'previous_year' | null; months?: boolean; ouId?: number | null }) =>
    read<ProfitAndLoss>(
      await api.GET('/api/v1/accounting/reports/profit-and-loss', {
        params: {
          query: {
            from: p.from,
            to: p.to,
            ...(p.compare ? { compare: p.compare } : {}),
            ...(p.months ? { months: 'true' } : {}),
            ...(p.ouId ? { ou_id: p.ouId } : {}),
          },
        },
      }),
      'Profit and loss could not be loaded'
    ),
  balanceSheet: async (p: { asOf: string; compare?: boolean; ouId?: number | null }) =>
    read<BalanceSheet>(
      await api.GET('/api/v1/accounting/reports/balance-sheet', {
        params: { query: { as_of: p.asOf, ...(p.compare ? { compare: 'previous_year' } : {}), ...(p.ouId ? { ou_id: p.ouId } : {}) } },
      }),
      'The balance sheet could not be loaded'
    ),
  cashFlow: async (p: { from: string; to: string; ouId?: number | null }) =>
    read<CashFlow>(
      await api.GET('/api/v1/accounting/reports/cash-flow', { params: { query: { from: p.from, to: p.to, ...(p.ouId ? { ou_id: p.ouId } : {}) } } }),
      'The cash flow could not be loaded'
    ),
  /**
   * A money report as an Excel workbook, through the workspace reports
   * (`money_<report>`), for the same choices the screen shows.
   */
  reportWorkbook: async (report: MoneyReportKey, query: MoneyReportQuery): Promise<Blob> => {
    const result = await api.GET('/api/v1/reports/{source}/spreadsheet', {
      params: { path: { source: `money_${report}` }, query: reportQuery(query) as never },
      parseAs: 'blob',
    });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result as Result, 'The workbook could not be made');
    return result.data as unknown as Blob;
  },
  /**
   * A money report printed as a document (the workspace's report layout),
   * answered as the PDF to save; null when the document was recorded but its
   * PDF is still being made (find it in Documents).
   */
  reportPdf: async (report: MoneyReportKey, query: MoneyReportQuery): Promise<Blob | null> => {
    const issued = send<{ document_id: number; content_url?: string | null }>(
      await api.POST('/api/v1/reports/{source}/document', {
        params: { path: { source: `money_${report}` } },
        body: { query: reportQuery(query) } as never,
      }),
      'The PDF could not be made'
    );
    if (!issued.content_url) return null;
    const response = await apiFetch(issued.content_url);
    if (!response.ok) throw new AccountingRequestError('The PDF could not be downloaded', response.status, null, null);
    return response.blob();
  },
  monthChecklist: async (id: number) =>
    read<MonthChecklist>(await api.GET('/api/v1/accounting/periods/{id}/checklist', { params: { path: { id } } }), 'The checklist could not be loaded'),
  years: async () => read<Year[]>(await api.GET('/api/v1/accounting/years', {}), 'The years could not be loaded'),
  yearChecklist: async (id: number) =>
    read<YearChecklist>(await api.GET('/api/v1/accounting/years/{id}/checklist', { params: { path: { id } } }), 'The checklist could not be loaded'),
  closeYear: async (id: number) =>
    send<Year>(await api.POST('/api/v1/accounting/years/{id}/close', { params: { path: { id } }, body: none }), 'The year could not be closed'),
  /** Owners only (WHIT-1462): reverses the closing entry and opens the year again. */
  reopenYear: async (id: number, reason: string) =>
    send<Year>(await api.POST('/api/v1/accounting/years/{id}/reopen', { params: { path: { id } }, body: { reason } }), 'The year could not be reopened'),
  /** A CSV for the accountant, as a file to save. */
  exportCsv: async (kind: 'entries' | 'trial-balance', range: { from: string; to: string }): Promise<Blob> => {
    const path = kind === 'entries' ? '/api/v1/accounting/export/entries' : '/api/v1/accounting/export/trial-balance';
    const result = await api.GET(path, { params: { query: range }, parseAs: 'blob' });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result as Result, 'The export could not be made');
    return result.data as unknown as Blob;
  },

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
  agedReceivables: async (p: { asOf?: string; contactId?: number; basis?: AgedBasis } = {}) =>
    read<AgedReceivables>(
      await api.GET('/api/v1/accounting/reports/aged-receivables', {
        params: {
          query: {
            ...(p.asOf ? { as_of: p.asOf } : {}),
            ...(p.contactId ? { contact_id: p.contactId } : {}),
            ...(p.basis && p.basis !== 'due_date' ? { basis: p.basis } : {}),
          },
        },
      }),
      'What customers owe could not be loaded'
    ),

  // ── Printing and sending an invoice (WHIT-1542) ─────────────────────────
  /**
   * A sales invoice or credit note printed from the workspace's template in a
   * language; the PDF is null when this server makes no PDFs (the copy is
   * still kept in Documents).
   */
  printInvoice: async (id: number, lang: InvoicePaperLanguage): Promise<Blob | null> => {
    const result = await api.POST('/api/v1/accounting/invoices/{id}/print', { params: { path: { id } }, body: { lang }, parseAs: 'blob' });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result as Result, 'The invoice could not be printed');
    if (result.response.status === 202) return null;
    return result.data as unknown as Blob;
  },
  invoiceSends: async (id: number) =>
    read<InvoiceSends>(await api.GET('/api/v1/accounting/invoices/{id}/sends', { params: { path: { id } } }), 'Who it was sent to could not be loaded'),
  sendInvoice: async (id: number, body: { to: string; lang: InvoicePaperLanguage }) =>
    send<InvoiceSend>(await api.POST('/api/v1/accounting/invoices/{id}/send', { params: { path: { id } }, body }), 'The invoice could not be sent'),
};

/** The language an invoice is printed or sent in: the customer's, not the screen's. */
export type InvoicePaperLanguage = 'en' | 'ar' | 'both';
export type InvoiceSend = components['schemas']['AccountingInvoiceSend'];
export type InvoiceSends = components['schemas']['AccountingInvoiceSends'];

export type AgedBasis = 'due_date' | 'invoice_date';
export type Branch = { id: number; name: string; in_books: boolean };
export type MoneyReportKey = 'profit_and_loss' | 'balance_sheet' | 'cash_flow' | 'aged_receivables' | 'aged_payables' | 'trial_balance';
export type MoneyReportQuery = { from?: string; to?: string; asOf?: string; ouId?: number | null; basis?: AgedBasis };

function reportQuery(q: MoneyReportQuery): Record<string, string> {
  return {
    ...(q.from ? { from: q.from } : {}),
    ...(q.to ? { to: q.to } : {}),
    ...(q.asOf ? { as_of: q.asOf } : {}),
    ...(q.ouId ? { ou_id: String(q.ouId) } : {}),
    ...(q.basis && q.basis !== 'due_date' ? { basis: q.basis } : {}),
  };
}

/** Saves a file the browser was handed, under a name. */
export function saveFile(blob: Blob, name: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  a.click();
  URL.revokeObjectURL(url);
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
