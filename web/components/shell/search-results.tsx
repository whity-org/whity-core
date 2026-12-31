'use client';

/**
 * What a search found, for ⌘K (WHIT-2300): the best first whatever its kind,
 * the words that matched marked, why it was found in plain words, and buttons
 * that narrow it down by kind and time.
 */

import { Fragment, useCallback, type ReactNode } from 'react';
import type { components } from '@whity/api-client';
import { cn } from '@whity/ui/utils';
import { useCurrentLanguage, useTranslation } from '@whity/features/i18n';
import { fold } from '@/lib/commands/parse';

type SearchGroup = components['schemas']['SearchGroup'];
export type SearchHit = components['schemas']['SearchHit'];
export type SearchTime = NonNullable<components['schemas']['SearchResponse']['times']>[number];

export interface SearchAnswer {
  data: SearchGroup[];
  /** The times that would leave some of these. */
  times: SearchTime[];
  /** There was no time to look everywhere. */
  incomplete?: boolean;
}

export interface Narrowed {
  type: string | null;
  time: SearchTime | null;
}

export const WIDE: Narrowed = { type: null, time: null };

/** Every hit with its kind's label, the best first. */
export function bestFirst(groups: SearchGroup[]): { hit: SearchHit; label: SearchGroup['label'] }[] {
  return groups
    .flatMap((group) => group.results.map((hit) => ({ hit, label: group.label })))
    .sort((a, b) => (a.hit.rank ?? 0) - (b.hit.rank ?? 0));
}

/**
 * A stretch without Arabic or Hebrew that may hold an amount, a phone number,
 * a date or a document number: $522.00, JOD 312.000, 079 100 0142, INV-2026-0114.
 */
const LEFT_TO_RIGHT =
  /((?:[+\-\u2212]|\p{Sc}|\((?=\d+\)))*[\p{Script=Latin}\d](?:[^\n·\u0590-\u08FF\u2066-\u2069\uFB1D-\uFDFF\uFE70-\uFEFF]*[\p{Script=Latin}\d%\p{Sc}])?)/u;

/**
 * A text of a record with the words that matched underlined. Whatever has
 * digits reads from left to right, also between Arabic words (CU.1: $522.00 in
 * both languages).
 */
export function Marked({ text, words = [] }: { text: string; words?: readonly string[] }): ReactNode {
  return text.split(LEFT_TO_RIGHT).map((part, i) =>
    /[0-9]/.test(part) ? (
      <bdi key={i} dir="ltr">
        {underlined(part, words)}
      </bdi>
    ) : (
      <Fragment key={i}>{underlined(part, words)}</Fragment>
    )
  );
}

/** The words come folded, as the server compares them. */
function underlined(text: string, words: readonly string[]): ReactNode {
  if (words.length === 0) return text;
  return text.split(/([^\p{L}\p{M}\p{N}]+)/u).map((part, i) =>
    words.includes(fold(part)) ? (
      <mark key={i} className="bg-transparent text-inherit underline decoration-primary decoration-2 underline-offset-[3px]">
        {part}
      </mark>
    ) : (
      part
    )
  );
}

/** Why a record was found, as one line; nothing when it is plain to see. */
export function useWhyFound(): (why: SearchHit['why'] | undefined) => string | undefined {
  const t = useTranslation('common');
  const { currentLanguage } = useCurrentLanguage();
  return useCallback(
    (why) => {
      if (why === undefined || why.length === 0) return undefined;
      const reasons = why.slice(0, 3).map(({ reason, word }) => {
        // Set apart, so a word of the other language keeps its place in the line.
        const named = { word: `\u2068${word}\u2069` };
        switch (reason) {
          case 'close':
            return t('palette.why.close', 'close to “{word}”', named);
          case 'means':
            return t('palette.why.means', '“{word}” means the same', named);
          case 'inside':
            return t('palette.why.inside', '“{word}” is inside it', named);
          default:
            return t('palette.why.fits', 'fits “{word}”', named);
        }
      });
      return t('palette.why', 'Why: {reasons}', { reasons: reasons.join(currentLanguage === 'ar' ? '، ' : ', ') });
    },
    [t, currentLanguage]
  );
}

/** Whether there is anything to choose: two kinds, or a time that leaves some out. */
export const hasNarrowing = (answer: SearchAnswer): boolean => answer.data.length > 1 || answer.times.length > 0;

export function SearchNarrow({
  answer,
  most,
  value,
  onValueChange,
  arabic,
}: {
  answer: SearchAnswer;
  /** How many of a kind were asked for: with that many there may be more, so no number is said. */
  most: number;
  value: Narrowed;
  onValueChange: (next: Narrowed) => void;
  arabic: boolean;
}) {
  const t = useTranslation('common');
  const times: Record<SearchTime, string> = {
    this_week: t('palette.time.thisWeek', 'This week'),
    this_month: t('palette.time.thisMonth', 'This month'),
    last_month: t('palette.time.lastMonth', 'Last month'),
    this_year: t('palette.time.thisYear', 'This year'),
  };
  const button = (key: string, label: string, pressed: boolean, next: Narrowed) => (
    <button
      key={key}
      type="button"
      aria-pressed={pressed}
      // The field keeps its focus, so a phone's keyboard stays open.
      onMouseDown={(event) => event.preventDefault()}
      onClick={() => onValueChange(next)}
      className={cn(
        'min-h-11 shrink-0 rounded-control border px-3 text-sm whitespace-nowrap outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:min-h-9',
        pressed ? 'border-primary bg-primary-tint font-semibold text-primary-tint-foreground' : 'border-input bg-card text-foreground'
      )}
    >
      {t('palette.only', 'Only: {what}', { what: label })}
    </button>
  );
  return (
    <div role="group" aria-label={t('palette.narrow', 'Narrow it down')} data-testid="search-narrow" className="flex gap-2 overflow-x-auto overscroll-x-contain [scrollbar-width:none] sm:flex-wrap">
      {answer.data.length > 1 &&
        answer.data.map(({ type, label, results }) => {
          const pressed = value.type === type;
          const name = arabic ? label.ar : label.en;
          return button(type, results.length < most ? `${name} ${results.length}` : name, pressed, { ...value, type: pressed ? null : type });
        })}
      {answer.times.map((time) => {
        const pressed = value.time === time;
        return button(time, times[time], pressed, { ...value, time: pressed ? null : time });
      })}
    </div>
  );
}
