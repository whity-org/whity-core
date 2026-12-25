'use client';

/**
 * A person's unsent answers, kept on the server so they can carry on from another
 * device (migration 210, F.2).
 *
 * A draft is a convenience. Nothing here can stop somebody sending the form: a save
 * that fails says so and is tried again by itself: the site may be away for a minute
 * while it is updated, and somebody who has stopped typing makes no next change (WHIT-1958).
 *
 * Answers an earlier version kept in this browser move across once, then leave it:
 * a shared computer shouldn't hold them.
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
type StoredDraft = { data?: unknown; suggested?: SuggestedMarks; step?: unknown; files?: unknown; updated_at?: string };

export function useFormDraft(id: string) {
  const [savedAt, setSavedAt] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  const [retrying, setRetrying] = useState(false);

  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const waiting = useRef<{ data: Answers; step: number; suggested?: SuggestedMarks } | null>(null);
  const inFlight = useRef<Promise<void> | null>(null);
  const paused = useRef(false);
  const failures = useRef(0);
  /** The form this page is open on, or null once it is left. */
  const openOn = useRef<string | null>(null);
  const sendAgain = useRef<() => void>(() => undefined);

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
      if (body === null || paused.current) return Promise.resolve();
      waiting.current = null;

      const run = (inFlight.current ?? Promise.resolve())
        .then(() =>
          api.PUT('/api/v1/me/forms/{id}/draft', {
            params: { path: { id: id as never } },
            keepalive,
            headers: { Accept: 'application/json' },
            body: body as never,
          })
        )
        .then(({ response }) => {
          setFailed(!response.ok);
          if (response.ok) {
            failures.current = 0;
            setRetrying(false);
            setSavedAt(new Date().toISOString());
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
    [clearTimer, id, retry]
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

  /** What they had, or null when this is a fresh start. */
  const load = useCallback(async (): Promise<LoadedDraft | null> => {
    let server: StoredDraft | null = null;
    try {
      const { data, response } = await api.GET('/api/v1/me/forms/{id}/draft', {
        params: { path: { id: id as never } },
        headers: { Accept: 'application/json' },
      });
      if (response.ok) {
        const body = (data ?? {}) as { data?: StoredDraft | null };
        server = body.data ?? null;
      }
    } catch {
      // A form with no draft is still a form.
    }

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
  }, [id]);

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

  /** The server has the answers and has dropped its draft. */
  const forget = useCallback(() => {
    clearTimer();
    waiting.current = null;
    setSavedAt(null);
  }, [clearTimer, id]);

  /** Start over. */
  const discard = useCallback(async () => {
    clearTimer();
    waiting.current = null;
    await inFlight.current;
    clearTimer();
    waiting.current = null;
    setSavedAt(null);
    setFailed(false);
    await api
      .DELETE('/api/v1/me/forms/{id}/draft', {
        params: { path: { id: id as never } },
        headers: { Accept: 'application/json' },
      })
      .catch(() => undefined);
  }, [clearTimer, id]);

  return { savedAt, failed, retrying, load, schedule, pause, resume, forget, discard };
}
