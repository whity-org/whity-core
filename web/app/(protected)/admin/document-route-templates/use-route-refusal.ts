'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a route could not be made, renamed or deleted, in the reader’s language (#3480). */
export function useRouteRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const words = {
        route_name_taken: t('routeTemplates.refused.nameTaken', 'There is already a route with that name.'),
        route_in_use: t('routeTemplates.refused.inUse', 'This route is chosen for approvals in the settings. Choose another one there first, then delete it.'),
        route_gone: t('routeTemplates.refused.gone', 'This route no longer exists.'),
        name_missing: t('routeTemplates.refused.nameMissing', 'Write a name first.'),
        name_too_long: t('routeTemplates.refused.nameTooLong', 'That name is too long. Use a shorter one.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
