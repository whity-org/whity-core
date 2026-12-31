'use client';

/**
 * What a payment a customer makes is called on screen (WHIT-1518): its state
 * as a badge, what happened to it, why someone has to look at it, and why
 * something was refused. Plain words; "authorised" and "void" stay in the code.
 */

import { useCallback } from 'react';
import { Badge } from '@whity/ui/badge';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { TakingRequestError, type Taking, type TakingState } from '@/lib/payments/api';

export const CASH = 'cash';

type Words = Pick<Taking, 'state' | 'gateway' | 'problem'>;

export function useTakingWords() {
  const t = useTranslation('admin');
  const language = useLanguageCode() ?? 'en';

  const state = useCallback(
    (value: TakingState, gateway: string): string => {
      switch (value) {
        case 'created':
          return t('takings.state.created', 'Starting');
        case 'requires_action':
          return t('takings.state.waiting', 'Waiting for the customer');
        case 'authorised':
          return gateway === CASH ? t('takings.state.toCollect', 'Cash to collect') : t('takings.state.reserved', 'Reserved');
        case 'captured':
          return t('takings.state.paid', 'Paid');
        case 'partly_refunded':
          return t('takings.state.partlyRefunded', 'Partly refunded');
        case 'refunded':
          return t('takings.state.refunded', 'Refunded');
        case 'voided':
          return t('takings.state.cancelled', 'Cancelled');
        case 'failed':
          return t('takings.state.failed', 'Not paid');
        default:
          return t('takings.state.expired', 'Ran out of time');
      }
    },
    [t]
  );

  const problem = (why: NonNullable<Taking['problem']>): { title: string; body: string } =>
    ({
      amount: {
        title: t('takings.problem.amount', 'The customer paid a different amount'),
        body: t('takings.problem.amountBody', 'It was not counted toward what it is for. Refund it, or agree on something else with them.'),
      },
      currency: {
        title: t('takings.problem.currency', 'The customer paid in another currency'),
        body: t('takings.problem.amountBody', 'It was not counted toward what it is for. Refund it, or agree on something else with them.'),
      },
      late: {
        title: t('takings.problem.late', 'It was paid too late to be used'),
        body: t('takings.problem.lateBody', 'What it was for had ended already. Refund it, or agree on something else with them.'),
      },
      hold: {
        title: t('takings.problem.hold', 'The reserved money was let go'),
        body: t('takings.problem.holdBody', 'The provider let it go before it was taken. Ask the customer to pay again if they still owe it.'),
      },
      refund: {
        title: t('takings.problem.refund', 'A refund needs you to look at it'),
        body: t('takings.problem.refundBody', 'Compare the refunds here with your provider’s.'),
      },
    })[why];

  const event = (type: string, gateway: string): string => {
    switch (type) {
      case 'created':
        return t('takings.event.created', 'Asked for');
      case 'requires_action':
        return t('takings.event.waiting', 'Sent to the customer to pay');
      case 'authorised':
        return gateway === CASH ? t('takings.event.toCollect', 'To be paid in cash') : t('takings.event.reserved', 'Money reserved');
      case 'captured':
        return t('takings.event.paid', 'Paid');
      case 'voided':
        return t('takings.event.cancelled', 'Cancelled; nothing was taken');
      case 'failed':
        return t('takings.event.failed', 'The payment didn’t go through');
      case 'expired':
        return t('takings.event.expired', 'Not paid in time');
      case 'dealt_with':
        return t('takings.event.dealtWith', 'Marked as dealt with');
      case 'refund_done':
      case 'partly_refunded':
      case 'refunded':
        return t('takings.event.refunded', 'Refunded');
      case 'refund_pending':
        return t('takings.event.refundPending', 'Refund asked for');
      case 'refund_failed':
        return t('takings.event.refundFailed', 'The refund didn’t happen');
      default:
        return t('takings.event.provider', 'The provider sent news');
    }
  };

  /** Why it was refused, in the reader's language when the server gave a code. */
  const errorText = (error: unknown): string => {
    const fallback = t('takings.error.other', 'It didn’t work. Reload the page to see where the payment is, then try again.');
    if (!(error instanceof TakingRequestError)) return fallback;
    const known: Record<string, string> = {
      no_gateway: t('takings.error.noGateway', 'The plugin this was paid with isn’t installed any more. Do it at the provider.'),
      not_started: t('takings.error.notStarted', 'The payment couldn’t be started. Try again, or check this way of paying in Money settings.'),
      not_reached: t('takings.error.notReached', 'The provider didn’t answer. Try again in a moment.'),
      gateway_failed: t('takings.error.gatewayFailed', 'The provider didn’t do it. Try again in a moment, or look at the payment there.'),
      not_ready: t('takings.error.notReady', 'Set it up in its plugin first.'),
      nothing_left: t('takings.error.nothingLeft', 'All of it was refunded already.'),
      refund_outside: t('takings.error.refundOutside', 'This provider can’t refund from {product}. Refund it there, then record it here.'),
      refund_failed: t('takings.error.refundFailed', 'The provider refused the refund, so nothing was refunded. Try again, or refund it there and record it here.'),
      refund_unknown: t('takings.error.refundUnknown', 'It is too long ago to ask the provider again. Look there, then say here whether it happened.'),
    };
    if (error.code !== null && Object.hasOwn(known, error.code)) return known[error.code];
    const named = (key: string) => String(error.about[key] ?? '');
    const reasons: Record<string, string> = {
      way_off: t('takings.refused.wayOff', 'This way of paying is off, or isn’t set up yet. Choose another one.'),
      cannot_reserve: t('takings.refused.cannotReserve', 'This way of paying can’t reserve money and take it later.'),
      amount_not_taken: t('takings.refused.amountNotTaken', 'This way of paying doesn’t take this amount in {currency}.', { currency: named('currency') }),
      take_range: t('takings.refused.takeRange', 'Take more than 0, and no more than was reserved.'),
      take_all: t('takings.refused.takeAll', 'This way of paying takes all of what was reserved, or none of it.'),
      refund_range: t('takings.refused.refundRange', 'You can refund at most {amount}.', { amount: named('amount') }),
      refund_all: t('takings.refused.refundAll', 'This provider refunds all of it or nothing.'),
      way_missing: t('takings.refused.wayMissing', 'Choose how the customer pays.'),
      amount_missing: t('takings.refused.amountMissing', 'Enter an amount above 0.'),
      currency_missing: t('takings.refused.currencyMissing', 'Choose the currency.'),
      contact_gone: t('takings.refused.contactGone', 'This contact isn’t in your workspace any more.'),
      deposits_need: t('takings.refused.depositsNeed', 'Turn it on first. Deposits also need a page where the customer can pay on the spot.'),
      made_by_whity: t('takings.refused.madeByWhity', '{product} makes the payments for this itself.'),
    };
    const why = error.about.why;
    if (typeof why === 'string' && Object.hasOwn(reasons, why)) return reasons[why];
    return [409, 422].includes(error.status) && error.message !== '' ? error.message : fallback;
  };

  return {
    state,
    problem,
    event,
    errorText,
    gateway: (label: { en: string; ar: string }): string => (language.startsWith('ar') ? label.ar : label.en),
    about: (taking: Pick<Taking, 'subject_type' | 'description'>): string =>
      taking.subject_type === 'booking' ? t('takings.bookingDeposit', 'Booking deposit') : taking.description,
  };
}

/** A payment's badge; one someone has to look at says that first. */
export function TakingStatus({ taking }: { taking: Words }) {
  const t = useTranslation('admin');
  const words = useTakingWords();
  const variant =
    taking.state === 'captured'
      ? 'success'
      : taking.state === 'authorised'
        ? 'info'
        : taking.state === 'failed'
          ? 'destructive'
          : 'outline';
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      {taking.problem !== null && <Badge variant="warning">{t('takings.needsYou', 'Needs you')}</Badge>}
      <Badge variant={variant} data-testid="taking-status">
        {words.state(taking.state, taking.gateway)}
      </Badge>
    </span>
  );
}
