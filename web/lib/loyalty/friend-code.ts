/**
 * The code of the customer who invited this visitor, kept between the link
 * they opened (`/@handle/r/CODE`) and the moment they join (WHIT-1551).
 *
 * Kept per workspace, for 30 days, in this browser only. A friend rarely joins
 * on the page the link opens: they sign in first, or come back tomorrow, so the
 * join sends whatever is kept. Storage that is blocked or full is not an
 * error: the friend still joins, just without the code.
 *
 * The server decides everything else: a bad, expired or someone's own code is
 * refused there, and never stops anybody joining.
 */

const PREFIX = 'whity.friend-code.';
const DAYS = 30;
const DAY_MS = 86_400_000;

/** What a code may look like before it is kept or sent: letters, digits, spaces and dashes. */
export function tidyFriendCode(raw: string): string | null {
  const code = raw.trim().toUpperCase();
  return /^[A-Z0-9 -]{4,20}$/.test(code) ? code : null;
}

export function rememberFriendCode(handle: string, raw: string, now: number = Date.now()): string | null {
  const code = tidyFriendCode(raw);
  if (code === null) return null;
  try {
    window.localStorage.setItem(PREFIX + handle, JSON.stringify({ code, at: now }));
  } catch {
    // Private windows and blocked storage: the friend still joins.
  }
  return code;
}

export function friendCode(handle: string, now: number = Date.now()): string | null {
  try {
    const raw = window.localStorage.getItem(PREFIX + handle);
    if (raw === null) return null;
    const kept = JSON.parse(raw) as { code?: unknown; at?: unknown };
    if (typeof kept.code !== 'string' || typeof kept.at !== 'number' || now - kept.at > DAYS * DAY_MS) {
      window.localStorage.removeItem(PREFIX + handle);
      return null;
    }
    return tidyFriendCode(kept.code);
  } catch {
    return null;
  }
}

/** Once they joined, the code has done its work. */
export function forgetFriendCode(handle: string): void {
  try {
    window.localStorage.removeItem(PREFIX + handle);
  } catch {
    // Nothing kept, nothing to forget.
  }
}
