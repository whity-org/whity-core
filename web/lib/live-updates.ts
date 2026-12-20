/**
 * Live updates in the browser (design section 47 §4, WC.1, WHIT-1495).
 *
 * One line per visible tab (`/api/live-updates`) says "chat 12 changed"; the parts
 * of the screen that show chat 12 then ask the API. While the line is open they
 * poll rarely, as a safety net; while it is not, they poll as often as before,
 * so a server or a network without live updates still works.
 */

import { useEffect, useRef, useSyncExternalStore } from 'react';
import type { ChatStatus } from '@/lib/chat-wire';

export interface LiveNudge {
  chat: number;
  kind: 'message' | 'typing' | 'read';
}

/**
 * A plugin said one of its topics changed (#2862, SDK 1.223). The line carries
 * it only to people who hold the topic's permission in this workspace; it says
 * nothing about what changed, so whoever follows it fetches its own route.
 */
export interface PluginNudge {
  plugin: string;
  topic: string;
  scope?: string;
}

/** Null: the line just opened, so anything may have changed before it. */
type Listener = (nudge: LiveNudge | null) => void;
type PluginListener = (nudge: PluginNudge | null) => void;

let connected = false;
let active: ReadonlySet<number> = new Set();
let statuses: ReadonlyMap<number, ChatStatus> = new Map();
let statusesRaw = '[]';
const changed = new Set<() => void>();
const listeners = new Set<Listener>();
const pluginListeners = new Set<PluginListener>();

const subscribe = (fn: () => void) => {
  changed.add(fn);
  return () => void changed.delete(fn);
};

export function setLiveConnected(now: boolean): void {
  const opened = now && !connected;
  if (connected !== now) {
    connected = now;
    changed.forEach((fn) => fn());
  }
  if (opened) {
    listeners.forEach((fn) => fn(null));
    pluginListeners.forEach((fn) => fn(null));
  }
}

export function setActivePeople(ids: readonly number[]): void {
  if (ids.length === active.size && ids.every((id) => active.has(id))) return;
  active = new Set(ids);
  changed.forEach((fn) => fn());
}

/** Everyone's status (WHIT-1499); it comes with who is active, each minute. */
export function setStatuses(all: readonly ChatStatus[]): void {
  const raw = JSON.stringify(all);
  if (raw === statusesRaw) return;
  statusesRaw = raw;
  statuses = new Map(all.map((s) => [s.profile_id, s]));
  changed.forEach((fn) => fn());
}

/** What arrived on the line. Anything that is not a nudge is ignored. */
export function receiveNudge(raw: string): void {
  try {
    const parsed = JSON.parse(raw) as unknown;
    if (typeof parsed !== 'object' || parsed === null) return;
    const p = parsed as Partial<PluginNudge>;
    if (typeof p.plugin === 'string' && typeof p.topic === 'string') {
      const nudge: PluginNudge = { plugin: p.plugin, topic: p.topic };
      if (typeof p.scope === 'string') nudge.scope = p.scope;
      pluginListeners.forEach((fn) => fn(nudge));
      return;
    }
    const n = parsed as Partial<LiveNudge>;
    if (typeof n.chat !== 'number' || (n.kind !== 'message' && n.kind !== 'typing' && n.kind !== 'read')) return;
    const nudge: LiveNudge = { chat: n.chat, kind: n.kind };
    listeners.forEach((fn) => fn(nudge));
  } catch {
    // Not ours.
  }
}

export function onNudge(fn: Listener): () => void {
  listeners.add(fn);
  return () => void listeners.delete(fn);
}

/** Plugin nudges, and null when the line (re)opens. */
export function onPluginNudge(fn: PluginListener): () => void {
  pluginListeners.add(fn);
  return () => void pluginListeners.delete(fn);
}

/** The key a block's served `liveTopic` is: `plugin:topic`. */
export function pluginTopicKey(nudge: PluginNudge): string {
  return `${nudge.plugin}:${nudge.topic}`;
}

export function useLiveConnected(): boolean {
  return useSyncExternalStore(
    subscribe,
    () => connected,
    () => false
  );
}

/** Whether this person has Whity open now, and shows it. */
export function useIsActive(): (profileId: number | null | undefined) => boolean {
  const people = useSyncExternalStore(
    subscribe,
    () => active,
    () => active
  );
  return (profileId) => typeof profileId === 'number' && people.has(profileId);
}

