'use client';

/**
 * /sales/orders (WHIT-1584): the Sales orders tab of Operations › Sales,
 * beside Quotes. Orders newest first, each with its number, its customer, its
 * date, its total in its own currency, how much is delivered and invoiced,
 * and its state; the state tabs filter; a row opens the order. No brand team
 * card yet; this follows section 21's list page meanwhile.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { OrderStatus, Progress, useOrderStatusLabel } from '@/components/sales/order-status';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  ORDER_STATUSES,
  SALES_ORDERS_READ,
  SALES_ORDERS_WRITE,
  salesOrdersApi,
  type OrderStatus as Status,
  type SalesOrderSummary,
} from '@/lib/sales/api';

const ALL = 'all';

export default function SalesOrdersPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const statusLabel = useOrderStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [status, setStatus] = useState<Status | null>(null);
  const orders = useFetch(() => salesOrdersApi.list({ status }), [status]);

  if (!accessLoading && !has(SALES_ORDERS_READ)) {
    return <NoAccess area={t('sales.order.area', 'sales orders')} permission={SALES_ORDERS_READ} />;
  }

  const columns: DataTableColumn<SalesOrderSummary>[] = [
    {
      id: 'number',
      header: t('sales.column.number', 'Number'),
      cell: (row) => (
        <bdi dir="ltr" className="font-mono text-sm">
          {row.number}
        </bdi>
      ),
    },
    { id: 'customer', header: t('sales.column.customer', 'Customer'), cell: (row) => <UserText>{row.contact_name}</UserText> },
    { id: 'date', header: t('sales.order.column.date', 'Ordered on'), cell: (row) => dates.date(row.order_date ?? '') ?? '' },
    { id: 'total', header: t('sales.column.total', 'Total'), cell: (row) => <Money minor={row.total_minor} currency={row.currency} /> },
    {
      id: 'delivered',
      header: t('sales.order.column.delivered', 'Delivered'),
      cell: (row) => <Progress percent={row.delivered_percent} label={t('sales.order.column.delivered', 'Delivered')} />,
    },
    {
      id: 'invoiced',
      header: t('sales.order.column.invoiced', 'Invoiced'),
      cell: (row) => <Progress percent={row.invoiced_percent ?? 0} label={t('sales.order.column.invoiced', 'Invoiced')} />,
    },
    { id: 'state', header: '', cell: (row) => <OrderStatus status={row.status} /> },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('sales.order.description', 'What your customers ordered: deliver it, in parts if you need to, and invoice it.')}
        action={
          has(SALES_ORDERS_WRITE) ? (
            <Button asChild data-testid="order-new">
              <Link href="/sales/orders/new">
                <Icon name="plus" />
                {t('sales.order.new', 'New sales order')}
              </Link>
            </Button>
          ) : undefined
        }
      />

      <SalesTabs current="orders" />

      <Tabs value={status ?? ALL} onValueChange={(v) => setStatus(v === ALL ? null : (v as Status))}>
        <TabsList className="max-w-full overflow-x-auto" data-testid="order-status-filter">
          <TabsTrigger value={ALL}>{t('sales.order.filter.all', 'All orders')}</TabsTrigger>
          {ORDER_STATUSES.map((s) => (
            <TabsTrigger key={s} value={s}>
              {statusLabel(s)}
            </TabsTrigger>
          ))}
        </TabsList>
      </Tabs>

      {orders.error ? (
        <LoadProblem
          forbidden={orders.forbidden}
          message={t('sales.order.error.list', 'The sales orders could not be loaded.')}
          onRetry={orders.refetch}
          area={t('sales.order.area', 'sales orders')}
        />
      ) : (
        <DataTable
          columns={columns}
          data={orders.data ?? []}
          isLoading={orders.loading && orders.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/sales/orders/${row.id}`)}
          emptyState={{
            title: status === null ? t('sales.order.empty', 'No sales orders yet') : t('sales.order.emptyFiltered', 'No sales orders like that'),
            description: t('sales.order.emptyHint', 'Take an order here, or turn an accepted quote into one.'),
          }}
        />
      )}
    </div>
  );
}
