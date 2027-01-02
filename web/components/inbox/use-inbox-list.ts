'use client';

/**
 * The Inbox's one list, a page at a time, with the counts that go with it
 * (`GET /api/v1/me/waiting?order=chosen`), in the order the person chose. The list,
 * the tabs' number and the type filter all come from one answer, and the menu reads the same counts, so
 * they agree. It reads again when something it shows was decided or arrived.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import type { InboxRow, InboxType } from './inbox-kinds';

export type InboxState = 'open' | 'done';
/** WHIT-2151: which end of To do comes first, after the urgent ones. */
export type InboxOrder = 'newest' | 'oldest';

interface WaitingPage {
  data: InboxRow[];
  counts: { inbox: number; proposals: number; questions: number; total: number };
  types: InboxType[];
  /** WHIT-2355: theirs, but waiting for a reviewer. In no count. */
  with_others?: InboxRow[];
  order?: InboxOrder;
  next_cursor: string | null;
  unavailable: string[];
  truncated: string[];
}

interface Loaded extends WaitingPage {
  /** What was asked for, so an answer for another tab or type is never shown as this one's. */
  state: InboxState;
  source: string | null;
  /** The address named a kind this person doesn't have, so everything is shown. */
  unknownSource: boolean;
}

const PAGE = 50;
const NONE: InboxRow[] = [];
const MOST_AT_ONCE = 100;

async function read(state: InboxState, source: string | null, limit: number, cursor: string | null, failed: string): Promise<WaitingPage | null> {
  const { data, response } = await api.GET('/api/v1/me/waiting', {
    params: {
      query: { order: 'chosen', limit, ...(state === 'done' ? { state } : {}), ...(source !== null ? { source } : {}), ...(cursor !== null ? { cursor } : {}) },
    },
  });
  if (response.status === 422 && source !== null && cursor === null) return null;
  if (!response.ok) throw new Error(failed);
  return data as unknown as WaitingPage;
}

export function useInboxList(state: InboxState, asked: string | null, failed: string) {
  const shown = useRef(0);
  const first = useFetch<Loaded>(async () => {
    const limit = Math.min(MOST_AT_ONCE, Math.max(PAGE, shown.current));
    const page = await read(state, asked, limit, null, failed);
    if (page !== null) return { ...page, state, source: asked, unknownSource: false };
    return { ...((await read(state, null, limit, null, failed)) as WaitingPage), state, source: asked, unknownSource: true };
  }, [state, asked]);

  // Later pages belong to the first page they followed.
  const [later, setLater] = useState<{ after: Loaded; rows: InboxRow[]; next: string | null } | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [moreFailed, setMoreFailed] = useState(false);

  const page = first.data !== null && first.data.state === state && first.data.source === asked ? first.data : null;
  const more = later !== null && later.after === page ? later : null;
  const next = more !== null ? more.next : (page?.next_cursor ?? null);
  const rows = useMemo(() => {
    const all = [...(page?.data ?? []), ...(more?.rows ?? [])];
    return all.filter((row, index) => all.findIndex((other) => other.key === row.key) === index);
  }, [page, more]);
  useEffect(() => {
    shown.current = rows.length;
  }, [rows.length]);

  const loadMore = useCallback(async () => {
    if (page === null || next === null || loadingMore) return;
    setLoadingMore(true);
    setMoreFailed(false);
    try {
      const got = (await read(state, page.unknownSource ? null : asked, MOST_AT_ONCE, next, failed)) as WaitingPage;
      setLater((before) => ({ after: page, rows: [...(before?.after === page ? before.rows : []), ...got.data], next: got.next_cursor }));
    } catch {
      setMoreFailed(true);
    } finally {
      setLoadingMore(false);
    }
  }, [page, next, loadingMore, state, asked, failed]);

  const { refetchSilent } = first;
  useEffect(() => {
    const again = () => void refetchSilent();
    window.addEventListener(WAITING_CHANGED_EVENT, again);
    return () => window.removeEventListener(WAITING_CHANGED_EVENT, again);
  }, [refetchSilent]);

  /** Keep the order for this person, then read the list again in it. False when it couldn't be kept. */
  const reorder = useCallback(async (order: InboxOrder): Promise<boolean> => {
    const kept = await api.PUT('/api/v1/me/display-preferences', { body: { inboxOrder: order } }).then(
      ({ response }) => response.ok,
      () => false
    );
    if (kept) window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    return kept;
  }, []);

  return {
    rows,
    /** The order these rows are in. */
    order: page?.order ?? 'newest',
    reorder,
    /** What waits, whichever tab is open. Null until it was read once. */
    waiting: first.data?.counts.total ?? null,
    types: page?.types ?? [],
    others: page?.with_others ?? NONE,
    /** The kind in view: null for all of them, or when the address named one the person doesn't have. */
    source: page?.unknownSource ? null : asked,
    loading: page === null && first.error === null,
    error: page === null ? first.error : null,
    incomplete: (page?.unavailable.length ?? 0) > 0,
    cutShort: next === null && (page?.truncated.length ?? 0) > 0,
    hasMore: next !== null,
    loadingMore,
    moreFailed,
    loadMore,
    refetch: first.refetch,
  };
}
