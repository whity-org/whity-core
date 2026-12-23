'use client';

/**
 * One queue for whatever wants the moment after sign-in (WHIT-1798).
 *
 * A question, a guided set-up, a splash and a tour all want to open in front of
 * the first page. Once for each sign-in, at most one short question opens, and
 * after its answer at most one of the others. Never more than those two:
 *
 *   const place = useAfterSignIn({ id: 'tour.welcome', kind: 'tour', wants: tour.isNew });
 *   if (!place.active) return null;
 *   return <Dialog open onOpenChange={() => place.done()}>…</Dialog>;
 *
 * `wants` is `null` while you don't know yet, then `true` or `false`. The first
 * in {@link AFTER_SIGN_IN_ORDER} that wants it gets it. The others wait for the
 * next sign-in, so each must still want it then. How you look is up to you: a
 * card or the whole screen.
 *
 * Nothing opens, and the moment is spent, when the person
 *   - followed a link to a page other than home,
 *   - started to click or type before the choice was made, or left home, or
 *   - would have to wait longer than {@link AFTER_SIGN_IN_WAIT_MS}, before the
 *     question or between its answer and what follows.
 *
 * The server keeps "once" on the session (`POST /api/v1/me/after-sign-in`), so a
 * reload, another tab or a renewed session never opens it again. If that call
 * fails, the person is simply in.
 */

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useReducer,
  useRef,
  type ReactNode,
} from 'react';
import { usePathname } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { DEFAULT_HOME_PATH } from '@/lib/home-path';

/**
 * Who goes first. `question` is for core's one short question about how Whity
 * looks (easy mode), because the answer changes the rest; it doesn't use up the
 * place of the others. A plugin's own question is a `setup`. A splash is news,
 * and a tour can always wait.
 */
export const AFTER_SIGN_IN_ORDER = ['question', 'setup', 'splash', 'tour'] as const;
export type AfterSignInKind = (typeof AFTER_SIGN_IN_ORDER)[number];

/** Later than this, a page has been in use for too long to open something over it. */
export const AFTER_SIGN_IN_WAIT_MS = 3000;

export interface AfterSignInRequest {
  /** Yours alone, such as `easy-mode` or `splash`. */
  id: string;
  kind: AfterSignInKind;
  /** `null` while you don't know yet. */
  wants: boolean | null;
}

export interface AfterSignInPlace {
  /** True while the moment is yours: show yourself. */
  active: boolean;
  /** Call it when the person has answered or closed you. */
  done: () => void;
}

/** `deciding`, then `taken` for the rest of the visit if something opened, otherwise `free`. */
export type AfterSignInState = 'deciding' | 'taken' | 'free';

export interface QueueState {
  /** `asking` the server, `ours`, or `over`. */
  turn: 'asking' | 'ours' | 'over';
  places: readonly AfterSignInRequest[];
  active: string | null;
  /** The question has had its turn. */
  asked: boolean;
  /** Something opened in this visit. */
  opened: boolean;
}

export type QueueEvent =
  | { type: 'answer'; ours: boolean }
  | { type: 'place'; place: AfterSignInRequest }
  | { type: 'leave'; id: string }
  | { type: 'done'; id: string }
  /** The person went on with their work, or time is up. */
  | { type: 'stop' }
  | { type: 'time-up' };

export const EMPTY_QUEUE: QueueState = { turn: 'asking', places: [], active: null, asked: false, opened: false };

function choose(state: QueueState, timeUp = false): QueueState {
  if (state.turn !== 'ours' || state.active !== null) return state;
  const inOrder = state.places.filter((place) => !(state.asked && place.kind === 'question')).sort(
    (a, b) => AFTER_SIGN_IN_ORDER.indexOf(a.kind) - AFTER_SIGN_IN_ORDER.indexOf(b.kind)
  );
  for (const place of inOrder) {
    if (place.wants === true) return { ...state, active: place.id, asked: true, opened: true };
    // One further ahead hasn't said yet: wait for it.
    if (place.wants === null && !timeUp) return state;
  }
  return timeUp ? { ...state, turn: 'over' } : state;
}

function kindOf(state: QueueState, id: string): AfterSignInKind | undefined {
  return state.places.find((place) => place.id === id)?.kind;
}

