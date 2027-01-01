'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a problem report, an answer or a picture was refused, in the reader's language (WHIT-2180). */
export function useReportRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('common');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status = 0) => {
      const details = (answer as { details?: { max?: unknown; max_mb?: unknown } } | null | undefined)?.details ?? {};
      const unread = t('problemReport.refused.pictureUnreadable', 'The picture could not be read. Try another one.');
      const words = {
        words_too_long: t('problemReport.refused.tooLong', 'That is too long. The most is {max} characters.', { max: String(details.max ?? '') }),
        words_not_text: t('problemReport.refused.notText', 'Write it as plain text.'),
        words_empty: t('problemReport.refused.empty', 'Write something first.'),
        picture_too_large: t('problemReport.refused.pictureTooLarge', 'The picture is too large. It can be up to {max} MB.', { max: String(details.max_mb ?? '') }),
        picture_wrong_type: t('problemReport.refused.pictureType', 'The picture must be a PNG or a JPG.'),
        picture_too_many_pixels: t('problemReport.refused.picturePixels', 'The picture is too big to read. Make it smaller, or send the report without it.'),
        picture_unreadable: unread,
        picture_unavailable: t('problemReport.refused.pictureUnavailable', 'Pictures can’t be taken in right now. Send the report without one.'),
        picture_choice_missing: t('problemReport.refused.pictureChoice', 'Choose whether the picture goes along.'),
        status_unknown: t('problemReport.refused.status', 'Choose New, Being looked at or Closed.'),
        no_way_to_answer: t('problemReport.refused.noWay', 'This person left no email, so nobody can answer them.'),
        no_workspace: t('problemReport.refused.noWorkspace', 'This page belongs to no workspace, so a report from it can’t be sent.'),
        email_invalid: t('problemReport.refused.email', 'This email address does not look right.'),
        bot_check_needed: t('problemReport.refused.botNeeded', 'Show that you are a person first, then send it.'),
        bot_check_failed: t('problemReport.refused.botFailed', 'That check didn’t work. Do it again, then send the report.'),
        bot_check_unavailable: t('problemReport.refused.botUnavailable', 'We can’t check right now that you are a person. Try again in a few minutes.'),
        people_only: t('problemReport.refused.peopleOnly', 'Only people can send and read problem reports.'),
        not_allowed: t('problemReport.refused.notAllowed', 'Your role doesn’t include this. Ask an owner of this workspace.'),
      };
      if (status === 429) return t('problemReport.refused.tooMany', 'Too many reports in a short time. Wait a while, then try again.');
      // Refused in the page itself: there is no server's sentence, so the words are ours in English too.
      const said = typeof (answer as { error?: unknown } | null | undefined)?.error === 'string';
      return refusedText(answer, said || language !== 'en' ? language : null, words, fallback, status);
    },
    [language, t]
  );
}
