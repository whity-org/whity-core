'use client';

/** A sales order's state as a badge (WHIT-1584): plain words, tokens only. */

import { Badge } from '@whity/ui/badge';
import { useTranslation } from '@whity/features/i18n';
import type { OrderStatus as Status } from '@/lib/sales/api';

export function useOrderStatusLabel(): (status: Status) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'open':
        return t('sales.order.status.open', 'Open');
      case 'partly_delivered':
        return t('sales.order.status.partlyDelivered', 'Partly delivered');
      case 'delivered':
        return t('sales.order.status.delivered', 'Delivered');
      case 'invoiced':
        return t('sales.order.status.invoiced', 'Invoiced');
      default:
        return t('sales.order.status.cancelled', 'Cancelled');
    }
  };
}

export function OrderStatus({ status }: { status: Status }) {
  const label = useOrderStatusLabel()(status);
  const variant =
    status === 'invoiced' ? 'success' : status === 'delivered' ? 'info' : status === 'partly_delivered' ? 'warning' : status === 'cancelled' ? 'destructive' : 'outline';
  return (
    <Badge variant={variant} data-testid="order-status">
      {label}
    </Badge>
  );
}

/** How far along something is: a thin bar and the percent, or a dash when it doesn't apply. */
export function Progress({ percent, label }: { percent: number | null | undefined; label: string }) {
  if (percent === null || percent === undefined) {
    return <span className="text-muted-foreground">–</span>;
  }
  const value = Math.max(0, Math.min(100, Math.round(percent)));
  return (
    <span className="inline-flex items-center gap-2" title={label}>
      <span
        className="h-1.5 w-16 overflow-hidden rounded-full bg-muted"
        role="progressbar"
        aria-label={label}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={value}
      >
        <span className="block h-full rounded-full bg-primary" style={{ inlineSize: `${value}%` }} />
      </span>
      <bdi dir="ltr" className="font-mono text-sm tabular-nums">
        {value}%
      </bdi>
    </span>
  );
}
