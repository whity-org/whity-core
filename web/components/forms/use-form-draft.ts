'use client';

/**
 * A person's unsent answers, kept on the server so they can carry on from another
 * device (migration 210, F.2).
 *
 * A draft is a convenience. Nothing here can stop somebody sending the form: a save
 * that fails says so and is tried again by itself: the site may be away for a minute
 * while it is updated, and somebody who has stopped typing makes no next change (WHIT-1958).
 *
 * With a submission's id, what is kept is that person's changes to a submission that
 * was sent back to them (WHIT-2110). Two open pages can't overwrite each other then:
 * the server refuses the one that is behind, and `behind` says so until the person
 * chooses. Nothing is kept in the browser: a shared computer shouldn't hold it.
 *
 * Nothing is saved over a draft that is there and could not be read (WHIT-2190): `load`
 * throws {@link DraftUnreadError}, and no save goes out until one succeeds.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '@/lib/api/client';
import type { Answer } from '@/components/forms/form-fields';
import type { SuggestedMarks } from '@/components/forms/suggestions';

/** A pause after typing before the save, so each keystroke isn't a request. */
export const DRAFT_SAVE_DELAY_MS = 1500;

/** How long to wait before saving again after each failure in a row; the last one repeats. */
export const DRAFT_RETRY_DELAYS_MS = [5_000, 15_000, 30_000, 60_000];

type Answers = Record<string, Answer>;

/** A file a draft still holds, by its upload reference (WHIT-1684). */
export interface DraftFile {
  filename: string | null;
  byte_size: number;
}

export interface LoadedDraft {
  answers: Answers;
  /** What became of each suggested answer (WHIT-1710). */
  marks: SuggestedMarks;
  step: number;
  files: Record<string, DraftFile>;
  /** When it was last saved. */
  savedAt: string | null;
}

/** The draft as the server answers it. */
type StoredDraft = { data?: unknown; suggested?: SuggestedMarks; step?: unknown; files?: unknown; updated_at?: string; version?: string };

/** The server may hold answers this page has not seen. */
export class DraftUnreadError extends Error {}

/** Why this page may not save: another one saved since, or the submission was sent or withdrawn there. */
export type Behind = 'changed_elsewhere' | 'not_sent_back';

/** The reason in a refusal, when it is one of those. */
export function behindReason(status: number, error: unknown): Behind | null {
  const reason = (error as { details?: { reason?: string } } | undefined)?.details?.reason;

  return status === 409 && (reason === 'changed_elsewhere' || reason === 'not_sent_back') ? reason : null;
}

