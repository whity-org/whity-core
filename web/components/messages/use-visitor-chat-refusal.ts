'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a message to a business wasn't sent, in the language of whoever wrote it (#3480). */
export function useVisitorChatRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('common');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const words = {
        bot_check: t('chat.refused.botCheck', 'Please complete the check, then send your message again.'),
        email_wrong: t('chat.refused.emailWrong', 'This email address doesn’t look right. Check it, or leave it empty.'),
        message_empty: t('chat.refused.messageEmpty', 'Write a message first.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
