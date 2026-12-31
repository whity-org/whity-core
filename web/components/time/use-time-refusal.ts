'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { TimeRequestError } from '@/lib/time/api';
import { refusedText } from '@/lib/refused-text';

/** Why time could not be logged or changed, in the reader’s language (#3480). */
export function useTimeErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (error) => {
      const failed = t('time.refused.failed', 'This did not work. Try again.');
      if (!(error instanceof TimeRequestError)) return language === 'en' && error instanceof Error ? error.message : failed;
      const fallback = language === 'en' ? error.message : failed;
      if (![403, 409, 422].includes(error.status)) return fallback;
      const value = (key: string): string => String(error.details[key] ?? '');
      const words = {
        forbidden: t('time.refused.forbidden', 'You can only see and change your own time here.'),
        locked: t('time.refused.locked', 'This time is locked, so it can’t change any more.'),
        running: t('time.refused.running', 'Stop the timer before you change this.'),
        not_running: t('time.refused.notRunning', 'No timer is running.'),
        choose_code: t('time.refused.chooseCode', 'Choose what the time was for.'),
        code_closed: t('time.refused.codeClosed', 'This code is closed and takes no new time. Choose another one.'),
        day_full: t('time.refused.dayFull', 'A day holds at most 24 hours. This day already has {hours} h and {minutes} min.', { hours: value('hours'), minutes: value('minutes') }),
        choose_contact: t('time.refused.chooseContact', 'Choose a contact in this workspace.'),
        choose_day: t('time.refused.chooseDay', 'Choose a day.'),
        day_ahead: t('time.refused.dayAhead', 'You can’t log time for a day that hasn’t come yet.'),
        timer_today: t('time.refused.timerToday', 'A timer starts today. Log earlier time by hand.'),
        minutes_range: t('time.refused.minutesRange', 'Write how long, from 1 minute to 24 hours.'),
        text_long: t('time.refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
      };
      return refusedText({ error: error.serverMessage, details: error.details }, language, words, fallback);
    },
    [language, t]
  );
}