export function useFormDraft(id: string, submissionId: number | null = null) {
  const [savedAt, setSavedAt] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const [retrying, setRetrying] = useState(false);

  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const waiting = useRef<{ data: Answers; step: number; suggested?: SuggestedMarks } | null>(null);
  const inFlight = useRef<Promise<void> | null>(null);
  const paused = useRef(false);
  /** What is kept could not be read, so nothing may be written over it. */
  const unread = useRef(false);
  const failures = useRef(0);
  /** The form this page is open on, or null once it is left. */
  const openOn = useRef<string | null>(null);
  const sendAgain = useRef<() => void>(() => undefined);
  const [behind, setBehindShown] = useState<Behind | null>(null);
  const behindNow = useRef<Behind | null>(null);
  const setBehind = useCallback((why: Behind | null) => {
    behindNow.current = why;
    setBehindShown(why);
  }, []);
  /** This open page, and the version of the changes it last read or saved. */
  const page = useRef('');
  const seen = useRef<string | null>(null);
  const place = useCallback(() => {
    if (page.current === '') page.current = Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('');

    return { page: page.current, ...(seen.current !== null ? { seen: seen.current } : {}) };
  }, []);

  const clearTimer = useCallback(() => {
    if (timer.current !== null) clearTimeout(timer.current);
    timer.current = null;
  }, []);

  /** Keeps what failed to save, unless they have changed something since, and tries it again. */
  const retry = useCallback((body: NonNullable<typeof waiting.current>, worthIt: boolean) => {
    setRetrying(worthIt);
    if (!worthIt || openOn.current !== id) return;
    const wait = DRAFT_RETRY_DELAYS_MS[Math.min(failures.current, DRAFT_RETRY_DELAYS_MS.length - 1)];
    failures.current += 1;
    // Newer answers are waiting, with a save of their own on the way.
    if (waiting.current !== null) return;
    waiting.current = body;
    if (!paused.current) timer.current = setTimeout(() => sendAgain.current(), wait);
  }, [id]);

  const send = useCallback(
    (keepalive = false): Promise<void> => {
      clearTimer();
      const body = waiting.current;
      if (body === null || paused.current || unread.current || behindNow.current !== null) return Promise.resolve();
      waiting.current = null;

      const run = (inFlight.current ?? Promise.resolve())
        .then(async () => {
          if (submissionId === null) {
            return api.PUT('/api/v1/me/forms/{id}/draft', {
              params: { path: { id: id as never } },
              keepalive,
              headers: { Accept: 'application/json' },
              body: { ...body, ...place() } as never,
            });
          }
          return api.PUT('/api/v1/me/form-submissions/{id}/changes', {
            params: { path: { id: submissionId } },
            keepalive,
            headers: { Accept: 'application/json' },
            body: { data: body.data, step: body.step, ...place() },
          });
        })
        .then(({ response, error, data }) => {
          const why = behindReason(response.status, error);
          if (why !== null) {
            // Kept here, for when they choose to go on with what is on this page.
            waiting.current ??= body;
            setFailed(false);
            setRetrying(false);
            setBehind(why);
            return;
          }
          setFailed(!response.ok);
          if (response.ok) {
            failures.current = 0;
            setRetrying(false);
            setSavedAt(new Date().toISOString());
            const version = (data?.data as { version?: unknown } | null | undefined)?.version;
            if (typeof version === 'string') seen.current = version;
            return;
          }
          // The server's own "no" stays a no; anything else may pass by itself.
          retry(body, response.status >= 500 || response.status === 429);
        })
        .catch(() => {
          setFailed(true);
          retry(body, true);
        })
        .finally(() => {
          if (inFlight.current === run) inFlight.current = null;
        });
      inFlight.current = run;

      return run;
    },
    [clearTimer, id, place, retry, setBehind, submissionId]
  );
  useEffect(() => {
    sendAgain.current = () => void send();
  }, [send]);

  // Leaving within the pause after typing still keeps what they typed.
  useEffect(() => {
    openOn.current = id;

    return () => {
      void send(true);
      openOn.current = null;
    };
  }, [id, send]);

  /** What they had, or null when this is a fresh start. Throws {@link DraftUnreadError} when it can't tell. */
  const load = useCallback(async (): Promise<LoadedDraft | null> => {
    unread.current = true;
    let server: StoredDraft | null | undefined;
    try {
      const { data, response } =
        submissionId === null
          ? await api.GET('/api/v1/me/forms/{id}/draft', { params: { path: { id: id as never } }, headers: { Accept: 'application/json' } })
          : await api.GET('/api/v1/me/form-submissions/{id}/changes', { params: { path: { id: submissionId } }, headers: { Accept: 'application/json' } });
      if (response.ok) server = ((data ?? {}) as { data?: StoredDraft | null }).data;
    } catch {
      // Not read either.
    }
    // The server says null when nothing is kept. Any other silence is a draft not read.
    if (server === undefined) throw new DraftUnreadError();
    unread.current = false;
    seen.current = server?.version ?? null;

    if (server !== null) {
      const answers = server.data;
      const hasAnswers = answers !== null && typeof answers === 'object' && !Array.isArray(answers);

      const files = server.files;

      return {
        answers: hasAnswers ? (answers as Answers) : {},
        marks: server.suggested ?? {},
        step: typeof server.step === 'number' ? server.step : 0,
        files: files !== null && typeof files === 'object' && !Array.isArray(files) ? (files as Record<string, DraftFile>) : {},
        savedAt: server.updated_at ?? null,
      };
    }

    return null;
  }, [id, submissionId]);

  const schedule = useCallback(
    (data: Answers, step: number, marks: SuggestedMarks = {}) => {
      waiting.current = { data, step, ...(Object.keys(marks).length > 0 ? { suggested: marks } : {}) };
      clearTimer();
      if (paused.current) return;
      timer.current = setTimeout(() => void send(), DRAFT_SAVE_DELAY_MS);
    },
    [clearTimer, send]
  );

  /** Holds saves while the answers are being sent, and waits for one already going. */
  const pause = useCallback(async () => {
    clearTimer();
    paused.current = true;
    await inFlight.current;
    clearTimer();
  }, [clearTimer]);

  /** The send was refused, so they are still working on it. */
  const resume = useCallback(() => {
    paused.current = false;
    if (waiting.current !== null) void send();
  }, [send]);

  /** The other page's changes are read instead: what waits here goes, and saving starts again. */
  const takeTheirs = useCallback(() => {
    clearTimer();
    waiting.current = null;
    paused.current = false;
    setBehind(null);
  }, [clearTimer, setBehind]);

  /** Go on with what is on this page, over what the other one saved. */
  const keepMine = useCallback(async () => {
    const mine = waiting.current;
    try {
      await load();
    } catch {
      // Still behind: the choice stays on the page, to be made again.
      return;
    } finally {
      waiting.current ??= mine;
    }
    paused.current = false;
    setBehind(null);
    await send();
  }, [load, send, setBehind]);

  /** The server has the answers and has dropped its draft. */
  const forget = useCallback(() => {
    clearTimer();
    waiting.current = null;
    setSavedAt(null);
  }, [clearTimer, id]);

  /** Start over. */
  const discard = useCallback(async (): Promise<boolean> => {
    clearTimer();
    waiting.current = null;
    await inFlight.current;
    clearTimer();
    waiting.current = null;
    setSavedAt(null);
    setFailed(false);
    if (submissionId === null) {
      const gone = await api
        .DELETE('/api/v1/me/forms/{id}/draft', {
          params: { path: { id: id as never } },
          query: place() as never,
          headers: { Accept: 'application/json' },
        })
        .catch(() => null);
      if (gone === null || !gone.response.ok) {
        setBehind(gone === null ? null : behindReason(gone.response.status, gone.error));
        setFailed(true);
        return false;
      }
      seen.current = null;
      return true;
    }
    const gone = await api
      .DELETE('/api/v1/me/form-submissions/{id}/changes', {
        params: { path: { id: submissionId }, query: place() },
        headers: { Accept: 'application/json' },
      })
      .catch(() => null);
    if (gone === null || !gone.response.ok) {
      setBehind(gone === null ? null : behindReason(gone.response.status, gone.error));
      setFailed(true);
      return false;
    }
    seen.current = null;
    return true;
  }, [clearTimer, id, place, setBehind, submissionId]);

  return { savedAt, failed, retrying, behind, setBehind, place, load, schedule, pause, resume, takeTheirs, keepMine, forget, discard };
}
