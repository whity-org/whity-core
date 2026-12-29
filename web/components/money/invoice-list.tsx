'use client';

/**
 * The Invoices and Bills tabs (WHIT-1318, design section 32 §5.2-§5.3,
 * `TplMoney`): sales invoices and credit notes, or supplier bills and
 * supplier credits, newest first. Each row has its number (the supplier's own
 * beside ours on a bill), who, its dates, its total and what is still owed in
 * its own currency, and its state in plain words ("Late", "Partly paid").
 * Filters by state and finds by number or name. A row opens the record. The
 * brand team's card is an ask; this follows section 21's list page meanwhile.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { CoversNote } from '@/components/money/covers-note';
import { MoneyTabs } from '@/components/money/money-tabs';
import { InvoiceStatus, useInvoiceStatusLabel } from '@/components/money/money-status';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  BILLS_READ,
  BILLS_WRITE,
  INVOICES_READ,
  INVOICES_WRITE,
  INVOICE_FILTERS,
  accountingApi,
  type Invoice,
  type InvoiceFilter,
  type Side,
} from '@/lib/accounting/api';

const ALL = '__all';

export function InvoiceList({ side }: { side: Side }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const statusLabel = useInvoiceStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const buying = side === 'purchase';
  const readPermission = buying ? BILLS_READ : INVOICES_READ;
  const [status, setStatus] = useState<InvoiceFilter | null>(null);
  const [q, setQ] = useState('');
  const query = q.trim().length >= 2 ? q.trim() : '';
  const allowed = !accessLoading && has(readPermission);
  const rows = useFetch(
    () =>
      !allowed
        ? Promise.resolve(null)
        : buying
          ? accountingApi.bills({ status, q: query || undefined })
          : accountingApi.invoices({ status, q: query || undefined }),
    [allowed, buying, status, query]
  );

  const area = buying ? t('money.bills.area', 'bills') : t('money.invoices.area', 'invoices');
  if (!accessLoading && !has(readPermission)) {
    return <NoAccess area={area} permission={readPermission} />;
  }
  const base = buying ? '/money/bills' : '/money/invoices';
  const isCredit = (row: Invoice) => row.kind === 'sale_credit' || row.kind === 'purchase_credit';

  const columns: DataTableColumn<Invoice>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (row) =>
        row.number ? (
          <span className="flex flex-col items-start">
            <bdi dir="ltr" className="font-mono text-sm">
              {row.number}
            </bdi>
            {buying && row.supplier_number && (
              <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
                {row.supplier_number}
              </bdi>
            )}
          </span>
        ) : (
          <span className="text-muted-foreground">{t('money.invoice.noNumber', 'Draft')}</span>
        ),
    },
    {
      id: 'who',
      phone: 'second',
      header: buying ? t('money.column.supplier', 'Supplier') : t('money.column.customer', 'Customer'),
      cell: (row) => (
        <span className="flex flex-col items-start">
          <UserText>{row.contact_name ?? ''}</UserText>
          {isCredit(row) && (
            <span className="text-sm text-muted-foreground">
              {buying ? t('money.bill.supplierCredit', 'Supplier credit') : t('money.invoice.creditNote', 'Credit note')}
            </span>
          )}
          {buying && row.claimant_profile_id != null && <span className="text-sm text-muted-foreground">{t('money.bill.claim', 'Expense claim')}</span>}
        </span>
      ),
    },
    { id: 'date', header: t('money.column.date', 'Date'), cell: (row) => dates.date(row.issue_date) ?? '' },
    { id: 'due', phoneHide: (row) => !row.due_date, header: t('money.column.payBy', 'Pay by'), cell: (row) => (row.due_date ? (dates.date(row.due_date) ?? '') : '') },
    { id: 'total', phone: 'second-end', header: t('money.column.total', 'Total'), cell: (row) => <Money minor={row.total_minor} currency={row.currency} /> },
    {
      id: 'owed',
      phoneHide: (row) => isCredit(row) || row.due_minor <= 0 || row.status === 'draft',
      header: t('money.column.owed', 'Still owed'),
      cell: (row) => (!isCredit(row) && row.due_minor > 0 && row.status !== 'draft' ? <Money minor={row.due_minor} currency={row.currency} /> : null),
    },
    { id: 'state', header: '', phone: 'top-end', cell: (row) => <InvoiceStatus status={row.status} overdue={row.overdue === true} /> },
  ];

  const canWrite = has(buying ? BILLS_WRITE : INVOICES_WRITE);
  const filtered = status !== null || query !== '';

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={
          buying
            ? t('money.bills.description', 'Bills from your suppliers: post them, see what you owe and when, and pay them.')
            : t('money.invoices.description', 'Invoices to your customers: issue them, see who has paid, and credit what was returned.')
        }
        action={
          canWrite ? (
            <Button asChild data-testid="invoice-new">
              <Link href={`${base}/new`}>
                <Icon name="plus" />
                {buying ? t('money.bill.new', 'New bill') : t('money.invoice.new', 'New invoice')}
              </Link>
            </Button>
          ) : undefined
        }
      />

      <MoneyTabs current={buying ? 'bills' : 'invoices'} />
      <CoversNote covers={rows.data?.covers} />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="invoice-status-filter" className="text-sm font-medium">
            {t('money.filter.show', 'Show')}
          </label>
          <Select value={status ?? ALL} onValueChange={(v) => setStatus(v === ALL ? null : (v as InvoiceFilter))}>
            <SelectTrigger id="invoice-status-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL}>{buying ? t('money.filter.allBills', 'All bills') : t('money.filter.allInvoices', 'All invoices')}</SelectItem>
              {INVOICE_FILTERS.map((s) => (
                <SelectItem key={s} value={s}>
                  {buying && s === 'issued' ? t('money.bill.status.posted', 'Posted, not paid') : statusLabel(s)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="w-full sm:w-72">
          <Input
            id="invoice-search"
            dir="auto"
            label={t('money.filter.find', 'Find')}
            placeholder={buying ? t('money.filter.findBill', 'Number or supplier') : t('money.filter.findInvoice', 'Number or customer')}
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
        </div>
      </div>

      {rows.error ? (
        <LoadProblem
          forbidden={rows.forbidden}
          message={buying ? t('money.error.bills', 'The bills could not be loaded.') : t('money.error.invoices', 'The invoices could not be loaded.')}
          onRetry={rows.refetch}
          area={area}
        />
      ) : (
        <DataTable
          columns={columns}
          data={rows.data ?? []}
          isLoading={rows.loading && rows.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`${base}/${row.id}`)}
          emptyState={
            buying
              ? {
                  title: filtered ? t('money.bills.emptyFiltered', 'No bills like that') : t('money.bills.empty', 'No bills yet'),
                  description: t('money.bills.emptyHint', 'Enter a supplier’s bill when it arrives, post it, and pay it when it is due.'),
                }
              : {
                  title: filtered ? t('money.invoices.emptyFiltered', 'No invoices like that') : t('money.invoices.empty', 'No invoices yet'),
                  description: t('money.invoices.emptyHint', 'Write an invoice, issue it, and record the payment when it arrives.'),
                }
          }
        />
      )}
    </div>
  );
}
