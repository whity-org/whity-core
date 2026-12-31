'use client';

/**
 * Small pieces the platform screens share (design section 45 §4): statuses in
 * plain words, a percentage, what a plan costs, and what went wrong.
 */

import { useCallback } from 'react';
import type { ReactNode } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { LISTINGS_LIMIT, ORDERS_LIMIT, PlatformRequestError, percentText, type PlatformPayment, type VendorStatus } from '@/lib/platform/api';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Money } from '@whity/ui/money/money';

export { useLocalName };

export function useVendorStatusLabel(): (status: VendorStatus) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'invited':
        return t('marketplace.status.invited', 'Invited');
      case 'applied':
        return t('marketplace.status.applied', 'Waiting for a decision');
      case 'approved':
        return t('marketplace.status.approved', 'Approved');
      case 'suspended':
        return t('marketplace.status.suspended', 'Suspended');
      case 'refused':
        return t('marketplace.status.refused', 'Refused');
      default:
        return t('marketplace.status.left', 'Left');
    }
  };
}

const STATUS_LOOK = { invited: 'info', applied: 'warning', approved: 'success', suspended: 'destructive', refused: 'outline', left: 'outline' } as const;

export function VendorStatusBadge({ status }: { status: VendorStatus }) {
  const label = useVendorStatusLabel()(status);
  return (
    <Badge variant={STATUS_LOOK[status]} data-testid="vendor-status">
      {label}
    </Badge>
  );
}

/** Basis points as a percentage, Western digits, left to right in both languages. */
export function BasisPoints({ value }: { value: number }) {
  return (
    <bdi dir="ltr" className="font-mono tabular-nums">
      {percentText(value)}%
    </bdi>
  );
}

/** "$29.00 a month", or Free. */
export function PlanPrice({ plan }: { plan: { price_minor: number; currency: string; interval: 'month' | 'year' } }) {
  const t = useTranslation('admin');
  if (plan.price_minor === 0) return <>{t('marketplace.plan.free', 'Free')}</>;
  return (
    <span className="whitespace-nowrap">
      <Money minor={plan.price_minor} currency={plan.currency} />{' '}
      {plan.interval === 'year' ? t('marketplace.plan.aYear', 'a year') : t('marketplace.plan.aMonth', 'a month')}
    </span>
  );
}

/** Whether the vendor has paid for its plan, in plain words; both sides see the same. */
export function PaymentState({ payment }: { payment: PlatformPayment }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const until = payment.paid_until === null ? null : dates.date(payment.paid_until);
  if (payment.status === 'paid') {
    return (
      <span className="inline-flex flex-wrap items-center gap-2" data-testid="vendor-payment">
        <Badge variant="success">{t('marketplace.payment.paid', 'Paid')}</Badge>
        {until && (
          <span className="text-sm text-muted-foreground">
            {payment.renews ? t('marketplace.payment.renews', 'Renews on {date}', { date: until }) : t('marketplace.payment.until', 'Until {date}, then it ends', { date: until })}
          </span>
        )}
      </span>
    );
  }
  return (
    <Badge variant={payment.status === 'due' ? 'warning' : 'destructive'} data-testid="vendor-payment">
      {payment.status === 'due' ? t('marketplace.payment.due', 'Not paid yet') : t('marketplace.payment.late', 'Payment failed')}
    </Badge>
  );
}

/** What went wrong, in the reader's language where the screen knows it, else the server's own sentence. */
export function usePlatformErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  return useCallback(
    (error: unknown) => {
      const known = error instanceof PlatformRequestError ? error : null;
      switch (known?.code) {
        case 'wrong_status':
          return t('marketplace.error.changed', 'This has just changed. Reload the page to see how it is now.');
        case 'terms_changed':
          return t('marketplace.error.terms', 'The platform has changed what it offers. Read the invitation again.');
        case 'nothing_to_pay':
          return t('marketplace.error.nothingToPay', 'There is nothing to pay for now.');
        case 'already_paid':
          return t('marketplace.error.alreadyPaid', 'This plan is paid for already.');
        case 'not_sold':
          return t('marketplace.error.notSold', 'This platform can’t take payments yet. Ask the platform how to pay.');
        case 'text_empty':
          return t('marketplace.error.textEmpty', 'Write something here first.');
        case 'text_long':
          return t('marketplace.error.textLong', 'This is too long. Use at most {max} characters.', {
            max: String((known.body as { details?: { max?: unknown } } | null | undefined)?.details?.max ?? ''),
          });
        default:
          return known !== null && known.status >= 400 && known.status < 500 && known.serverMessage !== null
            ? known.serverMessage
            : t('marketplace.error.failed', 'That didn’t work. Try again.');
      }
    },
    [t]
  );
}

export function Problem({ children }: { children: ReactNode }) {
  return children ? (
    <Alert variant="destructive">
      <AlertDescription>{children}</AlertDescription>
    </Alert>
  ) : null;
}

/** A label and its value on a record page. */
export function Fact({ label, children, wide = false }: { label: string; children: ReactNode; wide?: boolean }) {
  return (
    <div className={wide ? 'space-y-1 sm:col-span-2 lg:col-span-3' : 'space-y-1'}>
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="font-medium">{children}</dd>
    </div>
  );
}

/** A label over a control that has none of its own. */
export function Labelled({ id, label, help, children }: { id: string; label: string; help?: string | null; children: ReactNode }) {
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-xs font-semibold text-foreground">
        {label}
      </label>
      {children}
      {help && (
        <p id={`${id}-help`} className="text-sm text-muted-foreground">
          {help}
        </p>
      )}
    </div>
  );
}

/** "As" a language: a commission left empty falls back to the plan's or the platform's. */
export function useCommissionFrom(): (vendor: { own_commission_bp: number | null; plan: unknown }, plan: { commission_bp: number | null } | undefined) => string {
  const t = useTranslation('admin');
  return (vendor, plan) =>
    vendor.own_commission_bp !== null
      ? t('marketplace.commission.own', 'Its own')
      : plan && plan.commission_bp !== null
        ? t('marketplace.commission.plan', 'From its plan')
        : t('marketplace.commission.platform', 'The platform’s');
}

/** The limits core knows, in words. A plugin's own are its screens' to show. */
export function PlanLimits({ limits }: { limits: Record<string, number> }) {
  const t = useTranslation('admin');
  const parts = [
    limits[LISTINGS_LIMIT] === undefined ? null : t('marketplace.limit.listings', 'Listings: up to {count}', { count: limits[LISTINGS_LIMIT] }),
    limits[ORDERS_LIMIT] === undefined ? null : t('marketplace.limit.orders', 'Orders a month: up to {count}', { count: limits[ORDERS_LIMIT] }),
  ].filter((part): part is string => part !== null);
  if (parts.length === 0) return <span className="text-muted-foreground">{t('marketplace.limit.none', 'No limits')}</span>;
  return (
    <span>
      {parts.map((part) => (
        <span key={part} className="block">
          {part}
        </span>
      ))}
    </span>
  );
}
