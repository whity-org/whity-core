'use client';

/**
 * /money/invoices (WHIT-1318, design section 32 §5.2, `TplMoney` Invoices):
 * sales invoices and credit notes, newest first, each with its number, its
 * customer, its dates, its total and what is still owed in its own currency,
 * and its state in plain words ("Late", "Partly paid"). Filters by state and
 * finds by number or customer. A row opens the invoice. The brand team's card
 * for this list is an ask; it follows section 21's list page meanwhile.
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
import { INVOICES_READ, INVOICES_WRITE, INVOICE_FILTERS, accountingApi, type Invoice, type InvoiceFilter } from '@/lib/accounting/api';

const ALL = '__all';

export default function InvoicesPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const statusLabel = useInvoiceStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [status, setStatus] = useState<InvoiceFilter | null>(null);
  const [q, setQ] = useState('');
  const query = q.trim();
  const allowed = !accessLoading && has(INVOICES_READ);
  const invoices = useFetch(
    () =>
      allowed
        ? accountingApi.invoices({
            status,
            q: query.length >= 2 ? query : undefined,
          })
        : Promise.resolve(null),
    [allowed, status, query.length >= 2 ? query : '']
  );

  if (!accessLoading && !has(INVOICES_READ)) {
    return <NoAccess area={t('money.invoices.area', 'invoices')} permission={INVOICES_READ} />;
  }

  const columns: DataTableColumn<Invoice>[] = [
    {
      id: 'number',
      header: t('money.column.number', 'Number'),
      cell: (row) =>
        row.number ? (
          <bdi dir="ltr" className="font-mono text-sm">
            {row.number}
          </bdi>
        ) : (
          <span className="text-muted-foreground">{t('money.invoice.noNumber', 'Draft')}</span>
        ),
    },
    {
      id: 'customer',
      header: t('money.column.customer', 'Customer'),
      cell: (row) => (
        <span className="flex flex-col">
          <UserText>{row.contact_name ?? ''}</UserText>
          {row.kind === 'sale_credit' && <span className="text-sm text-muted-foreground">{t('money.invoice.creditNote', 'Credit note')}</span>}
        </span>
      ),
    },
    {
      id: 'date',
      header: t('money.column.date', 'Date'),
      cell: (row) => dates.date(row.issue_date) ?? '',
    },
    {
      id: 'due',
      header: t('money.column.payBy', 'Pay by'),
      cell: (row) => (row.due_date ? (dates.date(row.due_date) ?? '') : ''),
    },
    {
      id: 'total',
      header: t('money.column.total', 'Total'),
      cell: (row) => <Money minor={row.total_minor} currency={row.currency} />,
    },
    {
      id: 'owed',
      header: t('money.column.owed', 'Still owed'),
      cell: (row) => (row.kind === 'sale' && row.due_minor > 0 ? <Money minor={row.due_minor} currency={row.currency} /> : null),
    },
    {
      id: 'state',
      header: '',
      cell: (row) => <InvoiceStatus status={row.status} overdue={row.overdue === true} />,
    },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.invoices.description', 'Invoices to your customers: issue them, see who has paid, and credit what was returned.')}
        action={
          has(INVOICES_WRITE) ? (
            <Button asChild data-testid="invoice-new">
              <Link href="/money/invoices/new">
                <Icon name="plus" />
                {t('money.invoice.new', 'New invoice')}
              </Link>
            </Button>
          ) : undefined
        }
      />

      <MoneyTabs current="invoices" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="invoice-status-filter" className="text-sm font-medium">
            {t('money.filter.show', 'Show')}
          </label>
          <Select value={status ?? ALL} onValueChange={(v) => setStatus(v === ALL ? null : (v as InvoiceFilter))}>
            <SelectTrigger id="invoice-status-filter">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL}>{t('money.filter.allInvoices', 'All invoices')}</SelectItem>
              {INVOICE_FILTERS.map((s) => (
                <SelectItem key={s} value={s}>
                  {statusLabel(s)}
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
            placeholder={t('money.filter.findInvoice', 'Number or customer')}
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
        </div>
      </div>

      {invoices.error ? (
        <LoadProblem
          forbidden={invoices.forbidden}
          message={t('money.error.invoices', 'The invoices could not be loaded.')}
          onRetry={invoices.refetch}
          area={t('money.invoices.area', 'invoices')}
        />
      ) : (
        <DataTable
          columns={columns}
          data={invoices.data ?? []}
          isLoading={invoices.loading && invoices.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/money/invoices/${row.id}`)}
          emptyState={{
            title: status === null && query === '' ? t('money.invoices.empty', 'No invoices yet') : t('money.invoices.emptyFiltered', 'No invoices like that'),
            description: t('money.invoices.emptyHint', 'Write an invoice, issue it, and record the payment when it arrives.'),
          }}
        />
      )}
    </div>
  );
}
