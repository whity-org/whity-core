'use client';

import { useCallback } from 'react';
import { writeTo } from '@/lib/external-navigate';
import type { PlanNotHere } from '@/lib/signup-plan';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';

/**
 * Says, once, that the plan picked on the website can't be bought here
 * (WHIT-1983). It stays longer than most: it answers a button they pressed, and
 * the page they land on doesn't mention it. Not for good, because on a phone it
 * covers the bar at the bottom.
 */
const STAYS_MS = 20_000;

export function useSignupPlanNotice(): (notHere: PlanNotHere) => void {
  const t = useTranslation('auth');
  const { addToast } = useToast();

  return useCallback(
    ({ plan: picked, current: on, contact }) => {
      const named = (key: string, otherwise: string): string => {
        switch (key) {
          case 'free':
            return t('register.plan.name.free', 'Free');
          case 'team':
            return t('register.plan.name.team', 'Team');
          case 'business':
            return t('register.plan.name.business', 'Business');
          case 'enterprise':
            return t('register.plan.name.enterprise', 'Enterprise');
          default:
            return otherwise;
        }
      };
      const plan = named(picked, picked);
      const said =
        on === null
          ? t('register.plan.notHere', 'You picked {plan}. It can’t be bought here yet.', { plan })
          : t('register.plan.notHereOn', 'You picked {plan}. It can’t be bought here yet. You are on {current}.', {
              plan,
              current: named(on.key, on.name),
            });
      addToast(
        said,
        'info',
        STAYS_MS,
        contact === null
          ? undefined
          : { label: t('register.plan.contact', 'Contact us'), onClick: () => writeTo(contact) }
      );
    },
    [t, addToast]
  );
}
