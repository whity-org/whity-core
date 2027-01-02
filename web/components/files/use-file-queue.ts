'use client';

/** A page's queue of files (WHIT-2078), and sending the answers once the files are in. */

import { createContext, useContext, useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { FileRules } from '@/lib/files/check-file';
import { FileQueue, waitingIn, type AddTo, type Arrived, type QueueState, type SendOne } from '@/lib/files/file-queue';

/** What the page knows of a file already attached: its name, its size and, when it was sent before, where to read it. */
export interface KnownAttachment {
  filename: string | null;
  byte_size: number;
  /** A protected address of this app. Only who may see the submission gets the file. */
  address?: string;
  /** The questions it was sent under, for a file of a submission that came back. */
  sentUnder?: readonly string[];
}

export interface PageFiles {
  queue: FileQueue;
  state: QueueState;
  rules: FileRules;
  known: Partial<Record<string, KnownAttachment>>;
  /** Every file on the page, by the question it is under. */
  all: ReadonlyArray<{ slot: string; reference: string }>;
  labelOf: (slot: string) => string;
  /** What a question holds this very moment, also between two draws: files may arrive together. */
  valueOf: (slot: string) => unknown;
}

export const PageFilesContext = createContext<PageFiles | null>(null);
export const usePageFiles = () => useContext(PageFilesContext);

/** Where a file goes: a question, how many it takes, and what is known of the files already there. */
export function placeOn(page: () => Pick<PageFiles, 'known' | 'all' | 'rules'>, slot: string, max: number, held: () => readonly string[]): AddTo {
  return {
    slot,
    max,
    rules: page().rules,
    held,
    look: (reference) => {
      const known = page().known[reference];

      return known?.filename != null ? { name: known.filename, size: known.byte_size } : undefined;
    },
    elsewhere: () => page().all,
  };
}

export function useFileQueue(send: SendOne | undefined, arrived: Arrived): { queue: FileQueue; state: QueueState } {
  const [queue] = useState(() => new FileQueue());
  const [state, setState] = useState<QueueState>(() => queue.snapshot());
  useLayoutEffect(() => {
    queue.use(send, arrived);
  });
  useEffect(() => queue.start(), [queue]);
  // Plain state, so a file that arrived and the answer that holds it are drawn together.
  useEffect(() => queue.subscribe(() => setState(queue.snapshot())), [queue]);

  // Leaving now would cut off what is on its way.
  const waiting = queue.waiting() > 0;
  useEffect(() => {
    if (!waiting) return;
    const ask = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener('beforeunload', ask);

    return () => window.removeEventListener('beforeunload', ask);
  }, [waiting]);

  return { queue, state };
}

/**
 * Whether a file is on its way, now or as this page was last drawn. A file can arrive
 * between two draws, and then the answers drawn don't hold it yet: reading or sending
 * them would leave it out.
 */
export const stillComing = ({ queue, state }: { queue: FileQueue; state: QueueState }, slot?: string): boolean => queue.waiting(slot) > 0 || waitingIn(state.files, slot) > 0;

/**
 * Send, which waits for files on their way. A file that didn't arrive stops it: the
 * answers never go without a file the person thinks is there.
 */
export function useSendOnceIn(
  { queue, state }: { queue: FileQueue; state: QueueState },
  /** Whether the question is asked right now. A file under one that isn't holds nothing up. */
  asked: (slot: string) => boolean,
  go: () => void,
  stuck: (slot: string) => void,
  /** Looks at the other answers, shows what is wrong with them, and says whether nothing is. */
  othersRight: () => boolean
) {
  // The files already refused when they pressed, which they have seen.
  const [waiting, setWaiting] = useState<ReadonlySet<number> | null>(null);
  const now = useRef({ asked, go, stuck });
  useLayoutEffect(() => {
    now.current = { asked, go, stuck };
  });

  const goneWrong = (seen: ReadonlySet<number>) =>
    queue.snapshot().files.find((file) => now.current.asked(file.slot) && (file.state === 'failed' || (file.state === 'refused' && !seen.has(file.id))));
  const onTheWay = () => [...queue.snapshot().files, ...state.files].some(({ slot }) => now.current.asked(slot) && stillComing({ queue, state }, slot));

  function press() {
    const seen = new Set(state.files.filter((file) => file.state === 'refused').map((file) => file.id));
    const wrong = goneWrong(seen);
    if (wrong !== undefined) now.current.stuck(wrong.slot);
    else if (!onTheWay()) now.current.go();
    // Found now, while they are here: they may walk away once it says that it sends by itself.
    else setWaiting(othersRight() ? seen : null);
  }

  useEffect(() => {
    if (waiting === null || onTheWay()) return;
    const wrong = goneWrong(waiting);
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the queue, outside React, has emptied
    setWaiting(null);
    if (wrong !== undefined) now.current.stuck(wrong.slot);
    else now.current.go();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [state, waiting, queue]);

  return { press, waiting: waiting !== null, stop: () => setWaiting(null) };
}
