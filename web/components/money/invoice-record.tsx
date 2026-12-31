'use client';

/**
 * One sales invoice or credit note, or one supplier bill or supplier credit
 * (WHIT-1318, design section 32 §5.2-§5.3), on section 21's record page until
 * the brand team's card arrives. The two sides share the record; the words,
 * the routes and the permissions follow `side`.
 *
 * The one main button follows the state:
 * - a draft: Issue (an invoice) or Post (a bill). It takes the next number and
 *   goes into the books, and never changes after that, so it asks first.
 *   Change and Cancel draft sit beside it; cancelling asks.
 * - money owed: Record payment (an invoice), Pay (a bill), or Pay back (an
 *   expense claim, which is a bill from a member of staff). A credit note or
 *   supplier credit corrects it instead of a change.
 *
 * Below: the lines with each line's tax, the totals in the record's own
 * currency (CU.1-CU.4), and what has settled it (payments, credits).
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable, phoneTotal } from '@/components/money/phone-figures';
import { InvoiceForm } from '@/components/money/invoice-form';
import { InvoiceStatus, useInvoiceStatusLabel } from '@/components/money/money-status';
import { CreditNoteDialog, RecordPaymentDialog, ReimburseDialog } from '@/components/money/payment-dialogs';
import { InvoicePrintMenu, InvoiceSendButton, InvoiceSendDialog, InvoiceSendsSection, useInvoiceSends } from '@/components/money/invoice-papers';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { moneyText } from '@whity/ui/money/currency';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Code, accountName } from '@/components/money/ledger-bits';
import { percentText } from '@/lib/sales/api';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import {
  BILLS_READ,
  BILLS_WRITE,
  INVOICES_READ,
  INVOICES_WRITE,
  PAYMENTS_WRITE,
  accountingApi,
  type Invoice,
  type InvoiceLine,
  type Side,
} from '@/lib/accounting/api';

function quantityText(line: InvoiceLine): string {
  return line.quantity_decimals > 0 ? String(line.quantity / 10 ** line.quantity_decimals) : String(line.quantity);
}

export function InvoiceRecord({ side, id }: { side: Side; id: number }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const statusLabel = useInvoiceStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const buying = side === 'purchase';
  const readPermission = buying ? BILLS_READ : INVOICES_READ;
  const allowed = !accessLoading && has(readPermission);
  const { data: invoice, loading, error, forbidden, refetch } = useFetch(
    () => (allowed ? (buying ? accountingApi.bill(id) : accountingApi.invoice(id)) : Promise.resolve(null)),
    [allowed, buying, id]
  );
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [confirm, setConfirm] = useState<'issue' | 'cancel' | null>(null);
  const [paying, setPaying] = useState(false);
  const [crediting, setCrediting] = useState(false);
  const [sending, setSending] = useState(false);
  const sendable = !buying && invoice?.kind === 'sale' && ['issued', 'partly_paid', 'paid'].includes(invoice.status);
  const { data: sends, refetch: refetchSends } = useInvoiceSends(invoice, sendable);

  const area = buying ? t('money.bills.area', 'bills') : t('money.invoices.area', 'invoices');
  if (!accessLoading && !has(readPermission)) {
    return <NoAccess area={area} permission={readPermission} />;
  }

  const listLabel = buying ? t('money.tab.bills', 'Bills') : t('money.tab.invoices', 'Invoices');
  const listHref = buying ? '/money/bills' : '/money/invoices';
  const crumbs = (label: string) => (
    <Breadcrumb
      linkComponent={Link}
      items={[{ label: t('money.title', 'Money'), href: '/money' }, { label: listLabel, href: listHref }, { label }]}
    />
  );
  const oneLabel = buying ? t('money.bill.one', 'Bill') : t('money.invoice.one', 'Invoice');

  if (error || (!loading && allowed && !invoice)) {
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs(oneLabel)} title={oneLabel} />
        <LoadProblem
          forbidden={forbidden}
          message={buying ? t('money.error.bill', 'The bill could not be loaded.') : t('money.error.invoice', 'The invoice could not be loaded.')}
          onRetry={refetch}
          area={area}
        />
      </div>
    );
  }
  if (!invoice) return null;

  const canWrite = has(buying ? BILLS_WRITE : INVOICES_WRITE);
  const isCredit = invoice.kind === 'sale_credit' || invoice.kind === 'purchase_credit';
  const isClaim = buying && invoice.claimant_profile_id != null;
  const owes = !isCredit && (invoice.status === 'issued' || invoice.status === 'partly_paid') && invoice.due_minor > 0;
  const title = invoice.number ?? (buying ? t('money.bill.draftTitle', 'Draft bill') : t('money.invoice.draftTitle', 'Draft invoice'));
  const issueVerb = buying ? t('money.bill.post', 'Post') : t('money.invoice.issue', 'Issue');

  const act = async (name: string, work: () => Promise<Invoice>, done: string) => {
    setBusy(name);
    setProblem(null);
    try {
      await work();
      toast.addToast(done, 'success');
      refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(null);
      setConfirm(null);
    }
  };

  let actions: React.ReactNode = <InvoiceStatus status={invoice.status} overdue={invoice.overdue === true} />;
  if (!editing) {
    if (invoice.status === 'draft' && canWrite) {
      actions = (
        <>
          <Button variant="outline" onClick={() => setEditing(true)} data-testid="invoice-edit">
            <Icon name="edit" />
            {t('money.invoice.change', 'Change')}
          </Button>
          <Button variant="outline" onClick={() => setConfirm('cancel')} disabled={busy !== null} data-testid="invoice-cancel">
            {t('money.invoice.cancelDraft', 'Cancel draft')}
          </Button>
          <Button onClick={() => setConfirm('issue')} disabled={busy !== null} data-testid="invoice-issue">
            <Icon name="send" />
            {issueVerb}
          </Button>
        </>
      );
    } else if (invoice.status === 'waiting_approval' && canWrite) {
      actions = (
        <>
          <InvoiceStatus status={invoice.status} />
          <Button variant="outline" onClick={() => setConfirm('cancel')} disabled={busy !== null} data-testid="invoice-cancel">
            {t('money.invoice.cancelDraft', 'Cancel draft')}
          </Button>
        </>
      );
    } else if (!isCredit && ['issued', 'partly_paid', 'paid'].includes(invoice.status)) {
      actions = (
        <>
          <InvoiceStatus status={invoice.status} overdue={invoice.overdue === true} />
          {!buying && <InvoicePrintMenu invoice={invoice} />}
          {sendable && canWrite && <InvoiceSendButton onClick={() => setSending(true)} />}
          {canWrite && !isClaim && (
            <Button variant="outline" onClick={() => setCrediting(true)} data-testid="invoice-credit">
              {buying ? t('money.bill.credit', 'Supplier credit') : t('money.invoice.credit', 'Credit note')}
            </Button>
          )}
          {owes && has(PAYMENTS_WRITE) && (
            <Button onClick={() => setPaying(true)} data-testid="invoice-record-payment">
              <Icon name="plus" />
              {isClaim ? t('money.reimburse.confirm', 'Pay back') : buying ? t('money.bill.pay', 'Pay') : t('money.pay.record', 'Record payment')}
            </Button>
          )}
        </>
      );
    } else if (isCredit && !buying && invoice.number) {
      actions = (
        <>
          <InvoiceStatus status={invoice.status} />
          <InvoicePrintMenu invoice={invoice} />
        </>
      );
    }
  }

  const heading = (() => {
    if (isCredit) {
      return buying
        ? t('money.bill.creditHeading', 'Supplier credit {number}', { number: invoice.number ?? '' })
        : t('money.invoice.creditHeading', 'Credit note {number}', { number: invoice.number ?? '' });
    }
    if (!invoice.number) {
      return buying ? t('money.bill.headingDraft', 'Draft bill, not posted yet') : t('money.invoice.headingDraft', 'Draft invoice, not issued yet');
    }
    if (isClaim) return t('money.bill.claimHeading', 'Expense claim {number}', { number: invoice.number });
    return buying ? t('money.bill.heading', 'Bill {number}', { number: invoice.number }) : t('money.invoice.heading', 'Invoice {number}', { number: invoice.number });
  })();

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs(title)}
        title={invoice.contact_name ?? title}
        description={[
          heading,
          dates.date(invoice.issue_date) ?? '',
          statusLabel(invoice.overdue && (invoice.status === 'issued' || invoice.status === 'partly_paid') ? 'overdue' : invoice.status),
        ]
          .filter((s) => s !== '')
          .join(' · ')}
        action={<div className="flex flex-wrap items-center gap-2">{actions}</div>}
      />

      {invoice.status === 'waiting_approval' && (
        <Alert>
          <AlertDescription>
            {buying
              ? t('money.bill.waitingNotice', 'Waiting for approval on its route. It is posted to the books once approved.')
              : t('money.invoice.waitingNotice', 'Waiting for approval on its route. It is issued and goes into the books once approved.')}
          </AlertDescription>
        </Alert>
      )}
      {invoice.einvoice_status === 'rejected' && (
        <Alert variant="destructive">
          <AlertDescription>{t('money.invoice.einvoiceRejected', 'The tax authority refused it: {message}', { message: invoice.einvoice_message ?? '' })}</AlertDescription>
        </Alert>
      )}
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {editing ? (
        <InvoiceForm
          invoice={invoice}
          side={side}
          currency={invoice.currency}
          saveLabel={t('money.form.save', 'Save changes')}
          onCancel={() => setEditing(false)}
          onSave={async (body) => {
            await (buying ? accountingApi.updateBill(invoice.id, body) : accountingApi.updateInvoice(invoice.id, body));
            setEditing(false);
            toast.addToast(t('money.invoice.saved', 'Draft saved.'), 'success');
            refetch();
          }}
        />
      ) : (
        <InvoiceBody invoice={invoice} side={side} />
      )}
      {!editing && sendable && <InvoiceSendsSection sends={sends} />}

      <ConfirmAction
        open={confirm === 'issue'}
        onOpenChange={(open) => setConfirm(open ? 'issue' : null)}
        title={buying ? t('money.bill.postTitle', 'Post this bill?') : t('money.invoice.issueTitle', 'Issue this invoice?')}
        description={
          buying
            ? t('money.bill.postBody', 'It takes the next number and goes into the books: you owe {supplier} {total}. After this it can’t be changed, only credited.', {
                supplier: invoice.contact_name ?? '',
                total: moneyText(invoice.total_minor, invoice.currency),
              })
            : t('money.invoice.issueBody', 'It takes the next number and goes into the books: {customer} owes {total}. After this it can’t be changed, only credited.', {
                customer: invoice.contact_name ?? '',
                total: moneyText(invoice.total_minor, invoice.currency),
              })
        }
        confirmLabel={issueVerb}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant="default"
        onConfirm={() =>
          act(
            'issue',
            () => (buying ? accountingApi.postBill(invoice.id) : accountingApi.issueInvoice(invoice.id)),
            buying ? t('money.bill.posted', 'Posted.') : t('money.invoice.issued', 'Issued.')
          )
        }
      />
      <ConfirmAction
        open={confirm === 'cancel'}
        onOpenChange={(open) => setConfirm(open ? 'cancel' : null)}
        title={t('money.invoice.cancelTitle', 'Cancel this draft?')}
        description={t('money.invoice.cancelBody', 'It stays in the list as cancelled and can’t be issued. Nothing was in the books, so nothing changes there.')}
        confirmLabel={t('money.invoice.cancelDraft', 'Cancel draft')}
        cancelLabel={t('money.invoice.keep', 'Keep it')}
        onConfirm={() =>
          act('cancel', () => (buying ? accountingApi.cancelBill(invoice.id) : accountingApi.cancelInvoice(invoice.id)), t('money.invoice.cancelled', 'Draft cancelled.'))
        }
      />
      {paying && !isClaim && (
        <RecordPaymentDialog
          currency={invoice.currency}
          invoice={invoice}
          side={side}
          onOpenChange={setPaying}
          onRecorded={() => {
            setPaying(false);
            toast.addToast(t('money.pay.recorded', 'Payment recorded.'), 'success');
            refetch();
          }}
        />
      )}
      {paying && isClaim && (
        <ReimburseDialog
          claim={invoice}
          onOpenChange={setPaying}
          onDone={() => {
            setPaying(false);
            toast.addToast(t('money.reimburse.done', 'Paid back.'), 'success');
            refetch();
          }}
        />
      )}
      {sending && (
        <InvoiceSendDialog
          invoice={invoice}
          sends={sends}
          onOpenChange={setSending}
          onSent={(to) => {
            setSending(false);
            toast.addToast(t('money.papers.sent', 'Sent to {to}.', { to }), 'success');
            refetchSends();
          }}
        />
      )}
      {crediting && (
        <CreditNoteDialog
          invoice={invoice}
          side={side}
          onOpenChange={setCrediting}
          onDone={(credit) => {
            setCrediting(false);
            toast.addToast(
              buying
                ? t('money.credit.billDone', 'Supplier credit {number} recorded.', { number: credit.number ?? '' })
                : t('money.credit.done', 'Credit note {number} issued.', { number: credit.number ?? '' }),
              'success'
            );
            refetch();
          }}
        />
      )}
    </div>
  );
}

function InvoiceBody({ invoice, side }: { invoice: Invoice; side: Side }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const lines = invoice.lines ?? [];
  const settled = invoice.allocations ?? [];
  const buying = side === 'purchase';
  const isCredit = invoice.kind === 'sale_credit' || invoice.kind === 'purchase_credit';
  const recordBase = buying ? '/money/bills' : '/money/invoices';
  // An expense claim is a bill from a member of staff: it names them as who
  // claimed it, not as a supplier, and a claim with no tax on its receipts
  // shows no tax split (WHIT-1537).
  const isClaim = buying && invoice.claimant_profile_id != null;
  const showTax = !(isClaim && invoice.tax_minor === 0);
  const span = (buying ? 6 : 5) - (showTax ? 0 : 1);

  return (
    <div className="space-y-6">
      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-4" data-testid="invoice-facts">
        <Fact label={isClaim ? t('money.bill.claimedBy', 'Claimed by') : buying ? t('money.form.supplier', 'Supplier') : t('money.form.customer', 'Customer')}>
          <Link href={`/contacts/${invoice.contact_id}`} className="text-link hover:underline">
            <UserText>{invoice.contact_name ?? ''}</UserText>
          </Link>
        </Fact>
        {buying && invoice.supplier_number && (
          <Fact label={t('money.form.supplierNumber', 'Their invoice number')}>
            <bdi dir="ltr" className="font-mono">
              {invoice.supplier_number}
            </bdi>
          </Fact>
        )}
        <Fact label={buying ? t('money.form.billDate', 'Bill date') : t('money.form.issueDate', 'Invoice date')}>{dates.date(invoice.issue_date) ?? ''}</Fact>
        {!isCredit && <Fact label={t('money.form.dueDate', 'Pay by')}>{invoice.due_date ? (dates.date(invoice.due_date) ?? '') : ''}</Fact>}
        {!isCredit && (
          <Fact label={t('money.column.owed', 'Still owed')}>
            <Money minor={invoice.due_minor} currency={invoice.currency} className="font-semibold" />
          </Fact>
        )}
        {isCredit && invoice.credits_invoice_id && (
          <Fact label={t('money.invoice.credits', 'Credits')}>
            <Link href={`${recordBase}/${invoice.credits_invoice_id}`} className="text-link hover:underline">
              {buying ? t('money.bill.openOriginal', 'Open the bill') : t('money.invoice.openOriginal', 'Open the invoice')}
            </Link>
          </Fact>
        )}
      </section>

      <section className="overflow-x-auto rounded-lg border border-border">
        <table className={`${phoneTable} w-full text-sm`} data-testid="invoice-lines-table">
          <thead className={`${phoneHead} bg-muted/50`}>
            <tr>
              <th className="px-4 py-3 text-start font-medium">{t('money.form.description', 'Description')}</th>
              {buying && <th className="px-4 py-3 text-start font-medium">{t('money.bill.account', 'Account')}</th>}
              <th className="px-4 py-3 text-end font-medium">{t('money.form.quantity', 'Quantity')}</th>
              <th className="px-4 py-3 text-end font-medium">{t('money.form.price', 'Price of one')}</th>
              <th className="px-4 py-3 text-end font-medium">{t('money.form.discount', 'Discount %')}</th>
              {showTax && <th className="px-4 py-3 text-end font-medium">{t('money.form.tax', 'Sales tax')}</th>}
              <th className="px-4 py-3 text-end font-medium">{t('money.column.total', 'Total')}</th>
            </tr>
          </thead>
          <tbody className={`${phoneBody} divide-y divide-border`}>
            {lines.map((line) => (
              <tr key={line.id} className={`${phoneRow} h-12`}>
                <td className={`px-4 ${phoneName}`}>
                  <UserText>{line.description}</UserText>
                </td>
                {buying && (
                  <td className="px-4 max-sm:px-0" data-testid="bill-line-account">
                    {/* The gap sits on a wrapper in the page's direction: on the
                        left-to-right code itself, "end" is its far side, and in
                        Arabic the name ran into the code (WHIT-1537). */}
                    {line.account_code ? (
                      <span className="me-3">
                        <Code>{line.account_code}</Code>
                      </span>
                    ) : null}
                    <span>{line.account_name ? accountName({ name: line.account_name, names: line.account_names }, language) : ''}</span>
                  </td>
                )}
                <FigureCell label={t('money.form.quantity', 'Quantity')}>
                  <bdi dir="ltr" className="font-mono">
                    {quantityText(line)}
                  </bdi>
                </FigureCell>
                <FigureCell label={t('money.form.price', 'Price of one')}>
                  <Money minor={line.unit_price_minor} currency={invoice.currency} />
                </FigureCell>
                <FigureCell label={t('money.form.discount', 'Discount %')} empty={!line.discount_bp}>
                  {line.discount_bp ? (
                    <bdi dir="ltr" className="font-mono">
                      {percentText(line.discount_bp)}%
                    </bdi>
                  ) : null}
                </FigureCell>
                {showTax && (
                  <FigureCell label={t('money.form.tax', 'Sales tax')}>
                    <Money minor={line.tax_minor} currency={invoice.currency} />
                    {line.tax_rate_bp !== undefined && (
                      <span className="ms-1">
                        <bdi dir="ltr" className="font-mono text-muted-foreground">
                          ({percentText(line.tax_rate_bp)}%)
                        </bdi>
                      </span>
                    )}
                  </FigureCell>
                )}
                <FigureCell label={t('money.column.total', 'Total')}>
                  <Money minor={line.total_minor} currency={invoice.currency} />
                </FigureCell>
              </tr>
            ))}
          </tbody>
          <tfoot className={`${phoneBody} border-t border-border`}>
            {showTax && <TotalRow span={span} label={t('money.invoice.subtotal', 'Before tax')} minor={invoice.subtotal_minor} currency={invoice.currency} />}
            {(invoice.discount_minor ?? 0) > 0 && (
              <TotalRow span={span} label={t('money.invoice.discount', 'Discount')} minor={-(invoice.discount_minor ?? 0)} currency={invoice.currency} />
            )}
            {showTax && <TotalRow span={span} label={t('money.invoice.tax', 'Sales tax')} minor={invoice.tax_minor} currency={invoice.currency} />}
            <TotalRow span={span} label={t('money.invoice.total', 'Total')} minor={invoice.total_minor} currency={invoice.currency} strong />
          </tfoot>
        </table>
      </section>

      {settled.length > 0 && (
        <section className="space-y-2 rounded-lg border border-border p-5" data-testid="invoice-settled">
          <h2 className="font-semibold">{isCredit ? t('money.invoice.usedFor', 'What it settled') : t('money.invoice.settledBy', 'What settled it')}</h2>
          <ul className="divide-y divide-border text-sm">
            {settled.map((a) => (
              <li key={a.id} className="flex min-h-12 items-center justify-between gap-3">
                <span>
                  {a.payment_id ? (
                    <Link href={`/money/payments/${a.payment_id}`} className="text-link hover:underline">
                      {t('money.invoice.payment', 'Payment')}
                    </Link>
                  ) : a.credit_invoice_id ? (
                    <Link href={`${recordBase}/${a.credit_invoice_id}`} className="text-link hover:underline">
                      {buying
                        ? t('money.bill.creditNumber', 'Supplier credit {number}', { number: a.credit_number ?? '' })
                        : t('money.invoice.creditNumber', 'Credit note {number}', { number: a.credit_number ?? '' })}
                    </Link>
                  ) : null}
                  <span className="ms-2 text-muted-foreground">{dates.date(a.allocated_on) ?? ''}</span>
                </span>
                <Money minor={a.amount_minor} currency={invoice.currency} />
              </li>
            ))}
          </ul>
        </section>
      )}

      {invoice.notes && (
        <section className="rounded-lg border border-border p-5">
          <h2 className="mb-1 font-semibold">{t('money.form.notes', 'Notes for the team')}</h2>
          <p className="whitespace-pre-wrap text-sm">
            <UserText>{invoice.notes}</UserText>
          </p>
        </section>
      )}
    </div>
  );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1">
      <p className="text-sm text-muted-foreground">{label}</p>
      <div>{children}</div>
    </div>
  );
}

function TotalRow({ span, label, minor, currency, strong = false }: { span: number; label: string; minor: number; currency: string; strong?: boolean }) {
  return (
    <tr className={`${phoneTotal} h-10`}>
      <td colSpan={span} className={`px-4 text-end ${strong ? 'font-semibold' : 'text-muted-foreground'}`}>
        {label}
      </td>
      <td className="px-4 text-end">
        <Money minor={minor} currency={currency} className={strong ? 'font-semibold' : undefined} />
      </td>
    </tr>
  );
}
