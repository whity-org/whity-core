'use client';

import { useTranslation } from '@whity/features/i18n';
import { useCounted } from '@/lib/easy-words';

/** "3 notes", in the words the number takes. */
export function useNotesCounted(): (n: number) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  return (n) =>
    counted(n, {
      one: t('easyReview.notes.one', '1 note'),
      two: t('easyReview.notes.two', '2 notes'),
      few: t('easyReview.notes.few', '{n} notes', { n }),
      other: t('easyReview.notes.other', '{n} notes', { n }),
    });
}
