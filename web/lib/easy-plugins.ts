'use client';

/**
 * What the person's apps add to easy mode's Home (SDK 1.252, WHIT-1820): big
 * actions, and what is next. Core says which routes to ask; each is asked by
 * itself, and one that fails, is slow or answers something else is left out.
 */
import { useFetch } from '@/hooks/useFetch';
import { api, apiFetch } from '@/lib/api/client';

/** A plugin has this long to say what is next. The interface's docs name it. */
const WAIT_MS = 3000;
/** The most rows read from one plugin. */
const MOST_ROWS = 20;

export type EasyNextKind = 'waiting' | 'soon' | 'unanswered' | 'unfinished';
const KINDS: readonly unknown[] = ['waiting', 'soon', 'unanswered', 'unfinished'];

export interface PluginNext {
  key: string;
  kind: EasyNextKind;
  title: string;
  line: string | null;
  action: string;
  path: string;
  /** In milliseconds. */
  at: number;
}

export interface PluginAction {
  key: string;
  label: string;
  line: string | null;
  icon: string | null;
  href: string;
}

/** The server's "2026-12-23 07:00:00" is UTC; an ISO time says its own zone. */
export function timeOf(value: string): number {
  return Date.parse(/^\d{4}-\d\d-\d\d \d\d:\d\d(:\d\d(\.\d+)?)?$/.test(value) ? `${value.replace(' ', 'T')}Z` : value);
}

const words = (value: unknown, max: number): string | null => (typeof value === 'string' && value.trim() !== '' ? value.trim().slice(0, max) : null);

/** One row as the interface describes it, or null. The address stays inside the app. */
export function readNext(plugin: string, row: unknown): PluginNext | null {
  if (typeof row !== 'object' || row === null) return null;
  const { id, title, line, action, path, kind, at } = row as Record<string, unknown>;
  const time = typeof at === 'string' ? timeOf(at) : NaN;
  const heading = words(title, 200);
  const button = words(action, 40);
  if (heading === null || button === null || !KINDS.includes(kind) || Number.isNaN(time)) return null;
  if (typeof path !== 'string' || !/^\/(?![/\\])[^\\\s]*$/.test(path)) return null;
  return { key: `${plugin}:${String(id)}`, kind: kind as EasyNextKind, title: heading, line: words(line, 200), action: button, path, at: time };
}

async function ask(plugin: string, source: string): Promise<PluginNext[]> {
  const stop = new AbortController();
  let timer: ReturnType<typeof setTimeout> | undefined;
  const tooLong = new Promise<never>((_, reject) => {
    timer = setTimeout(() => {
      stop.abort();
      reject(new Error('slow'));
    }, WAIT_MS);
  });
  const read = async () => {
    const response = await apiFetch(source, { signal: stop.signal });
    if (!response.ok) throw new Error('failed');
    const { data } = (await response.json()) as { data?: unknown };
    return (Array.isArray(data) ? data : []).slice(0, MOST_ROWS).flatMap((row) => readNext(plugin, row) ?? []);
  };
  try {
    return await Promise.race([read(), tooLong]);
  } catch {
    return [];
  } finally {
    clearTimeout(timer);
  }
}

const NOTHING: { actions: PluginAction[]; next: { plugin: string; source: string }[] } = { actions: [], next: [] };

export function useEasyPlugins() {
  const read = useFetch(async () => {
    const { data, response } = await api.GET('/api/v1/me/easy-mode');
    return response.ok && data ? data.data : NOTHING;
  }, []);
  const said = read.data ?? (read.error !== null ? NOTHING : null);
  const rows = useFetch(async () => (said === null ? null : (await Promise.all(said.next.map(({ plugin, source }) => ask(plugin, source)))).flat()), [said]);
  return {
    actions: said?.actions ?? [],
    next: rows.data ?? [],
    /** Which actions there are isn't known yet; showing some would move them under the person's finger. */
    actionsLoading: said === null,
    loading: rows.data === null && rows.error === null,
  };
}

/**
 * The first of a kind: of those `waiting` the newest, or the oldest when the
 * person's Inbox is oldest first (M.43); of the others the oldest. `soon` is the first between now and an hour ahead.
 */
export function firstOf(rows: PluginNext[], kind: EasyNextKind, now: number, oldestFirst = false): PluginNext | undefined {
  const HOUR = 60 * 60 * 1000;
  return rows
    .filter((row) => row.kind === kind && (kind !== 'soon' || (row.at >= now && row.at <= now + HOUR)))
    .sort((a, b) => (kind === 'waiting' && !oldestFirst ? b.at - a.at : a.at - b.at))[0];
}

/**
 * Home's four places: core's own first, then the plugins'. Where both have
 * enough, two each; what one side leaves, the other takes.
 */
export function sharePlaces<T>(core: T[], plugins: T[], places: number): T[] {
  const theirs = Math.min(plugins.length, Math.max(Math.floor(places / 2), places - core.length));
  return [...core.slice(0, places - theirs), ...plugins.slice(0, theirs)];
}
