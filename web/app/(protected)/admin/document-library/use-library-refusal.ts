'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why the document library refused something, in the reader’s language (#3480). */
export function useLibraryRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('documents');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const words = {
        collection_name_taken: t('organizer.refused.nameTaken', 'You already have a collection with that name.'),
        collection_built_in: t('organizer.refused.builtIn', 'This collection is built in. It can’t be renamed or deleted.'),
        collection_gone: t('organizer.refused.collectionGone', 'This collection no longer exists.'),
        document_gone: t('organizer.refused.documentGone', 'This document can’t be found, or you can no longer open it.'),
        name_missing: t('organizer.refused.nameMissing', 'Write a name first.'),
        name_too_long: t('organizer.refused.nameTooLong', 'That name is too long. Use a shorter one.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