/** What was open has closed: after the question one more may open, after anything else nothing. */
function closed(state: QueueState, kind: AfterSignInKind | undefined): QueueState {
  return choose({ ...state, active: null, turn: kind === 'question' ? 'ours' : 'over' });
}

/** The whole queue, without React. */
export function queueReducer(state: QueueState, event: QueueEvent): QueueState {
  switch (event.type) {
    case 'answer':
      if (state.turn !== 'asking') return state;
      return choose({ ...state, turn: event.ours ? 'ours' : 'over' });
    case 'place': {
      const others = state.places.filter((place) => place.id !== event.place.id);
      return choose({ ...state, places: [...others, event.place] });
    }
    case 'leave': {
      const left = { ...state, places: state.places.filter((place) => place.id !== event.id) };
      return state.active === event.id ? closed(left, kindOf(state, event.id)) : choose(left);
    }
    case 'done':
      return state.active === event.id ? closed(state, kindOf(state, event.id)) : state;
    case 'stop':
      return state.active === null ? { ...state, turn: 'over' } : state;
    case 'time-up':
      if (state.turn === 'asking') return { ...state, turn: 'over' };
      return choose(state, true);
  }
}

interface Queue {
  active: string | null;
  state: AfterSignInState;
  send: (event: QueueEvent) => void;
}

const QueueContext = createContext<Queue>({ active: null, state: 'free', send: () => {} });

/**
 * Holds the queue for the signed-in app. `hold` keeps it waiting while the
 * person has something they must do first.
 */
export function AfterSignInProvider({ hold = false, children }: { hold?: boolean; children: ReactNode }) {
  const [queue, send] = useReducer(queueReducer, EMPTY_QUEUE);
  const pathname = usePathname();
  const homePath = useHomePath();
  const { user, memberships } = useAuth();
  const onHome = pathname === homePath || pathname === DEFAULT_HOME_PATH;
  // A customer's home is the customer area; the app only passes them on to it.
  const isCustomer = memberships?.find((m) => m.tenant_id === user?.tenant_id)?.kind === 'customer';
  const home = onHome && !isCustomer;

  const asked = useRef(false);
  useEffect(() => {
    if (hold || asked.current) return;
    asked.current = true;
    void (async () => {
      try {
        const { data } = await api.POST('/api/v1/me/after-sign-in', { body: { landed: home ? 'home' : 'elsewhere' } });
        send({ type: 'answer', ours: data?.data.turn === true });
      } catch {
        send({ type: 'answer', ours: false });
      }
    })();
  }, [hold, home]);

  const deciding = !hold && queue.turn !== 'over' && queue.active === null;

  // Gone from home before anything opened.
  useEffect(() => {
    if (deciding && !home) send({ type: 'stop' });
  }, [deciding, home]);

  useEffect(() => {
    if (!deciding) return;
    const stop = () => send({ type: 'stop' });
    const timer = setTimeout(() => send({ type: 'time-up' }), AFTER_SIGN_IN_WAIT_MS);
    window.addEventListener('pointerdown', stop, true);
    window.addEventListener('keydown', stop, true);
    return () => {
      clearTimeout(timer);
      window.removeEventListener('pointerdown', stop, true);
      window.removeEventListener('keydown', stop, true);
    };
  }, [deciding]);

  const state: AfterSignInState = queue.opened ? 'taken' : queue.turn === 'over' ? 'free' : 'deciding';
  const value = useMemo(() => ({ active: queue.active, state, send }), [queue.active, state]);

  return <QueueContext.Provider value={value}>{children}</QueueContext.Provider>;
}

/** Take a place in the queue for the moment after sign-in. */
export function useAfterSignIn({ id, kind, wants }: AfterSignInRequest): AfterSignInPlace {
  const { active, send } = useContext(QueueContext);
  useEffect(() => {
    send({ type: 'place', place: { id, kind, wants } });
  }, [send, id, kind, wants]);
  useEffect(() => () => send({ type: 'leave', id }), [send, id]);
  const done = useCallback(() => send({ type: 'done', id }), [send, id]);

  return { active: active === id, done };
}

/** For a card that sits on the page and should not ask right after something else did. */
export function useAfterSignInState(): AfterSignInState {
  return useContext(QueueContext).state;
}
