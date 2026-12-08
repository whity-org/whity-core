'use client';

/**
 * An invoice's and a payment's state as a badge, in plain words (design
 * section 32 §9.5): "Late" rather than "Overdue", "Cheque to collect" rather
 * than "PDC". Tokens only.
 */

import { Badge } from '@whity/ui/badge';
import { useTranslation } from '@whity/features/i18n';
import type { InvoiceFilter, Payment, PaymentMethod } from '@/lib/accounting/api';

export function useInvoiceStatusLabel(): (status: InvoiceFilter) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'draft':
        return t('money.invoice.status.draft', 'Draft');
      case 'waiting_approval':
        return t('money.invoice.status.waiting', 'Waiting for approval');
      case 'issued':
        return t('money.invoice.status.issued', 'Waiting for payment');
      case 'partly_paid':
        return t('money.invoice.status.partlyPaid', 'Partly paid');
      case 'overdue':
        return t('money.invoice.status.overdue', 'Late');
      case 'paid':
        return t('money.invoice.status.paid', 'Paid');
      case 'credited':
        return t('money.invoice.status.credited', 'Credited');
      default:
        return t('money.invoice.status.cancelled', 'Cancelled');
    }
  };
}

/** An invoice's badge; a late one says so whatever it is waiting for. */
export function InvoiceStatus({ status, overdue = false }: { status: InvoiceFilter; overdue?: boolean }) {
  const shown: InvoiceFilter = overdue && (status === 'issued' || status === 'partly_paid') ? 'overdue' : status;
  const label = useInvoiceStatusLabel()(shown);
  const variant =
    shown === 'paid'
      ? 'success'
      : shown === 'overdue'
        ? 'destructive'
        : shown === 'waiting_approval' || shown === 'partly_paid'
          ? 'warning'
          : shown === 'issued'
            ? 'info'
            : 'outline';
  return (
    <Badge variant={variant} data-testid="invoice-status">
      {label}
    </Badge>
  );
}

export function usePaymentMethodLabel(): (method: PaymentMethod) => string {
  const t = useTranslation('admin');
  return (method) => {
    switch (method) {
      case 'cash':
        return t('money.method.cash', 'Cash');
      case 'bank_transfer':
        return t('money.method.bankTransfer', 'Bank transfer');
      case 'cliq':
        return t('money.method.cliq', 'CliQ');
      case 'card':
        return t('money.method.card', 'Card');
      case 'cheque':
        return t('money.method.cheque', 'Cheque');
      case 'whity_pay':
        return t('money.method.whityPay', 'Online payment');
      default:
        return t('money.method.other', 'Other');
    }
  };
}

/** A payment's badge: a cheque's own state when it has one, a transfer as such. */
export function PaymentStatus({ payment }: { payment: Payment }) {
  const t = useTranslation('admin');
  if (payment.status === 'bounced' || payment.cheque_status === 'bounced') {
    return <Badge variant="destructive">{t('money.payment.status.bounced', 'Cheque bounced')}</Badge>;
  }
  if (payment.cheque_status === 'waiting') {
    return <Badge variant="warning">{t('money.payment.status.chequeWaiting', 'Cheque to collect')}</Badge>;
  }
  if (payment.direction === 'transfer') {
    return <Badge variant="outline">{t('money.payment.status.transfer', 'Moved between accounts')}</Badge>;
  }
  if (payment.direction === 'in' && payment.unallocated_minor > 0) {
    return <Badge variant="info">{t('money.payment.status.credit', 'Part is customer credit')}</Badge>;
  }
  return <Badge variant="success">{t('money.payment.status.recorded', 'Recorded')}</Badge>;
}
