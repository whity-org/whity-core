/**
 * Why the server refused, in the reader's language (#3480).
 *
 * The server's sentence is English. When it also sends a fixed `code` (or
 * `reason`) in `details`, the screen's own words for that code win. English
 * readers keep the server's sentence, which can hold more, such as the amounts.
 * A code nobody has words for yet shows that sentence too: English beats nothing.
 */
export function refusedText(
  answer: unknown,
  language: string | null,
  words: Readonly<Record<string, string>>,
  fallback: string
): string {
  const body = (answer ?? {}) as { error?: unknown; details?: { code?: unknown; reason?: unknown } | null };
  const code = body.details?.code ?? body.details?.reason;
  const own = typeof code === 'string' && Object.hasOwn(words, code) ? words[code] : undefined;
  const server = typeof body.error === 'string' && body.error !== '' ? body.error : fallback;

  return language === 'en' ? server : (own ?? server);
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
