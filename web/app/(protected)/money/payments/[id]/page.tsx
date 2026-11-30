'use client';

/**
 * /money/payments/[id] (WHIT-1318, design section 32 §5.4): one payment.
 * Who paid, how, when and how much in its own currency; the invoices it
 * settled; and what is left as the customer's credit, with Settle an invoice
 * to use it. A waiting cheque offers Deposit (the main button) and The cheque
 * bounced, which can't be undone and asks first.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { PaymentStatus, usePaymentMethodLabel } from '@/components/money/money-status';
import { AllocateDialog, BounceDialog, DepositDialog } from '@/components/money/payment-dialogs';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { PAYMENTS_READ, PAYMENTS_WRITE, accountingApi, type Payment } from '@/lib/accounting/api';

export default function PaymentPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const paymentId = Number(id);
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const methodLabel = usePaymentMethodLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const allowed = !accessLoading && has(PAYMENTS_READ);
  const {
    data: payment,
    loading,
    error,
    forbidden,
    refetch,
  } = useFetch(() => (allowed ? accountingApi.payment(paymentId) : Promise.resolve(null)), [allowed, paymentId]);
  const [dialog, setDialog] = useState<'allocate' | 'deposit' | 'bounce' | null>(null);

  if (!accessLoading && !has(PAYMENTS_READ)) {
    return <NoAccess area={t('money.payments.area', 'payments')} permission={PAYMENTS_READ} />;
  }

  const crumbs = (label: string) => (
    <Breadcrumb
      linkComponent={Link}
      items={[{ label: t('money.title', 'Money'), href: '/money' }, { label: t('money.tab.payments', 'Payments'), href: '/money/payments' }, { label }]}
    />
  );

  if (error || (!loading && !payment)) {
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs(t('money.invoice.payment', 'Payment'))} title={t('money.invoice.payment', 'Payment')} />
        <LoadProblem
          forbidden={forbidden}
          message={t('money.error.payment', 'The payment could not be loaded.')}
          onRetry={refetch}
          area={t('money.payments.area', 'payments')}
        />
      </div>
    );
  }
  if (!payment) return null;

  const canWrite = has(PAYMENTS_WRITE);
  const waitingCheque = payment.cheque_status === 'waiting' && payment.status === 'posted';
  const done = (text: string) => (p: Payment) => {
    setDialog(null);
    toast.addToast(text, 'success');
    void p;
    refetch();
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs(payment.number)}
        title={payment.direction === 'transfer' ? t('money.payment.transferTitle', 'Money moved') : (payment.contact_name ?? payment.number)}
        description={[payment.number, dates.date(payment.paid_on) ?? '', methodLabel(payment.method)].filter((s) => s !== '').join(' · ')}
        action={
          <div className="flex flex-wrap items-center gap-2">
            <PaymentStatus payment={payment} />
            {canWrite && waitingCheque && (
              <>
                <Button variant="outline" onClick={() => setDialog('bounce')} data-testid="cheque-bounce">
                  {t('money.bounce.title', 'The cheque bounced')}
                </Button>
                <Button onClick={() => setDialog('deposit')} data-testid="cheque-deposit">
                  {t('money.deposit.confirm', 'Deposit')}
                </Button>
              </>
            )}
            {canWrite && payment.direction === 'in' && payment.status === 'posted' && payment.unallocated_minor > 0 && (
              <Button variant={waitingCheque ? 'outline' : 'default'} onClick={() => setDialog('allocate')} data-testid="payment-allocate">
                {t('money.allocate.title', 'Settle an invoice')}
              </Button>
            )}
          </div>
        }
      />

      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-4" data-testid="payment-facts">
        <Fact label={t('money.column.amount', 'Amount')}>
          <Money minor={payment.amount_minor} currency={payment.currency} className="font-semibold" />
        </Fact>
        {payment.direction !== 'transfer' && payment.contact_id && (
          <Fact label={payment.direction === 'out' ? t('money.column.supplier', 'Supplier') : t('money.form.customer', 'Customer')}>
            <Link href={`/contacts/${payment.contact_id}`} className="text-primary hover:underline">
              <UserText>{payment.contact_name ?? ''}</UserText>
            </Link>
          </Fact>
        )}
        {payment.direction === 'in' && (
          <Fact label={t('money.payment.credit', 'Left as credit')}>
            <Money minor={payment.unallocated_minor} currency={payment.currency} />
          </Fact>
        )}
        {payment.reference && <Fact label={t('money.payment.reference', 'Reference')}>{payment.reference}</Fact>}
        {payment.method === 'cheque' && (
          <Fact label={t('money.payment.cheque', 'Cheque')}>
            <bdi dir="ltr" className="font-mono">
              {payment.cheque_number ?? ''}
            </bdi>
            {payment.cheque_bank && <span className="ms-2">{payment.cheque_bank}</span>}
            {payment.cheque_due_on && <span className="ms-2 text-muted-foreground">{dates.date(payment.cheque_due_on) ?? ''}</span>}
          </Fact>
        )}
        {(payment.fee_minor ?? 0) > 0 && (
          <Fact label={t('money.payment.fee', 'Fee')}>
            <Money minor={payment.fee_minor ?? 0} currency={payment.currency} />
          </Fact>
        )}
      </section>

      {payment.direction !== 'transfer' && (
        <section className="space-y-2 rounded-lg border border-border p-5" data-testid="payment-allocations">
          <h2 className="font-semibold">{t('money.payment.settled', 'What it paid')}</h2>
          {(payment.allocations ?? []).length === 0 ? (
            <p className="text-sm text-muted-foreground">{t('money.payment.settledNone', 'No invoices yet: it is all the customer’s credit.')}</p>
          ) : (
            <ul className="divide-y divide-border text-sm">
              {(payment.allocations ?? []).map((a) => (
                <li key={a.id} className="flex min-h-12 items-center justify-between gap-3">
                  <span>
                    <Link href={`/money/${payment.direction === 'out' ? 'bills' : 'invoices'}/${a.invoice_id}`} className="text-primary hover:underline">
                      <bdi dir="ltr" className="font-mono">
                        {a.invoice_number ?? ''}
                      </bdi>
                    </Link>
                    {a.released && <span className="ms-2 text-muted-foreground">{t('money.payment.released', 'reopened when the cheque bounced')}</span>}
                  </span>
                  <Money minor={a.amount_minor} currency={payment.currency} />
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {payment.notes && (
        <section className="rounded-lg border border-border p-5">
          <p className="whitespace-pre-wrap text-sm">
            <UserText>{payment.notes}</UserText>
          </p>
        </section>
      )}

      {dialog === 'allocate' && (
        <AllocateDialog payment={payment} onOpenChange={() => setDialog(null)} onDone={done(t('money.allocate.done', 'Invoice settled.'))} />
      )}
      {dialog === 'deposit' && (
        <DepositDialog payment={payment} onOpenChange={() => setDialog(null)} onDone={done(t('money.deposit.done', 'Cheque deposited.'))} />
      )}
      {dialog === 'bounce' && (
        <BounceDialog
          payment={payment}
          onOpenChange={() => setDialog(null)}
          onDone={done(t('money.bounce.done', 'Bounce recorded; the invoices are open again.'))}
        />
      )}
    </div>
  );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1">
      <p className="text-sm text-muted-foreground">{label}</p>
      <div>{children}</div>
    </div>
  );
}
