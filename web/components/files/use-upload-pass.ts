'use client';

/**
 * Files on a page with a bot check (WHIT-2078). The check's token works once, and a
 * question can take twenty files: the first file goes with the token and brings back a
 * pass for the others. Until then the others wait. The pass is kept in this page's
 * memory only, and lasts an hour; after that the next file asks with a new token.
 */

import { useCallback, useLayoutEffect, useRef } from 'react';
import { serverAnswers, UploadProblem, type Answered } from '@/lib/files/upload';

const PASS = 'X-Upload-Pass';
/** The check may ask the person something, so this is their time, not a machine's. */
const TOKEN_WAIT_MS = 60_000;

const notAPerson = (answer: Answered): boolean =>
  answer.status === 422 && (answer.body as { details?: { bot_token?: unknown } } | null)?.details?.bot_token !== undefined;

export function useUploadPass(token: string | null, spent: () => void) {
  const now = useRef({ token, spent });
  useLayoutEffect(() => {
    now.current = { token, spent };
  });
  const pass = useRef<string | null>(null);
  const first = useRef<Promise<void>>(Promise.resolve());

  /** The check's token, once there is one. Null when it takes too long. */
  const tokenReady = useCallback(async (wait = TOKEN_WAIT_MS, signal?: AbortSignal): Promise<string | null> => {
    for (const until = Date.now() + wait; now.current.token === null && signal?.aborted !== true && Date.now() < until; ) {
      await new Promise((resolve) => setTimeout(resolve, 200));
    }

    return now.current.token;
  }, []);

  const send = useCallback(
    async (run: (headers: Record<string, string>) => Promise<Answered>, signal?: AbortSignal): Promise<Answered> => {
      const withPass = async (): Promise<Answered | null> => {
        if (pass.current === null) return null;
        const answer = await run({ [PASS]: pass.current });
        if (!notAPerson(answer)) return answer;
        pass.current = null;

        return null;
      };
      const quick = await withPass();
      if (quick !== null) return quick;

      const before = first.current;
      let done: () => void = () => undefined;
      first.current = new Promise((resolve) => {
        done = resolve;
      });
      await before;
      try {
        const after = await withPass();
        if (after !== null) return after;
        const ready = await tokenReady(TOKEN_WAIT_MS, signal);
        if (ready === null) {
          if (signal?.aborted === true) throw new UploadProblem('cancelled');
          // The check needs the line too, so it may be the line that is missing.
          throw new UploadProblem((await serverAnswers()) ? 'lost' : 'unanswered');
        }
        try {
          const answer = await run({ 'X-Bot-Token': ready });
          pass.current = answer.header(PASS) ?? pass.current;

          return answer;
        } finally {
          // Used, whatever came of it: the send needs a new one.
          now.current.token = null;
          now.current.spent();
        }
      } finally {
        done();
      }
    },
    [tokenReady]
  );

  return { send, tokenReady };
}
