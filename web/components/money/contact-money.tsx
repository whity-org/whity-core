'use client';

/**
 * A customer's money on their contact page (WHIT-1318, design section 32
 * §9.4): what they owe us (with their credit) in the heading, and tabs for
 * their Invoices, Payments and Statement from the books. New invoice and
 * Record payment start on this customer. Each tab shows only with the
 * permission its list needs.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { FigureCell, phoneBody, phoneHead, phoneRow, phoneTable, phoneTotal } from '@/components/money/phone-figures';
import { InvoiceStatus, PaymentStatus, usePaymentMethodLabel } from '@/components/money/money-status';
import { RecordPaymentDialog } from '@/components/money/payment-dialogs';
import { CoversNote } from '@/components/money/covers-note';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  BILLS_READ,
  BILLS_WRITE,
  INVOICES_READ,
  INVOICES_WRITE,
  PAYMENTS_READ,
  PAYMENTS_WRITE,
  accountingApi,
  type Invoice,
  type Payment,
  type Side,
} from '@/lib/accounting/api';

type Tab = 'invoices' | 'payments' | 'statement';

export function ContactMoney({ contactId, side = 'sale' }: { contactId: number; side?: Side }) {
  const buying = side === 'purchase';
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const currency = useWorkspaceCurrency();
  const methodLabel = usePaymentMethodLabel();
  const { has } = useCapabilities();
  const canInvoices = has(buying ? BILLS_READ : INVOICES_READ);
  const canPayments = has(PAYMENTS_READ);
  // Until somebody picks one it follows what the person may see, which can arrive after the first paint.
  const [picked, setTab] = useState<Tab | null>(null);
  const tab = picked ?? (canInvoices ? 'invoices' : 'payments');
  const [paying, setPaying] = useState(false);

  const aged = useFetch(() => (canInvoices ? (buying ? accountingApi.agedPayables({ contactId }) : accountingApi.agedReceivables({ contactId })) : Promise.resolve(null)), [contactId, canInvoices, buying]);
  const invoices = useFetch(
    () => (canInvoices && tab === 'invoices' ? (buying ? accountingApi.bills({ contactId, limit: 50 }) : accountingApi.invoices({ contactId, limit: 50 })) : Promise.resolve(null)),
    [contactId, tab, canInvoices, buying]
  );
  const payments = useFetch(
    () => (canPayments && tab === 'payments' ? accountingApi.payments({ contactId, limit: 50 }) : Promise.resolve(null)),
    [contactId, tab, canPayments]
  );
  const statement = useFetch(
    () => (canInvoices && tab === 'statement' ? (buying ? accountingApi.supplierStatement(contactId) : accountingApi.customerStatement(contactId)) : Promise.resolve(null)),
    [contactId, tab, canInvoices, buying]
  );

  if (!canInvoices && !canPayments) return null;

  const row = aged.data?.rows[0];
  const owes = row?.balance_minor ?? 0;
  const credit = row?.credit_minor ?? 0;
  const late = (row?.days_1_30 ?? 0) + (row?.days_31_60 ?? 0) + (row?.days_61_90 ?? 0) + (row?.days_over_90 ?? 0);
  const money = aged.data?.currency ?? currency;

  const invoiceColumns: DataTableColumn<Invoice>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (r) =>
        r.number ? (
          <bdi dir="ltr" className="font-mono text-sm">
            {r.number}
          </bdi>
        ) : (
          <span className="text-muted-foreground">{t('money.invoice.noNumber', 'Draft')}</span>
        ),
    },
    {
      id: 'date', phone: 'second',
      header: t('money.column.date', 'Date'),
      cell: (r) => dates.date(r.issue_date) ?? '',
    },
    {
      id: 'total', phone: 'second-end',
      header: t('money.column.total', 'Total'),
      cell: (r) => <Money minor={r.total_minor} currency={r.currency} />,
    },
    {
      id: 'state', phone: 'top-end',
      header: '',
      cell: (r) => <InvoiceStatus status={r.status} overdue={r.overdue === true} />,
    },
  ];
  const paymentColumns: DataTableColumn<Payment>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (r) => (
        <bdi dir="ltr" className="font-mono text-sm">
          {r.number}
        </bdi>
      ),
    },
    {
      id: 'date', phone: 'second',
      header: t('money.column.date', 'Date'),
      cell: (r) => dates.date(r.paid_on) ?? '',
    },
    {
      id: 'how',
      header: t('money.column.how', 'How'),
      cell: (r) => methodLabel(r.method),
    },
    {
      id: 'amount', phone: 'second-end',
      header: t('money.column.amount', 'Amount'),
      cell: (r) => <Money minor={r.direction === 'out' ? -r.amount_minor : r.amount_minor} currency={r.currency} />,
    },
    { id: 'state', phone: 'top-end', header: '', cell: (r) => <PaymentStatus payment={r} /> },
  ];

  return (
    <section className="space-y-4 rounded-lg border border-border p-5" data-testid="contact-money">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-1">
          <h2 className="font-semibold">{buying ? t('money.contact.titleSupplier', 'Money with this supplier') : t('money.contact.title', 'Money')}</h2>
          {canInvoices && aged.data && (
            <p className="text-sm" data-testid="contact-balance">
              {owes > 0 ? (
                <>
                  {buying ? t('money.contact.youOwe', 'You owe them') : t('money.contact.owes', 'Owes you')} <Money minor={owes} currency={money} className="font-semibold" />
                  {late > 0 && (
                    <span className="ms-2 text-destructive">
                      {t('money.contact.late', 'of which late')} <Money minor={late} currency={money} />
                    </span>
                  )}
                </>
              ) : (
                <span className="text-muted-foreground">{buying ? t('money.contact.youOweNothing', 'You owe them nothing.') : t('money.contact.owesNothing', 'Owes you nothing.')}</span>
              )}
              {credit > 0 && (
                <span className="ms-2 text-muted-foreground">
                  {buying ? t('money.contact.creditSupplier', 'They owe you back') : t('money.contact.credit', 'Credit with you')} <Money minor={credit} currency={money} />
                </span>
              )}
            </p>
          )}
        </div>
        <div className="flex flex-wrap gap-2">
          {has(PAYMENTS_WRITE) && (
            <Button variant="outline" onClick={() => setPaying(true)} data-testid="contact-record-payment">
              {buying ? t('money.bill.pay', 'Pay') : t('money.pay.record', 'Record payment')}
            </Button>
          )}
          {has(buying ? BILLS_WRITE : INVOICES_WRITE) && (
            <Button variant="outline" asChild data-testid="contact-new-invoice">
              <Link href={buying ? `/money/bills/new?supplier=${contactId}` : `/money/invoices/new?customer=${contactId}`}>
                <Icon name="plus" />
                {buying ? t('money.bill.new', 'New bill') : t('money.invoice.new', 'New invoice')}
              </Link>
            </Button>
          )}
        </div>
      </div>

      <Tabs value={tab} onValueChange={(v) => setTab(v as Tab)}>
        <TabsList>
          {canInvoices && <TabsTrigger value="invoices">{buying ? t('money.tab.bills', 'Bills') : t('money.tab.invoices', 'Invoices')}</TabsTrigger>}
          {canPayments && <TabsTrigger value="payments">{t('money.tab.payments', 'Payments')}</TabsTrigger>}
          {canInvoices && <TabsTrigger value="statement">{t('money.tab.statement', 'Statement')}</TabsTrigger>}
        </TabsList>
      </Tabs>
      <CoversNote covers={invoices.data?.covers ?? payments.data?.covers} />

      {tab === 'invoices' && (
        <DataTable
          columns={invoiceColumns}
          data={invoices.data ?? []}
          isLoading={invoices.loading && invoices.data === null}
          getRowId={(r) => String(r.id)}
          onRowClick={(r) => router.push(`${buying ? '/money/bills' : '/money/invoices'}/${r.id}`)}
          emptyState={{
            title: buying ? t('money.contact.noBills', 'No bills from this supplier yet') : t('money.contact.noInvoices', 'No invoices for this customer yet'),
            description: '',
          }}
        />
      )}
      {tab === 'payments' && (
        <DataTable
          columns={paymentColumns}
          data={payments.data ?? []}
          isLoading={payments.loading && payments.data === null}
          getRowId={(r) => String(r.id)}
          onRowClick={(r) => router.push(`/money/payments/${r.id}`)}
          emptyState={{
            title: buying ? t('money.contact.noPaymentsSupplier', 'No payments to this supplier yet') : t('money.contact.noPayments', 'No payments from this customer yet'),
            description: '',
          }}
        />
      )}
      {tab === 'statement' && statement.data && (
        <div className="overflow-x-auto" data-testid="contact-statement">
          <table className={`${phoneTable} w-full text-sm`}>
            <thead className={`${phoneHead} bg-muted/50`}>
              <tr>
                <th className="px-3 py-3 text-start font-medium">{t('money.column.date', 'Date')}</th>
                <th className="px-3 py-3 text-start font-medium">{t('money.column.number', 'Number')}</th>
                <th className="px-3 py-3 text-start font-medium">{t('money.statement.what', 'What')}</th>
                <th className="px-3 py-3 text-end font-medium">{buying ? t('money.statement.paidOut', 'Paid or credited') : t('money.statement.charged', 'Charged')}</th>
                <th className="px-3 py-3 text-end font-medium">{buying ? t('money.statement.billed', 'Billed') : t('money.statement.paid', 'Paid or credited')}</th>
                <th className="px-3 py-3 text-end font-medium">{t('money.statement.balance', 'Balance')}</th>
              </tr>
            </thead>
            <tbody className={`${phoneBody} divide-y divide-border`}>
              <tr className={`${phoneTotal} h-12`}>
                <td className="px-3" colSpan={5}>
                  {t('money.statement.opening', 'Owed on {date}', {
                    date: dates.date(statement.data.from) ?? '',
                  })}
                </td>
                <td className="px-3 text-end">
                  <Money minor={statement.data.opening_minor} currency={statement.data.currency} />
                </td>
              </tr>
              {statement.data.lines.map((l) => (
                <tr key={l.line_id} className={`${phoneRow} h-12`}>
                  <td className="px-3 max-sm:px-0 max-sm:text-muted-foreground">{dates.date(l.date) ?? ''}</td>
                  <td className="px-3 max-sm:px-0 max-sm:font-medium">
                    <bdi dir="ltr" className="font-mono">
                      {l.number}
                    </bdi>
                  </td>
                  <td className="px-3 max-sm:px-0">{l.memo ?? ''}</td>
                  <FigureCell label={buying ? t('money.statement.paidOut', 'Paid or credited') : t('money.statement.charged', 'Charged')} empty={l.debit_minor <= 0} className="px-3">{l.debit_minor > 0 ? <Money minor={l.debit_minor} currency={statement.data!.currency} /> : null}</FigureCell>
                  <FigureCell label={buying ? t('money.statement.billed', 'Billed') : t('money.statement.paid', 'Paid or credited')} empty={l.credit_minor <= 0} className="px-3">{l.credit_minor > 0 ? <Money minor={l.credit_minor} currency={statement.data!.currency} /> : null}</FigureCell>
                  <FigureCell label={t('money.statement.balance', 'Balance')} className="px-3">
                    <Money minor={l.balance_minor} currency={statement.data!.currency} />
                  </FigureCell>
                </tr>
              ))}
              <tr className={`${phoneTotal} h-12 font-semibold`}>
                <td className="px-3" colSpan={5}>
                  {t('money.statement.closing', 'Owed on {date}', {
                    date: dates.date(statement.data.to) ?? '',
                  })}
                </td>
                <td className="px-3 text-end">
                  <Money minor={statement.data.closing_minor} currency={statement.data.currency} />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      )}

      {paying && (
        <RecordPaymentDialog
          currency={currency}
          customerId={contactId}
          side={side}
          onOpenChange={setPaying}
          onRecorded={() => {
            setPaying(false);
            toast.addToast(t('money.pay.recorded', 'Payment recorded.'), 'success');
            aged.refetch();
            payments.refetch();
            invoices.refetch();
          }}
        />
      )}
    </section>
  );
}
