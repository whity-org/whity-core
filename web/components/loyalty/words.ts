/**
 * The words staff and customers both read about loyalty (WHIT-1522): counts
 * with the right plural (Arabic has five), and what an entry did.
 */

import { useTranslation } from '@whity/features/i18n';
import type { LoyaltyKind } from '@/lib/loyalty/api';

/** 1,250, in Western digits in every language. */
export function countText(n: number): string {
  return Math.abs(n).toLocaleString('en-US');
}

/** "1 stamp", "9 stamps", "1,250 points". */
export function useCount(): (kind: LoyaltyKind, n: number) => string {
  const t = useTranslation('common');
  return (kind, n) => {
    const size = Math.abs(n);
    const count = countText(n);
    const few = size % 100 >= 3 && size % 100 <= 10;
    if (kind === 'stamps') {
      if (size === 1) return t('loyalty.stamps.one', '1 stamp');
      if (size === 2) return t('loyalty.stamps.two', '2 stamps');
      if (few) return t('loyalty.stamps.few', '{count} stamps', { count });
      // Arabic: 11 to 99 one way; none and the round hundreds another.
      return size % 100 > 10 ? t('loyalty.stamps.many', '{count} stamps', { count }) : t('loyalty.stamps.other', '{count} stamps', { count });
    }
    if (size === 1) return t('loyalty.points.one', '1 point');
    if (size === 2) return t('loyalty.points.two', '2 points');
    return few ? t('loyalty.points.few', '{count} points', { count }) : t('loyalty.points.many', '{count} points', { count });
  };
}

/** What an entry did, in a few words. */
export function useEntryWords(): (entry: { kind: string; points: number }, reward: string) => string {
  const t = useTranslation('common');
  return (entry, reward) => {
    switch (entry.kind) {
      case 'earn':
        return t('loyalty.entry.earn', 'Collected');
      case 'redeem':
        return reward !== '' ? t('loyalty.entry.redeem', 'Reward: {name}', { name: reward }) : t('loyalty.entry.reward', 'Reward');
      case 'expire':
        return t('loyalty.entry.expire', 'Expired');
      case 'adjust':
        return t('loyalty.entry.adjust', 'Corrected');
      default:
        return t('loyalty.entry.reverse', 'Undone');
    }
  };
}

/** The reward someone is working towards: the cheapest they can't have yet. */
export function nextReward<T extends { cost: number }>(rewards: readonly T[], balance: number): T | null {
  return rewards.filter((r) => r.cost > balance).sort((a, b) => a.cost - b.cost)[0] ?? null;
}
