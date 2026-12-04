'use client';

/**
 * /money/takings/[id] (WHIT-1518, design section 45 §7): one payment a
 * customer makes. Where it is now, the link they pay with while they can, what
 * a person has to decide about, its refunds and what happened to it. Refund
 * needs `payments:refund`; everything else `payments:write`.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { CaptureDialog, RefundDialog, SettleRefundDialog, isolated } from '@/components/money/taking-dialogs';
import { CASH, TakingStatus, useTakingWords } from '@/components/money/taking-words';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { PAYMENTS_READ, PAYMENTS_WRITE } from '@/lib/accounting/api';
import { PAYMENTS_REFUND, takingsApi, type TakingDetail, type TakingRefund } from '@/lib/payments/api';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { CopyBlock } from '@whity/ui/copy-block';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Open = 'capture' | 'refund' | 'release' | TakingRefund | null;

/** A person's name that keeps its own direction next to an Arabic date. */
const named = (name: string): string => `\u2068${name}\u2069`;

export default function TakingPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const takingId = Number(id);
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const words = useTakingWords();
  const { has, loading: accessLoading } = useCapabilities();
  const allowed = !accessLoading && has(PAYMENTS_READ);
  const loaded = useFetch(() => (allowed ? takingsApi.get(takingId) : Promise.resolve(null)), [allowed, takingId]);
  const [changed, setChanged] = useState<TakingDetail | null>(null);
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState<'check' | 'dealt' | null>(null);
  const taking = changed?.id === takingId ? changed : loaded.data;

  if (!accessLoading && !has(PAYMENTS_READ)) {
    return <NoAccess area={t('takings.area', 'takings')} permission={PAYMENTS_READ} />;
  }

  const crumbs = (label: string) => (
    <Breadcrumb
      linkComponent={Link}
      items={[{ label: t('money.title', 'Money'), href: '/money' }, { label: t('money.tab.takings', 'Takings'), href: '/money/takings' }, { label }]}
    />
  );
  if (loaded.error || (!loaded.loading && !taking)) {
    const title = t('money.invoice.payment', 'Payment');
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs(title)} title={title} />
        <LoadProblem
          forbidden={loaded.forbidden}
          message={t('money.error.payment', 'The payment could not be loaded.')}
          onRetry={loaded.refetch}
          area={t('takings.area', 'takings')}
        />
      </div>
    );
  }
  if (!taking) return null;

  const cash = taking.gateway === CASH;
  const canWrite = has(PAYMENTS_WRITE);
  const canRefund = has(PAYMENTS_REFUND);
  const refundable = canRefund && taking.can.refund_minor > 0;
  const done = (text: string) => (next: TakingDetail) => {
    setOpen(null);
    setChanged(next);
    toast.addToast(text, 'success');
  };
  const run = async (what: 'check' | 'dealt') => {
    setBusy(what);
    try {
      const next = await (what === 'check' ? takingsApi.check(taking.id) : takingsApi.dealtWith(taking.id));
      setChanged(next);
      toast.addToast(
        what === 'dealt'
          ? t('takings.dealtWithDone', 'Marked as dealt with.')
          : next.state === taking.state
            ? t('takings.checkedSame', 'Nothing new at the provider.')
            : t('takings.checkedNew', 'It is now: {state}', { state: words.state(next.state, next.gateway) }),
        'success'
      );
    } catch (e) {
      toast.addToast(words.errorText(e), 'error');
    } finally {
      setBusy(null);
    }
  };
  const amount = isolated(taking.amount_minor, taking.currency);
  const problem = taking.problem !== null ? words.problem(taking.problem) : null;
  const about = words.about(taking);
  const title = taking.customer !== '' ? taking.customer : about !== '' ? about : taking.reference;
  const instructions = Object.entries(taking.instructions);

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs(title)}
        title={title}
        description={[about !== title ? about : '', words.gateway(taking.gateway_label), dates.dateTime(taking.created_at) ?? ''].filter((s) => s !== '').join(' · ')}
        action={
          <div className="flex flex-wrap items-center gap-2">
            <TakingStatus taking={taking} />
            {canWrite && taking.can.check && (
              <Button variant="outline" loading={busy === 'check'} onClick={() => void run('check')} data-testid="taking-check">
                {t('takings.check', 'Check again')}
              </Button>
            )}
            {canWrite && taking.can.void && (
              <Button variant="outline" onClick={() => setOpen('release')} data-testid="taking-release">
                {t('takings.release', 'Cancel payment')}
              </Button>
            )}
            {canWrite && taking.can.capture && (
              <Button onClick={() => setOpen('capture')} data-testid="taking-capture">
                {cash ? t('takings.markPaid', 'Mark as paid') : t('takings.capture', 'Take the money')}
              </Button>
            )}
            {refundable && (
              <Button variant="outline" onClick={() => setOpen('refund')} data-testid="taking-refund">
                {t('takings.refund', 'Refund')}
              </Button>
            )}
          </div>
        }
      />

      {problem && (
        <Alert variant="warning" data-testid="taking-problem">
          <AlertTitle>{problem.title}</AlertTitle>
          <AlertDescription className="space-y-3">
            <p>{problem.body}</p>
            {canWrite && (
              <Button variant="outline" size="sm" loading={busy === 'dealt'} onClick={() => void run('dealt')} data-testid="taking-dealt-with">
                {t('takings.dealtWith', 'I dealt with it')}
              </Button>
            )}
          </AlertDescription>
        </Alert>
      )}

      {taking.state === 'requires_action' && (taking.pay_url !== null || instructions.length > 0) && (
        <section className="space-y-3 rounded-lg border border-border p-5" data-testid="taking-link">
          <h2 className="font-semibold">{t('takings.linkTitle', 'Send this to the customer')}</h2>
          {taking.pay_url !== null && (
            <CopyBlock value={taking.pay_url} copyLabel={t('takings.copy', 'Copy the link')} copiedLabel={t('takings.copied', 'Copied')} />
          )}
          {instructions.map(([name, value]) => (
            <CopyBlock key={name} caption={name} value={value} copyLabel={t('takings.copyValue', 'Copy')} copiedLabel={t('takings.copied', 'Copied')} />
          ))}
          {taking.expires_at !== null && (
            <p className="text-sm text-muted-foreground">
              {t('takings.until', 'They can pay until {when}.', { when: dates.dateTime(taking.expires_at) ?? '' })}
            </p>
          )}
        </section>
      )}

      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-4" data-testid="taking-facts">
        <Fact label={t('takings.asked', 'Asked for')}>
          <Money minor={taking.amount_minor} currency={taking.currency} className="font-semibold" />
        </Fact>
        <Fact label={t('takings.state.paid', 'Paid')}>
          <Money minor={taking.captured_minor} currency={taking.currency} />
        </Fact>
        {taking.refunded_minor > 0 && (
          <Fact label={t('takings.state.refunded', 'Refunded')}>
            <Money minor={taking.refunded_minor} currency={taking.currency} />
          </Fact>
        )}
        {taking.state === 'authorised' && taking.capture_by !== null && (
          <Fact label={t('takings.reservedUntil', 'Reserved until')}>{dates.dateTime(taking.capture_by) ?? ''}</Fact>
        )}
        {taking.contact_id !== null && (
          <Fact label={t('money.form.customer', 'Customer')}>
            <Link href={`/contacts/${taking.contact_id}`} className="text-primary hover:underline">
              <UserText>{taking.customer}</UserText>
            </Link>
          </Fact>
        )}
        <Fact label={t('takings.reference', 'Reference')}>
          <bdi dir="ltr" className="font-mono text-sm break-all">
            {taking.reference}
          </bdi>
        </Fact>
        {taking.gateway_ref !== null && taking.gateway_ref !== taking.reference && (
          <Fact label={t('takings.providerReference', 'The provider’s reference')}>
            <bdi dir="ltr" className="font-mono text-sm break-all">
              {taking.gateway_ref}
            </bdi>
          </Fact>
        )}
      </section>

      {taking.refunds.length > 0 && (
        <section className="space-y-2 rounded-lg border border-border p-5" data-testid="taking-refunds">
          <h2 className="font-semibold">{t('takings.refunds', 'Refunds')}</h2>
          <ul className="divide-y divide-border text-sm">
            {taking.refunds.map((refund) => (
              <li key={refund.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 py-2">
                <div className="min-w-0 space-y-0.5">
                  <p className="flex flex-wrap items-center gap-2">
                    <Money minor={refund.amount_minor} currency={taking.currency} />
                    <Badge variant={refund.state === 'done' ? 'success' : refund.state === 'pending' ? 'warning' : 'destructive'}>
                      {refund.state === 'done'
                        ? t('takings.state.refunded', 'Refunded')
                        : refund.state === 'pending'
                          ? t('takings.refundWaiting', 'Waiting for the provider')
                          : t('takings.refundNot', 'Didn’t happen')}
                    </Badge>
                  </p>
                  <p className="text-muted-foreground">
                    {[
                      refund.by ? named(refund.by) : refund.outside ? t('takings.atProvider', 'At the provider') : '',
                      dates.dateTime(refund.created_at) ?? '',
                    ]
                      .filter((s) => s !== '')
                      .join(' · ')}
                  </p>
                  {refund.reason !== '' && (
                    <p className="break-words">
                      <UserText>{refund.reason}</UserText>
                    </p>
                  )}
                </div>
                {canRefund && refund.state === 'pending' && (
                  <Button variant="outline" size="sm" onClick={() => setOpen(refund)} data-testid="taking-settle">
                    {t('takings.settle', 'Say what happened')}
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}

      <section className="space-y-2 rounded-lg border border-border p-5" data-testid="taking-events">
        <h2 className="font-semibold">{t('takings.history', 'What happened')}</h2>
        <ol className="divide-y divide-border text-sm">
          {taking.events.filter((event) => !event.type.startsWith('provider_')).map((event, n) => (
            <li key={n} className="flex min-h-10 flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2">
              <span>
                {words.event(event.type, taking.gateway)}
                {event.amount_minor !== null && (
                  <>
                    {' '}
                    <Money minor={event.amount_minor} currency={taking.currency} />
                  </>
                )}
              </span>
              <span className="text-muted-foreground">{[event.by ? named(event.by) : '', dates.dateTime(event.at) ?? ''].filter((s) => s !== '').join(' · ')}</span>
            </li>
          ))}
        </ol>
      </section>

      {open === 'capture' && (
        <CaptureDialog taking={taking} onOpenChange={() => setOpen(null)} onDone={done(cash ? t('takings.markedPaid', 'Marked as paid.') : t('takings.captured', 'The money was taken.'))} />
      )}
      {open === 'refund' && (
        <RefundDialog
          taking={taking}
          onOpenChange={() => setOpen(null)}
          onDone={(next) =>
            done(
              next.refunds[next.refunds.length - 1]?.state === 'pending'
                ? t('takings.refundAsked', 'Asked for. The provider hasn’t confirmed it yet.')
                : t('takings.refundDone', 'Refunded.')
            )(next)
          }
        />
      )}
      {open !== null && typeof open === 'object' && (
        <SettleRefundDialog taking={taking} refund={open} onOpenChange={() => setOpen(null)} onDone={done(t('takings.settled', 'Saved.'))} />
      )}
      <ConfirmAction
        open={open === 'release'}
        onOpenChange={() => setOpen(null)}
        title={t('takings.releaseTitle', 'Cancel this payment of {amount}?', { amount })}
        description={
          taking.state === 'requires_action'
            ? t('takings.releaseLink', 'The customer can no longer pay with its link.')
            : cash
              ? t('takings.releaseCash', 'Nobody collects it any more.')
              : t('takings.releaseHeld', 'The reserved money is let go, and the customer isn’t charged.')
        }
        confirmLabel={t('takings.release', 'Cancel payment')}
        cancelLabel={t('takings.keep', 'Keep it')}
        onConfirm={async () => {
          try {
            done(t('takings.released', 'Cancelled.'))(await takingsApi.release(taking.id));
          } catch (e) {
            setOpen(null);
            toast.addToast(words.errorText(e), 'error');
          }
        }}
      />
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
