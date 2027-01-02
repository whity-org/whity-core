'use client';

/** Who an application waits for, and until when (WHIT-2355): the same words in the Inbox and on the review pages. */
import { useCallback } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';

export type WithReviewers = NonNullable<components['schemas']['GuidedReviewItem']['with_reviewers']>;

/** From an Inbox item's `meta`, which says nothing about its shape. */
export function withReviewers(value: unknown): WithReviewers | null {
  if (typeof value !== 'object' || value === null) return null;
  const { people, answered, due_at: due } = value as Record<string, unknown>;
  if (!Array.isArray(people) || typeof due !== 'string') return null;
  return { people: people.filter((one): one is string => typeof one === 'string'), answered: typeof answered === 'number' ? answered : 0, due_at: due };
}

/** "With Omar Sami, due 5 Jan 2027. 1 of 2 answered" */
export function useWithReviewersText(): (waited: WithReviewers) => string {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  return useCallback(
    ({ people, answered, due_at }) => {
      const who = people.length === 0 ? t('withReviewer.somebody', 'a reviewer') : people.join(comma);
      const day = date(due_at);
      const line = day === null ? t('withReviewer.with', 'With {who}', { who }) : t('withReviewer.withDue', 'With {who}, due {date}', { who, date: day });
      return answered === 0 ? line : `${line}. ${t('withReviewer.answered', '{n} of {total} answered', { n: answered, total: answered + Math.max(1, people.length) })}`;
    },
    [t, date, comma]
  );
}
