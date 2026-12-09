/**
 * The words staff and customers both read about referrals (WHIT-1551): what a
 * perk gives, why a code was refused, and where a referral is. Every call is a
 * literal `t()` so `i18n:extract` can read it.
 */

import { useTranslation } from '@whity/features/i18n';
import { moneyText } from '@whity/ui/money/currency';
import { useCount } from '@/components/loyalty/words';
import type { ReferralPerk, ReferralStatus } from '@/lib/loyalty/referrals';

/** "3 stamps", "10% off", "USD 5.00 off", or null for nothing. */
export function usePerkText(): (perk: ReferralPerk | null | undefined, currency: string, rewardName?: string | null) => string | null {
  const t = useTranslation('common');
  const count = useCount();
  return (perk, currency, rewardName) => {
    if (!perk) return null;
    switch (perk.kind) {
      case 'stamps':
        return count('stamps', perk.value ?? 0);
      case 'points':
        return count('points', perk.value ?? 0);
      case 'loyalty_reward':
        return rewardName ? t('referral.perk.reward', 'A reward: {reward}', { reward: rewardName }) : t('referral.perk.rewardAny', 'A reward');
      case 'discount':
        if (perk.percent_bp) return t('referral.perk.percent', '{percent}% off', { percent: String(perk.percent_bp / 100) });
        if (perk.amount_minor) return t('referral.perk.amount', '{amount} off', { amount: moneyText(perk.amount_minor, currency) });
        return null;
      default:
        return null;
    }
  };
}

/** Why a code or a referral was refused, in plain words. */
export function useReferralReason(): (reason: string | null | undefined) => string {
  const t = useTranslation('common');
  return (reason) => {
    switch (reason) {
      case 'off':
        return t('referral.reason.off', 'Referrals are switched off.');
      case 'bad_code':
        return t('referral.reason.badCode', 'That code doesn’t work. Check it with the customer who gave it.');
      case 'self':
        return t('referral.reason.self', 'That is their own code.');
      case 'staff':
        return t('referral.reason.staff', 'Codes from people who work here don’t count.');
      case 'phone_taken':
        return t('referral.reason.phoneTaken', 'Another customer already has this mobile number.');
      case 'already_customer':
        return t('referral.reason.alreadyCustomer', 'They have bought here before, so they aren’t a new friend.');
      case 'already_referred':
        return t('referral.reason.alreadyReferred', 'Someone else already invited them.');
      case 'too_late':
        return t('referral.reason.tooLate', 'They bought after the days allowed.');
      case 'monthly_cap':
        return t('referral.reason.monthlyCap', 'The customer who invited them reached this month’s most.');
      case 'declined':
        return t('referral.reason.declined', 'Someone here refused it.');
      case 'no_sign_in':
        return t('referral.reason.noSignIn', 'No coupon: they don’t have a sign-in to hold one.');
      case 'not_live':
        return t('referral.reason.notLive', 'Nothing added: the loyalty programme isn’t live.');
      default:
        return t('referral.reason.other', 'Not counted.');
    }
  };
}

/** Where a referral is. */
export function useReferralStatus(): (status: ReferralStatus, waiting: boolean) => string {
  const t = useTranslation('common');
  return (status, waiting) => {
    if (status === 'qualified') return waiting ? t('referral.status.waiting', 'Waiting for you') : t('referral.status.qualified', 'Bought');
    switch (status) {
      case 'joined':
        return t('referral.status.joined', 'Joined');
      case 'rewarded':
        return t('referral.status.rewarded', 'Perks given');
      case 'rejected':
        return t('referral.status.rejected', 'Refused');
      case 'reversed':
        return t('referral.status.reversed', 'Taken back');
      default:
        return status;
    }
  };
}
