'use client';

/**
 * Small pieces the staff's loyalty screens share (WHIT-1522): a programme's
 * status in plain words, why something was refused in the reader's language,
 * and the links between Customers, Programmes and Reports.
 */

import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { LoyaltyRequestError, type LoyaltyStatus } from '@/lib/loyalty/api';
import { refusedText } from '@/lib/refused-text';
import { ReportRequestError } from '@/lib/reports/api';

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
  const language = useLanguageCode();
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
      default: {
        const other = t('loyalty.error.other', 'That didn’t work. Check your connection and try again.');
        if (error.status !== 422 && error.status !== 409) return other;
        const count = (key: string): string => Number(error.details[key] ?? 0).toLocaleString('en-US');
        const words = {
          how_many: t('loyalty.refused.howMany', 'Say how many to add, or how much was spent.'),
          too_little: t('loyalty.refused.tooLittle', 'This is too little to earn a point.'),
          too_much: t('loyalty.refused.tooMuch', 'This earns {count}. The most added at once is {most}.', { count: count('count'), most: count('most') }),
          how_many_change: t('loyalty.refused.howManyChange', 'Say how many to add or take away.'),
          no_reason: t('loyalty.refused.noReason', 'Say why, so others understand it later.'),
          only_have: t('loyalty.refused.onlyHave', 'They only have {count}.', { count: count('count') }),
          note_long: t('loyalty.refused.noteLong', 'Keep the note to {most} characters.', { most: count('most') }),
          choose_contact_id: t('loyalty.refused.chooseContactId', 'Choose a customer.'),
          choose_program_id: t('loyalty.refused.chooseProgramId', 'Choose a programme.'),
          choose_reward_id: t('loyalty.refused.chooseRewardId', 'Choose a reward.'),
          program_kind: t('loyalty.refused.programKind', 'Choose stamps or points.'),
          kind_fixed: t('loyalty.refused.kindFixed', 'A programme can’t change between stamps and points. Make a new one.'),
          counts_no_spend: t('loyalty.refused.countsNoSpend', 'This programme doesn’t count what a customer spends. Say how many to add.'),
          currency_wrong: t('loyalty.refused.currencyWrong', 'Give the currency’s three letters, such as USD.'),
          tiers_many: t('loyalty.refused.tiersMany', 'A programme can have up to {most} levels.', { most: count('most') }),
          tier_incomplete: t('loyalty.refused.tierIncomplete', 'Each level needs a name and where it starts.'),
          tiers_same: t('loyalty.refused.tiersSame', 'Two levels can’t start at the same number.'),
          text_empty: t('loyalty.refused.textEmpty', 'Write something here first.'),
          text_long: t('loyalty.refused.textLong', 'This is too long. Use at most {most} characters.', { most: count('most') }),
          no_name: t('loyalty.refused.noName', 'Give it a name.'),
          choose_program: t('loyalty.refused.chooseProgram', 'Choose the loyalty programme the perks go to.'),
          perk_stamps: t('loyalty.refused.perkStamps', 'This programme collects stamps, so what they get must be stamps too.'),
          perk_points: t('loyalty.refused.perkPoints', 'This programme collects points, so what they get must be points too.'),
          choose_reward: t('loyalty.refused.chooseReward', 'Choose one of this programme’s rewards.'),
          no_perk: t('loyalty.refused.noPerk', 'Say what the customer or their friend gets.'),
          no_discount: t('loyalty.refused.noDiscount', 'Say how much comes off: a percentage or an amount.'),
          dates_order: t('loyalty.refused.datesOrder', 'The first day must be on or before the last day.'),
          dates_long: t('loyalty.refused.datesLong', 'Choose at most a year.'),
          most_programs: t('loyalty.refused.mostPrograms', 'You have as many programmes as a workspace can. End one you no longer use first.'),
          most_rewards: t('loyalty.refused.mostRewards', 'This programme has as many rewards as it can. Remove one first.'),
          already_seen: t('loyalty.refused.alreadySeen', 'Customers have seen this programme. Pause or end it instead.'),
          // An amount's range is in the currency's smallest unit, which nobody types.
          percent_range: t('loyalty.refused.percentRange', 'A percentage is more than 0 and up to 100.'),
          amount_range: t('loyalty.refused.amountRange', 'That amount can’t be used. Type another one.'),
          number_range: (error.field ?? '').endsWith('_minor')
            ? t('loyalty.refused.amountRange', 'That amount can’t be used. Type another one.')
            : t('loyalty.refused.numberRange', 'Type a whole number from {least} to {most}.', { least: count('least'), most: count('most') }),
        };
        return refusedText({ error: error.serverMessage, details: error.details }, language, words, other);
      }
    }
  };
}

/** Why a report’s file wasn’t made, in the reader’s language (#3480). */
export function useLoyaltyReportError(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  return (error) => {
    const refused = error instanceof ReportRequestError ? error : null;
    const words = {
      date_wrong: t('loyalty.refused.dateWrong', 'Choose the first and the last day.'),
      dates_order: t('loyalty.refused.datesOrder', 'The first day must be on or before the last day.'),
      dates_long: t('loyalty.refused.datesLong', 'Choose at most a year.'),
      render_refused: t('loyalty.refused.pdf', 'The PDF couldn’t be made from this. Choose fewer days, or save it as Excel.'),
    };
    return refusedText(
      { error: refused?.serverMessage, details: refused?.details },
      language,
      words,
      t('loyalty.report.saveFailed', 'The file wasn’t made. Try again.')
    );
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
