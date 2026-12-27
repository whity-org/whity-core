'use client';

/**
 * Small pieces the staff's loyalty screens share (WHIT-1522): a programme's
 * status in plain words, why something was refused in the reader's language,
 * and the links between Customers, Programmes and Reports.
 */

import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { useTranslation } from '@whity/features/i18n';
import { LoyaltyRequestError, type LoyaltyStatus } from '@/lib/loyalty/api';

export function ProgramStatus({ status }: { status: LoyaltyStatus }) {
  const t = useTranslation('admin');
  const label = {
    draft: t('loyalty.status.draft', 'Draft'),
    live: t('loyalty.status.live', 'Live'),
    paused: t('loyalty.status.paused', 'Paused'),
    ended: t('loyalty.status.ended', 'Ended'),
  }[status];
  return <Badge variant={status === 'live' ? 'success' : status === 'paused' ? 'warning' : 'outline'}>{label}</Badge>;
}

export function useLoyaltyError(): (error: unknown) => string {
  const t = useTranslation('admin');
  return (error) => {
    if (!(error instanceof LoyaltyRequestError)) return t('loyalty.error.other', 'That didn’t work. Check your connection and try again.');
    switch (error.code) {
      case 'not_enough':
        return t('loyalty.error.notEnough', 'They don’t have enough for this reward. Someone may just have given it.');
      case 'needs_check':
        return t('loyalty.error.needsCheck', 'Ask for their name first, then hand over the reward.');
      case 'not_live':
        return t('loyalty.error.notLive', 'This programme isn’t live, so nothing can be added.');
      case 'not_given':
        return t('loyalty.error.notGiven', 'This reward isn’t given any more.');
      case 'undone':
        return t('loyalty.error.undone', 'This was already undone.');
      case 'used':
        return t('loyalty.error.used', 'They used some of these already. Undo the reward first, or correct the balance.');
      case 'expired':
        return t('loyalty.error.expired', 'Some of these have expired already. Correct the balance instead.');
      case 'not_undone':
        return t('loyalty.error.notUndone', 'This can’t be undone. Correct the balance instead.');
      case 'not_yours':
        return t('loyalty.error.notYours', 'You can undo what you did in the last 24 hours. Ask someone who manages loyalty to undo this one.');
      case 'not_waiting':
        return t('loyalty.error.notWaiting', 'This referral isn’t waiting any more. Someone may just have decided it.');
      case 'archived':
        return t('loyalty.error.archived', 'This contact is archived. Bring them back first.');
      default:
        return (error.status === 422 || error.status === 409) && error.serverMessage !== null
          ? error.serverMessage
          : t('loyalty.error.other', 'That didn’t work. Check your connection and try again.');
    }
  };
}

/** Customers, Programmes, Referrals and Reports, the parts of the Loyalty tab. */
export function LoyaltyNav({ current }: { current: 'customers' | 'programs' | 'referrals' | 'reports' }) {
  const t = useTranslation('admin');
  const parts = [
    { id: 'customers', href: '/sales/loyalty', label: t('loyalty.part.customers', 'Customers') },
    { id: 'programs', href: '/sales/loyalty/programs', label: t('loyalty.part.programs', 'Programmes') },
    { id: 'referrals', href: '/sales/loyalty/referrals', label: t('loyalty.part.referrals', 'Referrals') },
    { id: 'reports', href: '/sales/loyalty/reports', label: t('loyalty.part.reports', 'Reports') },
  ];
  return (
    <nav aria-label={t('loyalty.title', 'Loyalty')} className="flex flex-wrap gap-2" data-testid="loyalty-nav">
      {parts.map((part) => (
        <Link
          key={part.id}
          href={part.href}
          aria-current={part.id === current ? 'page' : undefined}
          className={`inline-flex min-h-10 items-center rounded-md border px-4 text-sm font-medium ${
            part.id === current ? 'border-primary text-primary' : 'border-border text-muted-foreground hover:text-foreground'
          }`}
        >
          {part.label}
        </Link>
      ))}
    </nav>
  );
}
