'use client';

import { useCallback } from 'react';
import { useLanguageCode } from '@whity/features/i18n';

/** The first words of a longer text, whole words only: cards show all they are given and never cut it. */
export function firstWords(text: string, most: number): string {
  const line = text.replace(/\s+/g, ' ').trim();
  if (line.length <= most) return line;
  const end = line.lastIndexOf(' ', most);
  return `${line.slice(0, end > 0 ? end : most)}…`;
}

/** The words for a number: English uses one and other, Arabic also two, few and many. */
export interface CountedWords {
  one: string;
  two: string;
  few: string;
  other: string;
}

/** Picks the words that go with a number in the reader's language. */
export function useCounted(): (n: number, words: CountedWords) => string {
  const language = useLanguageCode() || 'en';
  return useCallback(
    (n, words) => {
      const rule = new Intl.PluralRules(language).select(n);
      return rule === 'one' || rule === 'two' || rule === 'few' ? words[rule] : words.other;
    },
    [language],
  );
}
