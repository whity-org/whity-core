'use client';

import { useCallback } from 'react';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { parseWireDate, useDateDisplay } from '@whity/features/datetime';

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/**
 * When something came, the way a person says it: minutes, then hours today,
 * then "Yesterday", then the date. Null when the workspace hides dates.
 */
export function useWhen(): (value: string) => string | null {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const arabic = useFormattingLocale() === 'ar';
  return useCallback(
    (value) => {
      const day = dates.date(value);
      const at = parseWireDate(value)?.getTime();
      if (day === null || at === undefined) return null;
      const now = Date.now();
      const age = Math.max(0, now - at);
      // Arabic counts one, two, a few and many apart; the browser knows how.
      // @date-display-ignore: a duration in words, never a date; hidden dates already returned null above
      const inArabic = arabic ? new Intl.RelativeTimeFormat('ar-u-nu-latn') : null;
      if (age < MINUTE) return t('when.now', 'Just now');
      if (age < HOUR) return inArabic?.format(-Math.floor(age / MINUTE), 'minute') ?? t('dashboard.ago.minutes', '{n} min ago', { n: Math.floor(age / MINUTE) });
      if (day === dates.date(new Date(now).toISOString())) {
        return inArabic?.format(-Math.floor(age / HOUR), 'hour') ?? t('dashboard.ago.hours', '{n} h ago', { n: Math.floor(age / HOUR) });
      }
      if (day === dates.date(new Date(now - DAY).toISOString())) return t('when.yesterday', 'Yesterday');
      return day;
    },
    [t, dates, arabic]
  );
}
