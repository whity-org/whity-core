'use client';

/**
 * /sales/orders/[id] (WHIT-1584): one sales order, on section 21's record
 * page until the brand team's card arrives.
 *
 * - The lines: ordered, delivered and invoiced of each, and with a place to
 *   ship from, what the line holds there and what is still available.
 * - Deliveries: each delivery note, opening a printable copy.
 * - Invoices: the invoices made from it, opening each in Money.
 * - Details: the deal and quote it came from, the customer's own order
 *   number, the team's notes, who took it, and why it was cancelled.
 *
 * The one main button follows the state: Deliver while something is left to
 * deliver, else Invoice while something is ready to bill. Change and Cancel
 * show only while nothing is delivered or invoiced; cancelling can't be
 * undone, so it asks first.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable, phoneTotal } from '@/components/money/phone-figures';
import { OrderForm } from '@/components/sales/order-form';
import { CancelOrderDialog, DeliverDialog, InvoiceDialog } from '@/components/sales/order-dialogs';
import { OrderStatus, Progress, useOrderStatusLabel } from '@/components/sales/order-status';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { INVOICES_WRITE } from '@/lib/accounting/api';
import { quantityText } from '@/lib/inventory/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import {
  SALES_ORDERS_READ,
  SALES_ORDERS_WRITE,
  lineReadyToInvoice,
  lineToDeliver,
  percentText,
  salesOrdersApi,
  type SalesOrder,
  type SalesOrderInvoice,
} from '@/lib/sales/api';

type Open = 'edit' | 'deliver' | 'invoice' | 'cancel' | null;

export default function SalesOrderPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const orderId = Number(id);
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const toast = useToast();
  const statusLabel = useOrderStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const canWrite = has(SALES_ORDERS_WRITE);
  const canInvoice = canWrite && has(INVOICES_WRITE);
  const [open, setOpen] = useState<Open>(null);
  const [madeInvoice, setMadeInvoice] = useState<{ id: number; number?: string | null } | null>(null);

  const { data: order, error, forbidden, refetch } = useFetch(() => salesOrdersApi.get(orderId), [orderId]);

  if (!accessLoading && !has(SALES_ORDERS_READ)) {
    return <NoAccess area={t('sales.order.area', 'sales orders')} permission={SALES_ORDERS_READ} />;
  }
  if (error) {
    return <LoadProblem forbidden={forbidden} message={t('sales.order.error.one', 'The sales order could not be loaded.')} onRetry={refetch} area={t('sales.order.area', 'sales orders')} />;
  }
  if (order === null) {
    return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  const live = order.status !== 'cancelled';
  const toDeliver = live && order.lines.some((l) => Number(lineToDeliver(l)) > 0);
  const toInvoice = live && order.lines.some((l) => Number(lineReadyToInvoice(l)) > 0);
  const changeable = live && order.can_change === true;

  const deliver = (main: boolean) => (
    <Button variant={main ? 'default' : 'outline'} onClick={() => setOpen('deliver')} data-testid="order-deliver">
      <Icon name="package" />
      {t('sales.order.deliver', 'Deliver')}
    </Button>
  );
  const invoice = (main: boolean) => (
    <Button variant={main ? 'default' : 'outline'} onClick={() => setOpen('invoice')} data-testid="order-invoice">
      <Icon name="invoice" />
      {t('sales.order.invoice', 'Invoice')}
    </Button>
  );

  const actions =
    canWrite && open !== 'edit' ? (
      <>
        <OrderStatus status={order.status} />
        {changeable && (
          <Button variant="outline" onClick={() => setOpen('edit')} data-testid="order-edit">
            <Icon name="edit" />
            {t('sales.edit', 'Change')}
          </Button>
        )}
        {changeable && (
          <Button variant="outline" onClick={() => setOpen('cancel')} data-testid="order-cancel">
            {t('sales.order.cancel', 'Cancel order')}
          </Button>
        )}
        {toDeliver && toInvoice && canInvoice && invoice(false)}
        {toDeliver ? deliver(true) : toInvoice && canInvoice ? invoice(true) : null}
      </>
    ) : (
      <OrderStatus status={order.status} />
    );

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('sales.tab.orders', 'Sales orders'), href: '/sales/orders' },
              { label: order.number },
            ]}
          />
        }
        title={order.contact_name}
        description={[
          t('sales.order.heading', 'Sales order {number}', { number: order.number }),
          t('sales.order.orderedOn', 'ordered {date}', { date: dates.date(order.order_date) ?? '' }),
          ...(order.expected_on ? [t('sales.order.expectedOn', 'expected {date}', { date: dates.date(order.expected_on) ?? '' })] : []),
          statusLabel(order.status),
        ].join(' · ')}
        action={<div className="flex flex-wrap items-center gap-2">{actions}</div>}
      />

      {order.status === 'cancelled' && (
        <Alert>
          <AlertDescription>
            {order.cancelled_by_name
              ? t('sales.order.cancelledBy', 'Cancelled by {name}.', { name: order.cancelled_by_name })
              : t('sales.order.cancelledNotice', 'This order was cancelled.')}
            {order.cancel_reason ? (
              <>
                {' '}
                <UserText>{order.cancel_reason}</UserText>
              </>
            ) : null}
          </AlertDescription>
        </Alert>
      )}
      {madeInvoice && (
        <Alert data-testid="order-invoice-made">
          <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
            <span>{t('sales.order.invoiceMade', 'A draft invoice is ready to check and issue.')}</span>
            <Link href={`/money/invoices/${madeInvoice.id}`} className="text-link underline-offset-4 hover:underline">
              {t('sales.order.openInvoice', 'Open the invoice')}
            </Link>
          </AlertDescription>
        </Alert>
      )}

      {open === 'edit' ? (
        <OrderForm
          order={order}
          currency={order.currency}
          saveLabel={t('sales.form.save', 'Save changes')}
          onCancel={() => setOpen(null)}
          onSave={async (body) => {
            await salesOrdersApi.update(order.id, body);
            setOpen(null);
            toast.addToast(t('sales.order.saved', 'Sales order saved.'), 'success');
            void refetch();
          }}
        />
      ) : (
        <>
          <section className="flex flex-wrap gap-6 rounded-lg border border-border p-4 text-sm" data-testid="order-progress">
            <span className="flex flex-wrap items-center gap-2">
              <span className="text-muted-foreground">{t('sales.order.column.delivered', 'Delivered')}</span>
              <Progress percent={order.delivered_percent} label={t('sales.order.column.delivered', 'Delivered')} />
            </span>
            {order.invoices && (
              <span className="flex flex-wrap items-center gap-2">
                <span className="text-muted-foreground">{t('sales.order.column.invoiced', 'Invoiced')}</span>
                <Money minor={order.invoiced_minor ?? 0} currency={order.currency} />
                <span className="text-muted-foreground">{t('sales.order.ofTotal', 'of')}</span>
                <Money minor={order.total_minor} currency={order.currency} />
              </span>
            )}
            {order.location_name && (
              <span className="flex items-center gap-2">
                <span className="text-muted-foreground">{t('sales.order.form.place', 'Ships from')}</span>
                <UserText>{order.location_name}</UserText>
              </span>
            )}
          </section>

          <OrderLines order={order} />
          <OrderDeliveries order={order} />
          {order.invoices && <OrderInvoices invoices={order.invoices} />}
          <OrderDetails order={order} />
        </>
      )}

      {open === 'deliver' && (
        <DeliverDialog
          order={order}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={(delivery) => {
            setOpen(null);
            toast.addToast(t('sales.order.delivered', 'Delivery {number} recorded.', { number: delivery.number }), 'success');
            void refetch();
          }}
        />
      )}
      {open === 'invoice' && (
        <InvoiceDialog
          order={order}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={(made) => {
            setOpen(null);
            setMadeInvoice(made);
            void refetch();
          }}
        />
      )}
      {open === 'cancel' && (
        <CancelOrderDialog
          order={order}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={() => {
            setOpen(null);
            toast.addToast(t('sales.order.cancelled', 'Sales order cancelled.'), 'success');
            void refetch();
          }}
        />
      )}
    </div>
  );
}

function Qty({ value, unit }: { value: string; unit?: string | null }) {
  return (
    <bdi dir="ltr" className="font-mono tabular-nums">
      {quantityText(value)} {unit && <span className="text-sm text-muted-foreground">{unit}</span>}
    </bdi>
  );
}

function OrderLines({ order }: { order: SalesOrder }) {
  const t = useTranslation('admin');
  const withStock = order.lines.some((l) => l.stock);
  return (
    <section className="overflow-x-auto rounded-lg border border-border" data-testid="order-lines">
      <table className={`${phoneTable} w-full text-sm`}>
        <thead className={`${phoneHead} bg-muted/50 text-sm text-muted-foreground`}>
          <tr>
            <th className="px-4 py-3 text-start font-medium">{t('sales.column.description', 'Description')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('sales.order.column.ordered', 'Ordered')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('sales.order.column.delivered', 'Delivered')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('sales.order.column.invoiced', 'Invoiced')}</th>
            {withStock && <th className="px-4 py-3 text-end font-medium">{t('sales.order.column.stock', 'Held / available')}</th>}
            <th className="px-4 py-3 text-end font-medium">{t('sales.column.price', 'Price')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('sales.column.tax', 'Tax')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('sales.column.amount', 'Amount')}</th>
          </tr>
        </thead>
        <tbody className={`${phoneBody} divide-y divide-border`}>
          {order.lines.map((line) => (
            <tr key={line.id} className={`${phoneRow} h-12`}>
              <td className={`px-4 py-2 ${phoneName}`}>
                <UserText className="block">{line.description}</UserText>
                {line.sku && (
                  <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
                    {line.sku}
                  </bdi>
                )}
              </td>
              <FigureCell label={t('sales.order.column.ordered', 'Ordered')} className="whitespace-nowrap py-2 max-sm:py-0">
                <Qty value={line.quantity} unit={line.unit} />
              </FigureCell>
              <FigureCell label={t('sales.order.column.delivered', 'Delivered')} className="whitespace-nowrap py-2 max-sm:py-0">
                {line.needs_delivery ? <Qty value={line.delivered} /> : <span className="text-muted-foreground">{t('sales.order.noDelivery', 'No delivery')}</span>}
              </FigureCell>
              <FigureCell label={t('sales.order.column.invoiced', 'Invoiced')} className="whitespace-nowrap py-2 max-sm:py-0">
                <Qty value={line.invoiced} />
              </FigureCell>
              {withStock && (
                <FigureCell label={t('sales.order.column.stock', 'Held / available')} empty={!line.stock} className="whitespace-nowrap py-2 max-sm:py-0">
                  {line.stock ? (
                    <bdi dir="ltr" className="font-mono tabular-nums">
                      {quantityText(line.stock.reserved ?? '0')} / {quantityText(line.stock.available ?? '0')}
                      {line.stock.base_unit && <span className="ms-1 text-sm text-muted-foreground">{line.stock.base_unit}</span>}
                    </bdi>
                  ) : (
                    <span className="text-muted-foreground">–</span>
                  )}
                </FigureCell>
              )}
              <FigureCell label={t('sales.column.price', 'Price')} className="whitespace-nowrap py-2 max-sm:py-0">
                <Money minor={line.price_minor} currency={order.currency} />
                {line.discount_bp ? (
                  <span className="block text-sm text-muted-foreground">
                    {t('sales.order.lessDiscount', 'less {percent}', { percent: `${percentText(line.discount_bp)}%` })}
                  </span>
                ) : null}
              </FigureCell>
              <FigureCell label={t('sales.column.tax', 'Tax')} empty={!line.tax_bp} className="whitespace-nowrap py-2 max-sm:py-0">
                <bdi dir="ltr" className="font-mono tabular-nums">{line.tax_bp ? `${percentText(line.tax_bp)}%` : '–'}</bdi>
              </FigureCell>
              <FigureCell label={t('sales.column.amount', 'Amount')} className="whitespace-nowrap py-2 max-sm:py-0">
                <Money minor={line.line_total_minor} currency={order.currency} />
              </FigureCell>
            </tr>
          ))}
        </tbody>
        <tfoot className={`${phoneBody} border-t border-border text-sm`}>
          <tr className={phoneTotal}>
            <td className="px-4 py-2 text-muted-foreground" colSpan={withStock ? 7 : 6}>
              {order.prices_include_tax ? t('sales.subtotalIncl', 'Subtotal (prices include tax)') : t('sales.subtotal', 'Subtotal')}
            </td>
            <td className="px-4 py-2 text-end">
              <Money minor={order.subtotal_minor} currency={order.currency} />
            </td>
          </tr>
          <tr className={phoneTotal}>
            <td className="px-4 py-2 text-muted-foreground" colSpan={withStock ? 7 : 6}>
              {t('sales.tax', 'Sales tax')}
            </td>
            <td className="px-4 py-2 text-end">
              <Money minor={order.tax_minor} currency={order.currency} />
            </td>
          </tr>
          <tr className={`${phoneTotal} font-semibold`}>
            <td className="px-4 py-3" colSpan={withStock ? 7 : 6}>
              {t('sales.total', 'Total')}
            </td>
            <td className="px-4 py-3 text-end">
              <Money minor={order.total_minor} currency={order.currency} />
            </td>
          </tr>
        </tfoot>
      </table>
    </section>
  );
}

function OrderDeliveries({ order }: { order: SalesOrder }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  return (
    <section className="space-y-2" data-testid="order-deliveries">
      <h2 className="font-semibold">{t('sales.order.deliveries', 'Deliveries')}</h2>
      {order.deliveries.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('sales.order.noDeliveries', 'Nothing delivered yet.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {order.deliveries.map((d) => (
            <li key={d.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2 text-sm">
              <Link href={`/sales/orders/${order.id}/deliveries/${d.id}`} className="text-link underline-offset-4 hover:underline">
                <bdi dir="ltr" className="font-mono">
                  {d.number}
                </bdi>
              </Link>
              <span className="flex flex-wrap items-center gap-3 text-muted-foreground">
                <span>{dates.date(d.delivered_on) ?? ''}</span>
                <span>{t('sales.order.deliveryLines', '{count} lines', { count: d.lines.length })}</span>
                {d.created_by_name && <UserText>{d.created_by_name}</UserText>}
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function OrderInvoices({ invoices }: { invoices: SalesOrderInvoice[] }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const words: Record<string, string> = {
    draft: t('sales.order.invoiceStatus.draft', 'Draft'),
    waiting_approval: t('sales.order.invoiceStatus.waiting', 'Waiting for approval'),
    issued: t('sales.order.invoiceStatus.issued', 'Issued'),
    partly_paid: t('sales.order.invoiceStatus.partlyPaid', 'Partly paid'),
    paid: t('sales.order.invoiceStatus.paid', 'Paid'),
    cancelled: t('sales.order.invoiceStatus.cancelled', 'Cancelled'),
    credited: t('sales.order.invoiceStatus.credited', 'Credited'),
  };
  return (
    <section className="space-y-2" data-testid="order-invoices">
      <h2 className="font-semibold">{t('sales.order.invoices', 'Invoices')}</h2>
      {invoices.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('sales.order.noInvoices', 'Not invoiced yet.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border">
          {invoices.map((i) => (
            <li key={i.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2 text-sm">
              <Link href={`/money/invoices/${i.id}`} className="text-link underline-offset-4 hover:underline">
                {i.number ? (
                  <bdi dir="ltr" className="font-mono">
                    {i.number}
                  </bdi>
                ) : (
                  t('sales.order.draftInvoice', 'Draft invoice')
                )}
              </Link>
              <span className="flex flex-wrap items-center gap-3">
                {i.issue_date && <span className="text-muted-foreground">{dates.date(i.issue_date) ?? ''}</span>}
                <Money minor={i.total_minor} currency={i.currency} />
                <span className="text-muted-foreground">{words[i.status] ?? i.status}</span>
              </span>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function OrderDetails({ order }: { order: SalesOrder }) {
  const t = useTranslation('admin');
  const rows: { label: string; value: React.ReactNode }[] = [];
  if (order.deal_id) {
    rows.push({
      label: t('sales.order.deal', 'Deal'),
      value: (
        <Link href={`/sales/deals/${order.deal_id}`} className="text-link underline-offset-4 hover:underline">
          <UserText>{order.deal_title ?? t('sales.order.openDeal', 'Open the deal')}</UserText>
        </Link>
      ),
    });
  }
  if (order.quote_id) {
    rows.push({
      label: t('sales.order.quote', 'From quote'),
      value: (
        <Link href={`/sales/quotes/${order.quote_id}`} className="text-link underline-offset-4 hover:underline">
          {order.quote_number ? (
            <bdi dir="ltr" className="font-mono">
              {order.quote_number}
            </bdi>
          ) : (
            t('sales.order.openQuote', 'Open the quote')
          )}
        </Link>
      ),
    });
  }
  if (order.contact_email) {
    rows.push({ label: t('sales.order.email', 'Customer’s email'), value: <bdi dir="ltr">{order.contact_email}</bdi> });
  }
  if (order.customer_ref) {
    rows.push({ label: t('sales.order.form.customerRef', 'Customer’s order number'), value: <UserText>{order.customer_ref}</UserText> });
  }
  if (order.notes) {
    rows.push({ label: t('sales.form.notes', 'Notes for the team'), value: <UserText className="whitespace-pre-line">{order.notes}</UserText> });
  }
  if (order.created_by_name) {
    rows.push({ label: t('sales.order.takenBy', 'Taken by'), value: <UserText>{order.created_by_name}</UserText> });
  }
  if (rows.length === 0) return null;
  return (
    <dl className="divide-y divide-border rounded-lg border border-border text-sm" data-testid="order-details">
      {rows.map((row) => (
        <div key={row.label} className="grid gap-1 px-4 py-3 sm:grid-cols-[12rem_1fr]">
          <dt className="text-muted-foreground">{row.label}</dt>
          <dd>{row.value}</dd>
        </div>
      ))}
    </dl>
  );
}
