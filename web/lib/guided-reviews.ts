'use client';

/** The applications that wait for the reader on the easy review pages (WHIT-1858), and the words for each. */
import { useCallback, useState } from 'react';
import { localizedText } from '@whity/ui/localized-text';
import type { IconName } from '@whity/ui/icon';
import { parseWireDate, useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import { useWithReviewersText } from '@/lib/with-reviewers';
import { useNotesCounted } from '@/lib/notes-counted';

export type GuidedReviewItem = components['schemas']['GuidedReviewItem'];

export const REVIEWS_PATH = '/admin/reviews';

export function useGuidedReviews() {
  return useFetch<GuidedReviewItem[]>(async () => {
    const { data, response } = await api.GET('/api/v1/me/reviews');
    if (!response.ok) throw new Error('reviews');
    return data?.data ?? [];
  }, []);
}

/** What waits for the reader, and everything they have or had a part in. */
export interface ReviewLists {
  waiting: GuidedReviewItem[];
  all: components['schemas']['ReviewProgressResponse']['data'];
}

export function useReviewLists() {
  return useFetch<ReviewLists>(async () => {
    const [waiting, all] = await Promise.all([api.GET('/api/v1/me/reviews'), api.GET('/api/v1/me/reviews/all')]);
    if (!waiting.response.ok || !all.response.ok) throw new Error('reviews');
    return { waiting: waiting.data?.data ?? [], all: { applications: all.data?.data?.applications ?? [], answered: all.data?.data?.answered ?? [] } };
  }, []);
}

/** One of an application's pages. */
export function reviewPage(item: Pick<GuidedReviewItem, 'subject_type' | 'subject_id'>, at: string): string {
  return `/admin/routes/${encodeURIComponent(item.subject_type)}/${item.subject_id}?at=${at}`;
}

const DAY = 86_400_000;

/** How long something has waited, or has left, in whole days. */
export function useDays() {
  const t = useTranslation('documents');
  const counted = useCounted();
  const { date } = useDateDisplay();
  const [now] = useState(() => Date.now());
  const from = (since: string) => Math.max(0, Math.floor((now - (parseWireDate(since)?.getTime() ?? now)) / DAY));
  const left = (due: string) => Math.max(0, Math.ceil(((parseWireDate(due)?.getTime() ?? now) - now) / DAY));
  const time = (n: number) =>
    n === 0
      ? t('easyReview.time.today', 'since today')
      : counted(n, {
          one: t('easyReview.time.one', 'for 1 day'),
          two: t('easyReview.time.two', 'for 2 days'),
          few: t('easyReview.time.few', 'for {n} days', { n }),
          other: t('easyReview.time.other', 'for {n} days', { n }),
        });
  return {
    /** "Waiting for you for 8 days" */
    waiting: (since: string) => t('easyReview.time.waiting', 'Waiting for you {time}', { time: time(from(since)) }),
    withYou: (since: string) => t('easyReview.time.withYou', 'With you {time}', { time: time(from(since)) }),
    with: (who: string, since: string) => t('easyReview.time.with', 'With {who} {time}', { who, time: time(from(since)) }),
    /** "2 days late" */
    late: (due: string) => {
      const n = Math.max(1, from(due));
      return counted(n, {
        one: t('easyReview.time.late.one', '1 day late'),
        two: t('easyReview.time.late.two', '2 days late'),
        few: t('easyReview.time.late.few', '{n} days late', { n }),
        other: t('easyReview.time.late.other', '{n} days late', { n }),
      });
    },
    /** "Answer by 3 Jan 2027, 7 days left" */
    answerBy: (due: string) => {
      const n = left(due);
      const day = date(due);
      const rest =
        n === 0
          ? t('easyReview.time.over', 'the day has passed')
          : counted(n, {
              one: t('easyReview.time.left.one', '1 day left'),
              two: t('easyReview.time.left.two', '2 days left'),
              few: t('easyReview.time.left.few', '{n} days left', { n }),
              other: t('easyReview.time.left.other', '{n} days left', { n }),
            });
      return day === null ? rest : t('easyReview.time.answerBy', 'Answer by {date}, {left}', { date: day, left: rest });
    },
  };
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
      if (n > 0 && items.every((item) => item.state === 'decide')) {
        return counted(n, {
          one: t('easyReview.list.decide.one', '1 application waits for your decision'),
          two: t('easyReview.list.decide.two', '2 applications wait for your decision'),
          few: t('easyReview.list.decide.few', '{n} applications wait for your decision', { n }),
          other: t('easyReview.list.decide.other', '{n} applications wait for your decision', { n }),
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

type Paper = components['schemas']['CertificatePaperState'];

/** Where an approved application's certificate stands on paper, and why it isn't signed yet (WHIT-2156). */
export function usePaperWords(): (paper: Paper) => string {
  const t = useTranslation('documents');
  return ({ printed, signed, reason, note }) => {
    if (signed) return t('easyReview.stands.signed', 'The certificate is printed and signed.');
    const state = printed ? t('easyReview.stands.printed', 'Printed, not signed yet') : t('easyReview.stands.neither', 'Not printed yet');
    const why = reason === 'printing' ? t('easyReview.stands.printing', 'printing problem') : reason === 'away' ? t('easyReview.stands.away', 'not at the office') : (note ?? '');
    return why === '' ? state : t('easyReview.stands.why', '{state}: {why}', { state, why });
  };
}

export function useReviewWords(): (item: GuidedReviewItem) => ReviewWords {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const { date } = useDateDisplay();
  const counted = useCounted();
  const days = useDays();
  const notes = useNotesCounted();
  const paperWords = usePaperWords();
  const reviewerText = useWithReviewersText();
  return (item) => {
      const from = item.from ?? t('where.somebody', 'Somebody');
      /** Who sent it on, who read it, and what became of the notes. */
      const decideLine = ({ settled, since }: GuidedReviewItem): string => {
        const on = date(since);
        const readers = settled?.readers ?? 0;
        return [
          item.from === null ? t('easyReview.state.decide', 'Waits for your decision.') : on === null ? t('easyReview.state.sentBy', 'Sent to you by {name}.', { name: from }) : t('easyReview.state.sentByOn', 'Sent to you by {name} on {date}.', { name: from, date: on }),
          readers > 0 &&
            counted(readers, {
              one: t('easyReview.state.readers.one', 'Read by 1 reviewer.'),
              two: t('easyReview.state.readers.two', 'Read by 2 reviewers.'),
              few: t('easyReview.state.readers.few', 'Read by {n} reviewers.', { n: readers }),
              other: t('easyReview.state.readers.other', 'Read by {n} reviewers.', { n: readers }),
            }),
          settled !== null && settled.notes > 0 && t('easyReview.state.settled', '{notes}, {n} settled.', { notes: notes(settled.notes), n: settled.settled }),
        ]
          .filter(Boolean)
          .join(' ');
      };
      const title = item.headline ?? localizedText(item.form, language, 'en', t('subject.untitled', 'Request'));
      const read = t('easyReview.open.read', 'Read it');
      switch (item.state) {
        case 'give_opinion': {
          return { title, icon: 'comment', line: t('easyReview.state.giveOpinion', '{name} asks for your opinion', { name: from }), button: read };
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
            button: item.answers === null || item.answers.notes === 0 ? read : t('easyReview.open.notes', 'See the {notes}', { notes: notes(item.answers.notes) }),
          };
        }
        case 'changed':
          return { title, icon: 'edit', line: t('easyReview.state.changed', 'The changes that were asked for arrived'), button: t('easyReview.open.changes', 'See what changed') };
        case 'certificate':
          return { title, icon: 'print', line: item.paper?.signed || item.paper?.reason ? paperWords(item.paper) : t('easyReview.state.certificate', 'Approved. Print the certificate and sign it'), button: t('easyReview.open.certificate', 'Go to the certificate') };
        case 'decide':
          return { title, icon: 'flag', line: decideLine(item), button: t('easyReview.open.open', 'Open it') };
        case 'late':
          return { title, icon: 'clock', line: item.with_reviewers ? `${t('easyReview.state.late', 'A reviewer is late.')} ${reviewerText(item.with_reviewers)}` : t('easyReview.state.late', 'A reviewer is late.'), button: t('easyReview.open.open', 'Open it') };
        case 'asked': {
          const n = item.opinions.waiting;
          return {
            title,
            icon: 'clock',
            line: item.with_reviewers ? reviewerText(item.with_reviewers) : counted(n, {
              one: t('easyReview.state.asked.one', 'You asked for 1 opinion. No answer yet'),
              two: t('easyReview.state.asked.two', 'You asked for 2 opinions. No answer yet'),
              few: t('easyReview.state.asked.few', 'Waiting for {n} opinions', { n }),
              other: t('easyReview.state.asked.other', 'Waiting for {n} opinions', { n }),
            }),
            button: t('easyReview.open.open', 'Open it'),
          };
        }
        default:
          return { title, icon: 'form', line: days.waiting(item.since), button: read };
    }
  };
}
