'use client';

/**
 * Chat on a phone (UC.2, UC.13, WHIT-2295): the list, a conversation, a thread
 * and the details are each a screen of their own, and each is a step in the
 * browser's history. So the phone's Back, a swipe from the edge and the arrow
 * all do the same: thread, conversation, list, out of Chat.
 *
 * The address says which screen is open. A computer and a tablet keep their
 * panes side by side and use none of this.
 */

import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { useSearchParams } from 'next/navigation';
import { IconButton } from '@whity/ui/icon-button';
import { useTranslation } from '@whity/features/i18n';
import { useEasyMode } from '@/lib/easy-mode';
import { usePhone } from '@/lib/use-phone';

/** Easy mode keeps its own bars, with the way out of it, around Chat. */
export function useChatScreens(): boolean {
  const phone = usePhone();
  const easy = useEasyMode();
  return phone && !easy;
}

export interface ChatAddress {
  chat?: number;
  privateChat?: number;
  customer?: boolean;
  message?: number;
  thread?: number;
  details?: boolean;
  view?: string;
}

export function chatAddress(at: ChatAddress): string {
  const q = new URLSearchParams();
  if (at.view !== undefined) q.set('view', at.view);
  if (at.chat !== undefined) q.set('c', String(at.chat));
  if (at.privateChat !== undefined) q.set('p', String(at.privateChat));
  if (at.customer) q.set('k', 'customer');
  if (at.message !== undefined) q.set('m', String(at.message));
  if (at.thread !== undefined) q.set('t', String(at.thread));
  if (at.details) q.set('pane', 'details');
  const query = q.toString();
  return query === '' ? '/chat' : `/chat?${query}`;
}

/** The screens under an address, the list first. None under the list itself. */
export function screensBelow(params: URLSearchParams): string[] {
  const chat = Number(params.get('c') ?? '') || null;
  if (chat === null) return params.has('p') || params.has('view') ? ['/chat'] : [];
  const customer = params.get('k') === 'customer';
  const thread = Number(params.get('t') ?? '') || null;
  // Back from a thread shows the message it hangs from.
  if (thread !== null) return ['/chat', chatAddress({ chat, customer, message: thread })];
  if (params.get('pane') === 'details') return ['/chat', chatAddress({ chat, customer })];
  return ['/chat'];
}

/** In a history entry: how many of Chat's own screens lie under it. */
const MARK = 'whityChat';

function screensUnder(): number | undefined {
  const mark = (window.history.state as Record<string, unknown> | null)?.[MARK];
  return typeof mark === 'number' ? mark : undefined;
}

/**
 * Changes an entry without telling the router, which isn't going anywhere: its
 * own part of the state is kept, and with it the router leaves the call alone.
 */
function mark(how: 'pushState' | 'replaceState', under: number, address: string) {
  window.history[how]({ ...(window.history.state as object | null), [MARK]: under }, '', address);
}

/** On an iPhone the only ways back besides our arrow are the edge swipe and Safari's own button, and Safari moves the page for the swipe itself. */
function isApple(): boolean {
  return /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.userAgent.includes('Macintosh') && navigator.maxTouchPoints > 1);
}

export interface ChatHistory {
  /** Opens a screen on top of this one. */
  open: (address: string) => void;
  /** To the screen under this one, or further. */
  back: (steps?: number) => void;
  /** The phone has already moved the page, so it must not move a second time. */
  still: boolean;
}

export function useChatHistory(on: boolean): ChatHistory {
  const search = useSearchParams().toString();
  const [still, setStill] = useState(false);
  const arrow = useRef(false);

  // Came straight to a conversation (a link, a notification): the screens under it are put there.
  useEffect(() => {
    if (!on || window.location.pathname !== '/chat' || screensUnder() !== undefined) return;
    const here = window.location.pathname + window.location.search;
    const stack = [...screensBelow(new URLSearchParams(window.location.search)), here];
    stack.forEach((address, i) => mark(i === 0 ? 'replaceState' : 'pushState', i, address));
  }, [on, search]);

  useEffect(() => {
    if (!on) return undefined;
    const moved = (e: PopStateEvent) => {
      setStill((e as { hasUAVisualTransition?: boolean }).hasUAVisualTransition === true || (isApple() && !arrow.current));
      arrow.current = false;
    };
    window.addEventListener('popstate', moved);
    return () => window.removeEventListener('popstate', moved);
  }, [on]);

  const open = useCallback((address: string) => {
    const here = new URLSearchParams(window.location.search);
    // The list keeps no request it has already answered (?with=), or Back would ask again.
    if (screensBelow(here).length === 0 && window.location.search !== '') mark('replaceState', 0, '/chat');
    setStill(false);
    window.history.pushState({ [MARK]: (screensUnder() ?? 0) + 1 }, '', address);
  }, []);

  const back = useCallback((steps = 1) => {
    if ((screensUnder() ?? 0) >= steps) {
      arrow.current = true;
      window.history.go(-steps);
      return;
    }
    const below = screensBelow(new URLSearchParams(window.location.search));
    setStill(false);
    window.history.replaceState({ [MARK]: Math.max(0, below.length - steps) }, '', below[below.length - steps] ?? '/chat');
  }, []);

  return { open, back, still };
}

