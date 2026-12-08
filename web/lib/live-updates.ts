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

/** Null: the line just opened, so anything may have changed before it. */
type Listener = (nudge: LiveNudge | null) => void;

let connected = false;
let active: ReadonlySet<number> = new Set();
let statuses: ReadonlyMap<number, ChatStatus> = new Map();
let statusesRaw = '[]';
const changed = new Set<() => void>();
const listeners = new Set<Listener>();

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
  if (opened) listeners.forEach((fn) => fn(null));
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
    const n = JSON.parse(raw) as Partial<LiveNudge>;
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
