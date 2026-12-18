'use client';

/**
 * Live data for data-bound plugin blocks (#2862, SDK 1.223).
 *
 * A screen left open all day — an exam board's results during the exam period,
 * an intake desk — must not show numbers that quietly went stale. Two parts:
 *
 *   - `useLiveBlockData` fetches the block's own `source` like `usePluginData`,
 *     and again, quietly, when its `liveTopic` is nudged on the live-updates
 *     line, or every `refreshSeconds` while the line is not open. The nudge
 *     says only that something changed; the block asks its own route with the
 *     person's session, so permissions and the workspace are checked there.
 *   - `DataAge` says "Updated 5 minutes ago" once what is on screen is older
 *     than a few minutes, on every data-bound block, followed or not.
 */

import * as React from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { LiveDataFacets } from '@/lib/plugin-features';
import { useLivePluginData } from '@/lib/live-updates';
import { usePluginData, type PluginDataState } from '@/lib/use-plugin-data';

/** Data younger than this needs no age on it. */
export const STALE_AFTER_MS = 3 * 60_000;
/** How often the age is worked out again. */
const TICK_MS = 30_000;

/**
 * `usePluginData` for a block that may follow a live topic. While the first
 * fetch is still loading, nudges and polls wait: there is nothing to refresh.
 */
export function useLiveBlockData<T>(
  source: string,
  parse: (body: unknown) => T | null,
  facets: LiveDataFacets
): PluginDataState<T> {
  const state = usePluginData<T>(source, parse);
  const reload = state.status === 'ready' || state.status === 'empty' ? state.reload : null;
  const retry = state.status === 'error' ? state.retry : null;
  useLivePluginData(
    () => {
      if (reload !== null) reload();
      else if (retry !== null) retry();
    },
    { liveTopic: facets.liveTopic, refreshSeconds: facets.refreshSeconds, on: reload !== null || retry !== null }
  );

  return state;
}

/** Now, every `TICK_MS`, so an age on screen keeps counting. */
function useNow(on: boolean): number {
  const [now, setNow] = React.useState(() => Date.now());
  React.useEffect(() => {
    if (!on) return undefined;
    const id = window.setInterval(() => setNow(Date.now()), TICK_MS);
    return () => window.clearInterval(id);
  }, [on]);
  return now;
}

/**
 * How old a block's data is, in the reader's language with Western digits, or
 * nothing while it is fresh. `polite` so a screen reader hears it change
 * without being interrupted.
 */
export function DataAge({ fetchedAt }: { fetchedAt: number | undefined }) {
  const t = useTranslation('plugin');
  const dates = useDateDisplay();
  const now = useNow(fetchedAt !== undefined);
  if (fetchedAt === undefined) return null;
  const age = now - fetchedAt;
  if (age < STALE_AFTER_MS) return null;

  // Through the shared date path, so `ui.hide_dates` hides this line too and
  // digits stay Western in Arabic.
  const when = dates.relative(new Date(fetchedAt).toISOString(), {
    seconds: (count) => t('blocks.data.age.seconds', '{count} seconds ago', { count }),
    minutes: (count) => t('blocks.data.age.minutes', '{count} minutes ago', { count }),
    hours: (count) => t('blocks.data.age.hours', '{count} hours ago', { count }),
    days: (count) => t('blocks.data.age.days', '{count} days ago', { count }),
  });
  if (when === null) return null;

  return (
    <span className="text-xs text-muted-foreground" data-slot="block-data-age" aria-live="polite">
      {t('blocks.data.updatedAgo', 'Updated {when}', { when })}
    </span>
  );
}

/** When the data on screen was fetched, or undefined while there is none. */
export function fetchedAtOf(state: PluginDataState<unknown>): number | undefined {
  return state.status === 'ready' || state.status === 'empty' ? state.fetchedAt : undefined;
}
