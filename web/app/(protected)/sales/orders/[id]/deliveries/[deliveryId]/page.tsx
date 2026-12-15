'use client';

/**
 * /sales/orders/[id]/deliveries/[deliveryId] (WHIT-1584): one delivery note,
 * ready to print. The workspace's name, the note's number and day, the
 * customer, the order it belongs to, and what went: description and quantity,
 * no prices. Print prints only the note (the app around it is hidden), on the
 * printed scale. Space for a signature on receipt.
 */

import { use } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useBranding } from '@/lib/branding-context';
import { quantityText } from '@/lib/inventory/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { SALES_ORDERS_READ, salesOrdersApi } from '@/lib/sales/api';

/** While printing, only the note shows: everything else on the page is hidden. */
const PRINT_CSS = `@media print {
  body * { visibility: hidden !important; }
  [data-print-root], [data-print-root] * { visibility: visible !important; }
  [data-print-root] { position: absolute; inset-block-start: 0; inset-inline-start: 0; inline-size: 100%; border: 0 !important; }
}`;

export default function DeliveryNotePage({ params }: { params: Promise<{ id: string; deliveryId: string }> }) {
  const { id, deliveryId } = use(params);
  const orderId = Number(id);
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const branding = useBranding();
  const { has, loading: accessLoading } = useCapabilities();

  const { data, error, forbidden, refetch } = useFetch(async () => {
    const [delivery, order] = await Promise.all([salesOrdersApi.delivery(orderId, Number(deliveryId)), salesOrdersApi.get(orderId)]);
    return { delivery, order };
  }, [orderId, deliveryId]);

  if (!accessLoading && !has(SALES_ORDERS_READ)) {
    return <NoAccess area={t('sales.order.area', 'sales orders')} permission={SALES_ORDERS_READ} />;
  }
  if (error) {
    return (
      <LoadProblem forbidden={forbidden} message={t('sales.order.error.delivery', 'The delivery note could not be loaded.')} onRetry={refetch} area={t('sales.order.area', 'sales orders')} />
    );
  }
  if (data === null) {
    return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  const { delivery, order } = data;

  return (
    <div className="space-y-6">
      <style>{PRINT_CSS}</style>
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.tab.orders', 'Sales orders'), href: '/sales/orders' },
              { label: order.number, href: `/sales/orders/${order.id}` },
              { label: delivery.number },
            ]}
          />
        }
        title={t('sales.order.deliveryNoteTitle', 'Delivery note {number}', { number: delivery.number })}
        action={
          <Button onClick={() => window.print()} data-testid="delivery-print">
            <Icon name="print" />
            {t('sales.order.print', 'Print')}
          </Button>
        }
      />

      <article data-print-root className="mx-auto max-w-3xl space-y-6 rounded-lg border border-border bg-card p-8 text-foreground" data-testid="delivery-note">
        <header className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p className="font-semibold">
              <UserText>{branding.siteName}</UserText>
            </p>
            {order.location_name && (
              <p className="text-sm text-muted-foreground">
                {t('sales.order.shippedFrom', 'Shipped from {place}', { place: order.location_name })}
              </p>
            )}
          </div>
          <div className="text-end">
            <h1 className="text-lg font-semibold">{t('sales.order.deliveryNoteHeading', 'Delivery note')}</h1>
            <p>
              <bdi dir="ltr" className="font-mono">
                {delivery.number}
              </bdi>
            </p>
            <p className="text-sm text-muted-foreground">{dates.date(delivery.delivered_on) ?? ''}</p>
          </div>
        </header>

        <dl className="grid gap-3 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-muted-foreground">{t('sales.order.deliverTo', 'Delivered to')}</dt>
            <dd className="font-medium">
              <UserText>{order.contact_name}</UserText>
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t('sales.order.forOrder', 'For order')}</dt>
            <dd>
              <bdi dir="ltr" className="font-mono">
                {order.number}
              </bdi>
              {order.customer_ref ? (
                <span className="ms-2 text-muted-foreground">
                  {t('sales.order.yourRef', 'your ref. {ref}', { ref: order.customer_ref })}
                </span>
              ) : null}
            </dd>
          </div>
        </dl>

        <table className="w-full text-sm">
          <thead className="border-b border-border text-muted-foreground">
            <tr>
              <th className="py-2 text-start font-medium">{t('sales.column.description', 'Description')}</th>
              <th className="py-2 text-end font-medium">{t('sales.column.quantity', 'Quantity')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {delivery.lines.map((line, i) => (
              <tr key={`${line.order_line_id}-${i}`} className="h-12">
                <td className="py-2">
                  <UserText>{line.description}</UserText>
                </td>
                <td className="whitespace-nowrap py-2 text-end">
                  <bdi dir="ltr" className="font-mono tabular-nums">
                    {quantityText(line.quantity)} {line.unit && <span className="text-muted-foreground">{line.unit}</span>}
                  </bdi>
                </td>
              </tr>
            ))}
          </tbody>
        </table>

        {delivery.note ? (
          <p className="text-sm">
            <span className="text-muted-foreground">{t('sales.order.deliveryNoteLabel', 'Note:')}</span> <UserText className="whitespace-pre-line">{delivery.note}</UserText>
          </p>
        ) : null}

        <div className="grid gap-8 pt-6 text-sm sm:grid-cols-2">
          <div className="border-t border-border pt-2 text-muted-foreground">{t('sales.order.receivedBy', 'Received by (name and signature)')}</div>
          <div className="border-t border-border pt-2 text-muted-foreground">{t('sales.order.receivedOn', 'Date received')}</div>
        </div>
      </article>
    </div>
  );
}
