/**
 * Sending one file with its progress (WHIT-2078). `fetch` can't say how much of a file
 * has gone, so this is an XMLHttpRequest, with the same rules as the app's API client:
 * the cookie, the header against forged requests, one shared renewal of a session that
 * ran out, and a failure noted for a problem report (its status only).
 */

import { noteFailed } from '@/lib/problem-reports/steps';
import { refreshSession } from '@/lib/session-refresh';

export interface SendOptions {
  /** The same for every try of one file, so a lost answer doesn't make a second copy. */
  id?: string;
  onProgress?: (share: number) => void;
  signal?: AbortSignal;
}

/** Why a file didn't arrive. `message` is for the person, in their language, when `why` is "refused". */
export class UploadProblem extends Error {
  constructor(
    /** unanswered: nothing came back at all. lost: the server answered, but not about this file. limited: too many for now. refused: this file isn't taken. */
    readonly why: 'unanswered' | 'lost' | 'limited' | 'refused' | 'cancelled',
    message = '',
    /** With "limited": when to go on, in seconds from now. */
    readonly retryAfter = 0,
  ) {
    super(message);
  }
}

export interface Answered {
  status: number;
  body: unknown;
  header: (name: string) => string | null;
}

/** A try stops when nothing has moved for this long, also while the answer is awaited: a line can hang without a word. */
export const STALLED_MS = 60_000;
const ASK_MS = 10_000;

/** Whether the server can be reached at all. A browser says "online" as long as it sees a router. */
export async function serverAnswers(): Promise<boolean> {
  const stop = new AbortController();
  const timer = setTimeout(() => stop.abort(), ASK_MS);
  try {
    await fetch('/api/health', { cache: 'no-store', credentials: 'omit', signal: stop.signal });

    // Whatever it says: something answered.
    return true;
  } catch {
    return false;
  } finally {
    clearTimeout(timer);
  }
}

export const newUploadId = (): string =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('');

function once(url: string, file: File, headers: Record<string, string>, { id, onProgress, signal }: SendOptions): Promise<Answered> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(new UploadProblem('cancelled'));
      return;
    }
    const request = new XMLHttpRequest();
    const stop = () => request.abort();
    let timer: ReturnType<typeof setTimeout> | undefined;
    const done = () => {
      clearTimeout(timer);
      signal?.removeEventListener('abort', stop);
    };
    const unanswered = () => {
      done();
      noteFailed('POST', null);
      reject(new UploadProblem('unanswered'));
    };
    const moved = () => {
      clearTimeout(timer);
      timer = setTimeout(() => {
        unanswered();
        request.abort();
      }, STALLED_MS);
    };
    let sent = 0;
    request.open('POST', url);
    request.withCredentials = true;
    request.setRequestHeader('Accept', 'application/json');
    request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    if (id !== undefined) request.setRequestHeader('X-Upload-Id', id);
    for (const [name, value] of Object.entries(headers)) request.setRequestHeader(name, value);
    request.upload.onprogress = (event) => {
      if (event.loaded > sent) moved();
      sent = Math.max(sent, event.loaded);
      if (event.lengthComputable && event.total > 0) onProgress?.(event.loaded / event.total);
    };
    request.upload.onload = moved;
    request.onprogress = moved;
    request.onload = () => {
      done();
      let body: unknown = null;
      try {
        body = JSON.parse(request.responseText);
      } catch {
        // A proxy's own page: the status says enough.
      }
      resolve({ status: request.status, body, header: (name) => request.getResponseHeader(name) });
    };
    request.onerror = unanswered;
    request.onabort = () => {
      done();
      reject(new UploadProblem('cancelled'));
    };
    signal?.addEventListener('abort', stop);
    const form = new FormData();
    form.append('file', file);
    moved();
    request.send(form);
  });
}

/** Sends a file and resolves with the server's answer, whatever it is. Rejects when there was none. */
export async function sendFile(url: string, file: File, options: SendOptions = {}, headers: Record<string, string> = {}): Promise<Answered> {
  let answer = await once(url, file, headers, options);
  if (answer.status === 401 && answer.header('X-Auth-Refusal') === null && (await Promise.race([refreshSession(), new Promise((resolve) => setTimeout(resolve, STALLED_MS))])) === 'renewed') {
    answer = await once(url, file, headers, options);
  }
  if (answer.status >= 400) noteFailed('POST', answer.status, answer.header('X-Error-Reference'));

  return answer;
}

/**
 * The problem an answer that isn't a success stands for. A session that ended, or a
 * server that is away, is not the file's fault: it can be sent again.
 */
export function problemOf(answer: Answered, refusal: () => string): UploadProblem {
  if (answer.status === 429) {
    const details = (answer.body as { details?: { retry_after?: unknown } } | null)?.details;
    const after = typeof details?.retry_after === 'number' ? details.retry_after : Number(answer.header('Retry-After'));

    return new UploadProblem('limited', '', Number.isFinite(after) && after > 0 ? after : 60);
  }

  return answer.status >= 500 || answer.status === 401 || answer.status === 408 ? new UploadProblem('lost') : new UploadProblem('refused', refusal());
}

/** What the server hands back for a file it took, or the problem to show. `refusal` words the server's "no". */
export function storedIn<T>(answer: Answered, refusal: (body: unknown) => string): T {
  const stored = (answer.body as { data?: T } | null)?.data;
  if (answer.status >= 200 && answer.status < 300 && stored !== undefined) return stored;
  throw problemOf(answer, () => refusal(answer.body));
}
