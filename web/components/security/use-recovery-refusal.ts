/**
 * Why a two-step or password reset could not be approved, in the reader's
 * language (#3480). It says no more than the server's own sentence does: that a
 * request is gone never tells whether there was one, or for whom.
 */
import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

export function useRecoveryRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const words = {
        not_allowed: t('recovery.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        own_request: t('recovery.refused.ownRequest', 'You can’t approve a reset of your own account. Another administrator has to.'),
        same_admin: t('recovery.refused.sameAdmin', 'You gave the first approval. A different administrator gives the second.'),
        request_gone: t('recovery.refused.requestGone', 'This request is no longer waiting. Load the page again.'),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}