/** What this person says they are doing, or that they are away. */
export function useStatusOf(): (profileId: number | null | undefined) => ChatStatus | null {
  const all = useSyncExternalStore(
    subscribe,
    () => statuses,
    () => statuses
  );
  return (profileId) => (typeof profileId === 'number' ? (all.get(profileId) ?? null) : null);
}

/**
 * Runs `fn` at once, then at most once per `gap`, with one last run for what
 * arrived meanwhile.
 */
export function grouped(fn: () => void, gap: number): { run: () => void; cancel: () => void } {
  let timer: ReturnType<typeof setTimeout> | null = null;
  let again = false;
  const run = () => {
    if (timer !== null) {
      again = true;
      return;
    }
    fn();
    timer = setTimeout(() => {
      timer = null;
      if (again) {
        again = false;
        run();
      }
    }, gap);
  };
  return {
    run,
    cancel: () => {
      if (timer !== null) clearTimeout(timer);
      timer = null;
      again = false;
    },
  };
}

/**
 * Keeps something on screen up to date: when a nudge it `wants` arrives, and
 * every `every` ms while the tab is visible (`everyLive` while the line is open).
 */
export function useLivePoll(
  fn: () => void,
  { every, everyLive, gap, wants, on = true }: { every: number; everyLive: number; gap: number; wants: (n: LiveNudge) => boolean; on?: boolean }
): void {
  const live = useLiveConnected();
  const saved = useRef({ fn, wants });
  useEffect(() => {
    saved.current = { fn, wants };
  });

  const ms = live ? everyLive : every;
  useEffect(() => {
    if (!on) return undefined;
    const id = window.setInterval(() => {
      if (document.visibilityState === 'visible') saved.current.fn();
    }, ms);
    return () => window.clearInterval(id);
  }, [ms, on]);

  useEffect(() => {
    if (!on) return undefined;
    const group = grouped(() => saved.current.fn(), gap);
    const off = onNudge((n) => {
      if (n === null || saved.current.wants(n)) group.run();
    });
    return () => {
      off();
      group.cancel();
    };
  }, [gap, on]);
}

/** While the line is open, a block that follows a topic still looks this often, as a safety net. */
export const PLUGIN_SAFETY_NET_MS = 10 * 60_000;
/** Nudges for one topic arriving together cause one fetch, then at most one per this gap. */
export const PLUGIN_NUDGE_GAP_MS = 3_000;
/** The fewest seconds `refreshSeconds` may say (`LiveTopic::MIN_REFRESH_SECONDS`). */
export const MIN_REFRESH_SECONDS = 60;

/**
 * Keeps a data-bound plugin block up to date (#2862): `fetch` runs when its
 * `liveTopic` (served as `plugin:topic`) is nudged or the line reopens, grouped
 * so a burst is one fetch; and every `refreshSeconds` while the tab is visible
 * and the line is NOT open. While it is open, a block that follows a topic
 * polls only as a safety net; one without a topic keeps its `refreshSeconds`,
 * because the line will never tell it anything.
 */
export function useLivePluginData(
  fetch: () => void,
  { liveTopic, refreshSeconds, on = true }: { liveTopic?: string; refreshSeconds?: number; on?: boolean }
): void {
  const live = useLiveConnected();
  const saved = useRef(fetch);
  useEffect(() => {
    saved.current = fetch;
  });

  const seconds =
    typeof refreshSeconds === 'number' && Number.isFinite(refreshSeconds)
      ? Math.max(MIN_REFRESH_SECONDS, refreshSeconds)
      : null;
  const follows = typeof liveTopic === 'string' && liveTopic !== '';
  let ms: number | null = seconds === null ? null : seconds * 1000;
  if (live && follows) ms = Math.max(ms ?? 0, PLUGIN_SAFETY_NET_MS);

  useEffect(() => {
    if (!on || ms === null) return undefined;
    const id = window.setInterval(() => {
      if (document.visibilityState === 'visible') saved.current();
    }, ms);
    return () => window.clearInterval(id);
  }, [ms, on]);

  useEffect(() => {
    if (!on || !follows) return undefined;
    const group = grouped(() => saved.current(), PLUGIN_NUDGE_GAP_MS);
    const off = onPluginNudge((n) => {
      if (n === null || pluginTopicKey(n) === liveTopic) group.run();
    });
    return () => {
      off();
      group.cancel();
    };
  }, [follows, liveTopic, on]);
}
