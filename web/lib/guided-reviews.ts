'use client';

/** The applications that wait for the reader on the easy review pages (WHIT-1858), and the words for each. */
import { useCallback } from 'react';
import { localizedText } from '@whity/ui/localized-text';
import type { IconName } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';

export type GuidedReviewItem = components['schemas']['GuidedReviewItem'];

export const REVIEWS_PATH = '/admin/reviews';

/** Not asked at all while `wanted` is false, such as when nothing waits for them. */
export function useGuidedReviews(wanted = true) {
  return useFetch<GuidedReviewItem[]>(async () => {
    if (!wanted) return [];
    const { data, response } = await api.GET('/api/v1/me/reviews');
    if (!response.ok) throw new Error('reviews');
    return data?.data ?? [];
  }, [wanted]);
}

export function reviewHref(item: GuidedReviewItem): string {
  return `/admin/routes/${encodeURIComponent(item.subject_type)}/${item.subject_id}${item.state === 'opinions' ? '?at=opinions' : item.state === 'certificate' ? '?at=paper' : ''}`;
}

/** "3 applications wait for you", in the words the number takes; "for your opinion" when that is all they are. */
export function useReviewsTitle(): (items: GuidedReviewItem[]) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  return useCallback(
    (items) => {
      const n = items.length;
      if (n > 0 && items.every((item) => item.state === 'give_opinion')) {
        return counted(n, {
          one: t('easyReview.list.opinion.one', '1 application waits for your opinion'),
          two: t('easyReview.list.opinion.two', '2 applications wait for your opinion'),
          few: t('easyReview.list.opinion.few', '{n} applications wait for your opinion', { n }),
          other: t('easyReview.list.opinion.other', '{n} applications wait for your opinion', { n }),
        });
      }
      return counted(n, {
        one: t('easyReview.list.one', '1 application waits for you'),
        two: t('easyReview.list.two', '2 applications wait for you'),
        few: t('easyReview.list.few', '{n} applications wait for you', { n }),
        other: t('easyReview.list.other', '{n} applications wait for you', { n }),
      });
    },
    [t, counted],
  );
}

export interface ReviewWords {
  title: string;
  /** What is next with it. */
  line: string;
  button: string;
  icon: IconName;
}

export function useReviewWords(): (item: GuidedReviewItem) => ReviewWords {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const { date } = useDateDisplay();
  const counted = useCounted();
  return useCallback(
    (item) => {
      const title = item.headline ?? localizedText(item.form, language, 'en', t('subject.untitled', 'Request'));
      const read = t('easyReview.open.read', 'Read it');
      const from = item.from ?? t('where.somebody', 'Somebody');
      switch (item.state) {
        case 'give_opinion': {
          const due = date(item.due_at ?? null);
          return {
            title,
            icon: 'comment',
            line: due === null ? t('easyReview.state.giveOpinion', '{name} asks for your opinion', { name: from }) : t('easyReview.state.giveOpinionBy', '{name} asks for your opinion by {date}', { name: from, date: due }),
            button: read,
          };
        }
        case 'returned':
          return { title, icon: 'undo', line: t('easyReview.state.returned', 'Returned to you by {name} with a question', { name: from }), button: t('easyReview.open.question', 'See the question') };
        case 'opinions': {
          const n = item.opinions.undecided;
          return {
            title,
            icon: 'comment',
            line: counted(n, {
              one: t('easyReview.state.opinions.one', '1 opinion arrived'),
              two: t('easyReview.state.opinions.two', '2 opinions arrived'),
              few: t('easyReview.state.opinions.few', '{n} opinions arrived', { n }),
              other: t('easyReview.state.opinions.other', '{n} opinions arrived', { n }),
            }),
            button: t('easyReview.open.opinions', 'Read the opinions'),
          };
        }
        case 'changed':
          return { title, icon: 'edit', line: t('easyReview.state.changed', 'The changes that were asked for arrived'), button: t('easyReview.open.changes', 'See what changed') };
        case 'certificate':
          return { title, icon: 'print', line: t('easyReview.state.certificate', 'Approved. Print the certificate and sign it'), button: t('easyReview.open.certificate', 'Go to the certificate') };
        case 'decide':
          return { title, icon: 'flag', line: t('easyReview.state.decide', 'Waits for your decision'), button: read };
        case 'asked': {
          const n = item.opinions.waiting;
          return {
            title,
            icon: 'clock',
            line: counted(n, {
              one: t('easyReview.state.asked.one', 'You asked for 1 opinion. No answer yet'),
              two: t('easyReview.state.asked.two', 'You asked for 2 opinions. No answer yet'),
              few: t('easyReview.state.asked.few', 'Waiting for {n} opinions', { n }),
              other: t('easyReview.state.asked.other', 'Waiting for {n} opinions', { n }),
            }),
            button: t('easyReview.open.open', 'Open it'),
          };
        }
        default:
          return { title, icon: 'form', line: t('easyReview.state.new', 'New'), button: read };
      }
    },
    [t, language, counted, date],
  );
}
