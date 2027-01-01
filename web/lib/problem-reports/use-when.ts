'use client';

import { useCallback } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

const DAY_MS = 86_400_000;

/**
 * When something happened, the way people say it: "today, 11:02",
 * "yesterday, 09:15", otherwise the date and time. `short` is for a list:
 * the time alone today, and the day alone before. Null when the workspace
 * keeps dates off its screens.
 */
export function useWhen(): (at: string, short?: boolean) => string | null {
  const t = useTranslation('common');
  const { date, dateTime, time } = useDateDisplay();

  return useCallback(
    (at, short = false) => {
      const day = date(at);
      const clock = time(at);
      if (day === null || clock === null) return null;
      const now = Date.now();
      if (day === date(new Date(now).toISOString())) return short ? clock : t('problemReport.when.today', 'today, {time}', { time: clock });
      if (day === date(new Date(now - DAY_MS).toISOString())) {
        return short ? t('problemReport.when.yesterdayAlone', 'Yesterday') : t('problemReport.when.yesterday', 'yesterday, {time}', { time: clock });
      }
      return short ? day : dateTime(at);
    },
    [date, dateTime, time, t]
  );
}
