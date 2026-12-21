'use client';

/**
 * One person's part in a test of the guided way (WHIT-1707). The server says which
 * version they fill in, and this reports how long the page was really in use, which
 * section they are on and whether they switched. No answer is ever sent.
 *
 * Nothing here can get in the way of filling the form in: when the server can't be
 * asked, it is the normal form and nothing is measured.
 */

import { useCallback, useEffect, useRef, useState } from 'react';

export type FormVersion = 'guided' | 'normal';

export interface GuidedReport {
  version?: FormVersion;
  section?: string | null;
  review?: boolean;
  active_seconds?: number;
  started?: boolean;
  editing?: boolean;
  suggestions_kept?: number;
  suggestions_changed?: number;
}

/** Sends a report; resolves with the version to show, or null when there is no test. */
export type SendGuidedReport = (report: GuidedReport, keepalive: boolean) => Promise<FormVersion | null>;

/** Long enough to read a hard question; past it with nothing touched, they have stopped. */
export const IDLE_AFTER_MS = 120_000;
export const REPORT_EVERY_MS = 60_000;

const TICK_MS = 1000;
/** A tick that comes much later than this is a computer waking up, not somebody filling in. */
const LONGEST_TICK_MS = 5000;
/** The form is waiting on this, so it doesn't wait long. */
const ASK_TIMEOUT_MS = 5000;

const ACTIVITY = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart', 'focusin'] as const;

export function useGuidedTest(send: SendGuidedReport) {
  const sendRef = useRef(send);
  useEffect(() => {
    sendRef.current = send;
  });

  const [version, setVersion] = useState<FormVersion | null>(null);
  const measuring = useRef(false);
  const activeMs = useRef(0);
  const started = useRef(false);
  const place = useRef<{ section: string | null; review: boolean } | null>(null);

  // How many suggested answers they kept and changed (WHIT-1710): counts, never which.
  const suggested = useRef<{ kept: number; changed: number } | undefined>(undefined);

  const report = useCallback(async (switchedTo?: FormVersion, keepalive = false): Promise<void> => {
    if (!measuring.current) return;
    const seconds = Math.floor(activeMs.current / 1000);
    activeMs.current -= seconds * 1000;
    try {
      await sendRef.current(
        {
          ...(switchedTo !== undefined ? { version: switchedTo } : {}),
          ...(place.current ?? {}),
          active_seconds: seconds,
          started: started.current,
          ...(suggested.current !== undefined
            ? { suggestions_kept: suggested.current.kept, suggestions_changed: suggested.current.changed }
            : {}),
        },
        keepalive
      );
    } catch {
      // Told next time instead.
      activeMs.current += seconds * 1000;
    }
  }, []);

  /** Asks which version this person fills in. Call it once, before the form is drawn. */
  const ask = useCallback(async (editing = false): Promise<FormVersion> => {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const late = new Promise<null>((resolve) => {
      timer = setTimeout(() => resolve(null), ASK_TIMEOUT_MS);
    });
    const answer = await Promise.race([sendRef.current(editing ? { editing: true } : {}, false).catch(() => null), late]);
    clearTimeout(timer);
    measuring.current = answer !== null && !editing;
    setVersion(answer ?? 'normal');

    return answer ?? 'normal';
  }, []);

  useEffect(() => {
    let lastTick = Date.now();
    let lastActivity = Date.now();
    let lastReport = Date.now();
    const touched = () => {
      lastActivity = Date.now();
    };
    const tick = () => {
      const now = Date.now();
      const passed = Math.min(now - lastTick, LONGEST_TICK_MS);
      lastTick = now;
      if (!measuring.current) return;
      if (document.visibilityState === 'visible' && now - lastActivity < IDLE_AFTER_MS) activeMs.current += passed;
      if (now - lastReport >= REPORT_EVERY_MS && activeMs.current >= 1000) {
        lastReport = now;
        void report();
      }
    };
    const visibility = () => {
      if (document.visibilityState === 'hidden') {
        void report(undefined, true);
      } else {
        // The time away isn't time spent filling in.
        lastTick = Date.now();
        touched();
      }
    };
    const leaving = () => void report(undefined, true);
    const timer = setInterval(tick, TICK_MS);
    for (const name of ACTIVITY) window.addEventListener(name, touched, { passive: true });
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('pagehide', leaving);

    return () => {
      clearInterval(timer);
      for (const name of ACTIVITY) window.removeEventListener(name, touched);
      document.removeEventListener('visibilitychange', visibility);
      window.removeEventListener('pagehide', leaving);
      void report(undefined, true);
    };
  }, [report]);

  const placed = useCallback(
    (section: string | null, review: boolean) => {
      const was = place.current;
      place.current = { section, review };
      if (was !== null && (was.section !== section || was.review !== review)) void report();
    },
    [report]
  );

  const switched = useCallback(
    (to: FormVersion) => {
      setVersion(to);
      void report(to);
    },
    [report]
  );

  /** They have answered something. */
  const answered = useCallback(() => {
    if (started.current) return;
    started.current = true;
    void report();
  }, [report]);

  /** Everything up to now, before the answers are sent. The form doesn't wait long for it. */
  const beforeSubmit = useCallback(async (counts?: { kept: number; changed: number }) => {
    started.current = true;
    suggested.current = counts;
    await Promise.race([report(), new Promise((resolve) => setTimeout(resolve, 2000))]);
  }, [report]);

  /** The server has the answers. */
  const finished = useCallback(() => {
    measuring.current = false;
  }, []);

  return { version, ask, placed, switched, answered, beforeSubmit, finished };
}
