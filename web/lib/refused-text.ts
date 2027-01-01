/**
 * Why the server refused, in the reader's language (#3480).
 *
 * The server's sentence is English. When it also sends a fixed `code` (or
 * `reason`) in `details`, the screen's own words for that code win. English
 * readers keep the server's sentence, which can hold more, such as the amounts.
 * A code nobody has words for yet shows that sentence too: English beats nothing.
 *
 * Two answers carry no code. One names the permission that is missing, and is
 * worded as `not_allowed`. The other is a crash (`status` 500 or more), whose
 * sentence only says that it didn’t work: the screen’s own `fallback` says that.
 */
export function refusedText(
  answer: unknown,
  language: string | null,
  words: Readonly<Record<string, string>>,
  fallback: string,
  status = 0
): string {
  const body = (answer ?? {}) as {
    error?: unknown;
    required?: unknown;
    details?: { code?: unknown; reason?: unknown; required?: unknown } | null;
  };
  const named = body.details?.code ?? body.details?.reason;
  const permission = body.required ?? body.details?.required;
  const code = named ?? (typeof permission === 'string' ? 'not_allowed' : undefined);
  const own = typeof code === 'string' && Object.hasOwn(words, code) ? words[code] : undefined;
  const server = typeof body.error === 'string' && body.error !== '' ? body.error : fallback;

  if (language === 'en') return server;
  return own ?? (status >= 500 && code === undefined ? fallback : server);
}

/**
 * The answer only when it says why by a code or a missing permission. For a screen
 * whose own sentence reads better than an English one nobody has words for.
 */
export function codedAnswer(answer: unknown): unknown {
  const body = (answer ?? {}) as { required?: unknown; details?: { code?: unknown; reason?: unknown; required?: unknown } | null };
  return [body.required, body.details?.code, body.details?.reason, body.details?.required].some((why) => typeof why === 'string') ? answer : undefined;
}

/** A refused request, with the server's whole answer for the screen to word. */
export class RefusedAnswer extends Error {
  constructor(
    message: string,
    public readonly answer: unknown
  ) {
    super(message);
    this.name = 'RefusedAnswer';
  }
}
