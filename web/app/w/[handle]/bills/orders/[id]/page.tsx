'use client';

/**
 * One sales order in the customer area (WHIT-1584): what was ordered, how
 * much of each line has been delivered, the delivery notes, and the invoices
 * made from it once issued. The team's notes never show here.
 */

import Link from 'next/link';
import { use } from 'react';
import { api } from '@/lib/api/client';
import { areaHref, useCustomerArea } from '@/lib/customer-area';
import { Card, CardContent } from '@whity/ui/card';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { UserText } from '@/components/ui/user-text';
import { LoadState, PageTitle, useAreaLoad } from '@/components/customer-area/area-parts';
import { useBillWords } from '@/components/customer-area/area-rows';
import { DocumentLines } from '@/components/customer-area/document-parts';

/** The order as the customer reads it (SalesOrders::customerView). */
interface CustomerOrder {
  id: number;
  number: string;
  status: string;
  order_date: string;
  expected_on: string | null;
  customer_ref: string;
  currency: string;
  prices_include_tax: boolean;
  subtotal_minor: number;
  tax_minor: number;
  total_minor: number;
  quote_number: string | null;
  lines: {
    description: string;
    quantity: string;
    unit: string | null;
    delivered: string;
    needs_delivery: boolean;
    price_minor: number;
    discount_bp?: number;
    tax_bp?: number;
    line_total_minor: number;
  }[];
  deliveries: { number: string; delivered_on: string; lines: { description: string; quantity: string; unit?: string | null }[] }[];
  invoices: { id: number; number: string | null; status: string; issue_date: string | null; currency: string; total_minor: number }[];
}

/** "2.500" as "2.5": quantities read best without trailing zeros. */
function quantityText(decimal: string): string {
  if (!decimal.includes('.')) return decimal;
  return decimal.replace(/0+$/, '').replace(/\.$/, '');
}

export default function CustomerOrder({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const orderId = Number(id);
  const t = useTranslation('customer');
  const { handle } = useCustomerArea();
  const [state, retry] = useAreaLoad<CustomerOrder>(
    () => api.GET('/api/v1/customer-area/{handle}/bills/orders/{id}', { params: { path: { handle, id: orderId } } }),
    [handle, orderId],
  );

  return (
    <div className="space-y-5">
      <Link href={areaHref(handle, 'bills')} className="text-sm text-muted-foreground hover:underline">
        {t('doc.back', 'All bills')}
      </Link>
      <LoadState state={state} onRetry={retry} />
      {state.kind === 'ready' && <OrderView handle={handle} order={state.data} />}
    </div>
  );
}

function OrderView({ handle, order }: { handle: string; order: CustomerOrder }) {
  const t = useTranslation('customer');
  const dates = useDateDisplay();
  const words = useBillWords();
  const goods = order.lines.filter((l) => l.needs_delivery);

  return (
    <>
      <PageTitle>
        {words.kind.order}{' '}
        <bdi dir="ltr" className="font-mono">
          {order.number}
        </bdi>
      </PageTitle>
      <p className="text-muted-foreground">
        {words.status({ kind: 'order', status: order.status, overdue: false, due_minor: 0 })} ·{' '}
        {t('order.orderedOn', 'Ordered {date}', { date: dates.date(order.order_date) ?? '' })}
        {order.expected_on ? ` · ${t('order.expectedOn', 'Expected {date}', { date: dates.date(order.expected_on) ?? '' })}` : ''}
        {order.customer_ref ? (
          <>
            {' · '}
            {t('order.yourRef', 'Your ref. {ref}', { ref: order.customer_ref })}
          </>
        ) : null}
      </p>
      <DocumentLines
        lines={order.lines.map((l) => ({ ...l, total_minor: l.line_total_minor }))}
        currency={order.currency}
        subtotal={order.subtotal_minor}
        tax={order.tax_minor}
        total={order.total_minor}
        pricesIncludeTax={order.prices_include_tax}
      />

      {goods.length > 0 && (
        <Card data-testid="customer-order-delivered">
          <CardContent className="p-0">
            <h2 className="px-4 pt-4 font-medium">{t('order.delivery', 'Delivery')}</h2>
            <ul className="divide-y divide-border">
              {goods.map((l, i) => (
                <li key={i} className="flex min-h-12 items-center justify-between gap-3 px-4 py-2 text-sm">
                  <UserText className="min-w-0 truncate">{l.description}</UserText>
                  <span className="shrink-0 text-muted-foreground">
                    {t('order.deliveredOf', '{delivered} of {quantity} delivered', {
                      delivered: quantityText(l.delivered),
                      quantity: `${quantityText(l.quantity)}${l.unit ? ` ${l.unit}` : ''}`,
                    })}
                  </span>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}

      {order.deliveries.length > 0 && (
        <Card data-testid="customer-order-deliveries">
          <CardContent className="p-0">
            <h2 className="px-4 pt-4 font-medium">{t('order.deliveries', 'Delivery notes')}</h2>
            <ul className="divide-y divide-border">
              {order.deliveries.map((d) => (
                <li key={d.number} className="space-y-1 px-4 py-3 text-sm">
                  <div className="flex items-center justify-between gap-3">
                    <bdi dir="ltr" className="font-mono">
                      {d.number}
                    </bdi>
                    <span className="text-muted-foreground">{dates.date(d.delivered_on) ?? ''}</span>
                  </div>
                  <ul className="text-muted-foreground">
                    {d.lines.map((l, i) => (
                      <li key={i}>
                        <UserText>{l.description}</UserText>{' '}
                        <bdi dir="ltr" className="font-mono">
                          {quantityText(l.quantity)}
                          {l.unit ? ` ${l.unit}` : ''}
                        </bdi>
                      </li>
                    ))}
                  </ul>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}

      {order.invoices.length > 0 && (
        <Card data-testid="customer-order-invoices">
          <CardContent className="p-0">
            <h2 className="px-4 pt-4 font-medium">{t('order.invoices', 'Invoices')}</h2>
            <ul className="divide-y divide-border">
              {order.invoices.map((i) => (
                <li key={i.id}>
                  <Link
                    href={areaHref(handle, `bills/invoices/${i.id}`)}
                    className="flex min-h-12 items-center justify-between gap-3 px-4 py-2 text-sm outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                  >
                    <span>
                      {words.kind.invoice}{' '}
                      <bdi dir="ltr" className="font-mono">
                        {i.number}
                      </bdi>
                    </span>
                    <Money minor={i.total_minor} currency={i.currency} />
                  </Link>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>
      )}
    </>
  );
}