/** Longer than the slide itself (--dur-slow), so nothing is taken away while it moves. */
const MOVED_MS = 320;

export interface ScreenLayer<T> {
  key: string;
  item: T;
  /** `under`: seen beside the one that moves. */
  motion: 'still' | 'in' | 'out' | 'under';
}

/**
 * The screen that is open and, while it slides in or out, the one it covers or
 * leaves. Without `moves` it is only ever the open one.
 */
export function useScreenLayers<T>(now: T | null, keyOf: (item: T) => string, levelOf: (item: T) => number, moves: boolean): ScreenLayer<T>[] {
  const key = now === null ? null : keyOf(now);
  const [seen, setSeen] = useState<{ key: string | null; item: T | null; other: T | null; motion: 'in' | 'out' | null }>({ key, item: now, other: null, motion: null });
  let shown = seen;
  if (seen.key !== key) {
    const out = now === null || (seen.item !== null && levelOf(now) < levelOf(seen.item));
    shown = { key, item: now, other: moves ? seen.item : null, motion: moves ? (out ? 'out' : 'in') : null };
    setSeen(shown);
  }
  const { motion } = shown;
  useEffect(() => {
    if (motion === null) return undefined;
    const timer = window.setTimeout(() => setSeen((was) => ({ ...was, other: null, motion: null })), MOVED_MS);
    return () => window.clearTimeout(timer);
  }, [motion, key]);

  const open: ScreenLayer<T>[] = now === null || key === null ? [] : [{ key, item: now, motion: motion === 'in' ? 'in' : motion === 'out' ? 'under' : 'still' }];
  if (shown.other === null) return open;
  const other: ScreenLayer<T> = { key: keyOf(shown.other), item: shown.other, motion: motion === 'out' ? 'out' : 'under' };
  // The one that moves is on top.
  return motion === 'out' ? [...open, other] : [other, ...open];
}

/**
 * Where a keyboard lies over the page (an iPhone's), the part of the page that
 * is left. Null when it is closed, and on Android, which makes the page smaller.
 */
export function useRoomAboveKeyboard(on: boolean): { top: number; height: number } | null {
  const [room, setRoom] = useState<{ top: number; height: number } | null>(null);
  useEffect(() => {
    const vv = window.visualViewport;
    if (!on || !vv) return undefined;
    const update = () => {
      // Under 80px it is the browser's own bars moving; zoomed in, it is not a keyboard either.
      const covered = vv.scale === 1 && window.innerHeight - vv.height > 80;
      const next = covered ? { top: Math.round(vv.offsetTop), height: Math.round(vv.height) } : null;
      setRoom((was) => (was?.top === next?.top && was?.height === next?.height ? was : next));
    };
    vv.addEventListener('resize', update);
    vv.addEventListener('scroll', update);
    return () => {
      vv.removeEventListener('resize', update);
      vv.removeEventListener('scroll', update);
    };
  }, [on]);
  return on ? room : null;
}

/** A conversation, Threads, Later or the search over the whole phone. Elsewhere it adds nothing, and turning a phone on its side keeps what is open. */
export function PhoneScreen({ on, motion, children }: { on: boolean; motion: ScreenLayer<unknown>['motion']; children: ReactNode }) {
  const room = useRoomAboveKeyboard(on);
  return (
    <div
      data-chat-screen={on ? motion : undefined}
      style={room === null ? undefined : { top: room.top, height: room.height, bottom: 'auto', paddingBottom: 0 }}
      // Over the shell's bars (z-40), under anything that opens over the page (z-50).
      className={
        on
          ? 'fixed inset-0 z-[45] flex min-w-0 overflow-hidden bg-card pt-[env(safe-area-inset-top)] pr-[env(safe-area-inset-right)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)]'
          : 'contents'
      }
    >
      <div className={on ? 'relative flex min-w-0 flex-1' : 'contents'}>{children}</div>
    </div>
  );
}

/** A thread or the details, over their conversation. */
export function PhonePane({ on, motion, children }: { on: boolean; motion: ScreenLayer<unknown>['motion']; children: ReactNode }) {
  return (
    <div data-chat-pane={on ? motion : undefined} className={on ? 'absolute inset-0 z-20 bg-card' : 'contents'}>
      {children}
    </div>
  );
}

/** While a conversation opens, or when it didn't: whose it is, and the way back. */
export function OpeningHeader({ title, onBack }: { title?: string | null; onBack: () => void }) {
  const t = useTranslation('chat');
  return (
    <header className="flex min-h-16 items-center gap-2.5 border-b border-border px-2 md:hidden">
      <IconButton tooltip="bottom" icon="chevron-left" label={t('action.back', 'Back to chats')} className="[&_button]:size-12" onClick={onBack} />
      {title && <p dir="auto" className="min-w-0 truncate text-start text-base font-semibold">{title}</p>}
    </header>
  );
}
