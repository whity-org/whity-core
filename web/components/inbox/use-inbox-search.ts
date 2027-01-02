'use client';

/**
 * The words of the Inbox's rows, and the ones the shell's search field keeps
 * (WHIT-1816, docs/design/54-phone-search.md). The rows are worded in the
 * browser, so the search runs here too, over the whole list: while somebody
 * searches, the parts not loaded yet are read.
 */

import { useCallback, useEffect, useMemo } from 'react';
import { plain } from '@/lib/plain-text';
import { useRowWords, type InboxRow, type RowWords } from './inbox-kinds';
import type { useInboxList } from './use-inbox-list';

/** A search reads the rest of the list, up to this many rows. */
const SEARCH_MOST = 1000;

export interface InboxSearch {
  shown: { row: InboxRow; words: RowWords }[];
  /** Those that wait for a reviewer (WHIT-2355). */
  others: { row: InboxRow; words: RowWords }[];
  /** Still reading the rest of the list, so nothing can be said to be missing. */
  searching: boolean;
  /** How many match; null until the whole list was looked through. */
  found: number | null;
}

export function useInboxSearch(list: ReturnType<typeof useInboxList>, done: boolean, query: string): InboxSearch {
  const rowWords = useRowWords();
  const { rows, types, hasMore, loadingMore, moreFailed, loadMore } = list;
  const written = useMemo(
    () =>
      rows.map((row) => {
        const words = rowWords(row, done);
        // A plugin's kind goes by the name it registered, which comes with the types.
        return { row, words: words.from !== '' ? words : { ...words, from: types.find((type) => type.key === row.source)?.label ?? '' } };
      }),
    [rows, rowWords, done, types]
  );
  const wanted = plain(query.trim());
  const matching = useCallback(
    (all: InboxSearch['shown']) => (wanted === '' ? all : all.filter(({ words }) => plain([words.title, words.state, words.detail, words.from].join(' ')).includes(wanted))),
    [wanted]
  );
  const shown = useMemo(() => matching(written), [matching, written]);
  const waiting = list.others;
  const others = useMemo(() => matching(waiting.map((row) => ({ row, words: rowWords(row, done) }))), [matching, waiting, rowWords, done]);

  const searching = wanted !== '' && hasMore && !moreFailed && rows.length < SEARCH_MOST;
  useEffect(() => {
    if (searching && !loadingMore) void loadMore();
  }, [searching, loadingMore, loadMore]);

  // A list that couldn't be read in full can't say that nothing matches.
  const whole = !list.loading && list.error === null && !searching && !(moreFailed && shown.length === 0);
  return { shown, others, searching, found: whole ? shown.length + others.length : null };
}
