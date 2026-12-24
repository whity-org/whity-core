/**
 * Errors in the browser, for the operator's error list (WHIT-1765).
 *
 * What is sent: the kind of error, the places in our own scripts, and the page as a
 * pattern ("/forms/[id]"). Never the error's message, which can quote what the person
 * typed, and never the address, which can hold a token.
 */
import { api } from '@/lib/api/client';
import { LOOK_COOKIE } from '@/lib/look-cookie';
import { send } from '@/lib/look-jobs';

type Params = Record<string, string | string[] | undefined>;

const MAX_PER_VISIT = 5;
const MAX_CALLS = 10;

let page = '/';
const sent = new Set<string>();

function decoded(part: string): string {
  try {
    return decodeURIComponent(part);
  } catch {
    return part;
  }
}

/** "/forms/12" with { id: '12' } is "/forms/[id]". */
export function pagePattern(pathname: string, params: Params): string {
  const names = new Map<string, string>();
  for (const [name, value] of Object.entries(params)) {
    for (const part of Array.isArray(value) ? value : [value]) {
      if (part !== undefined) names.set(decoded(part), Array.isArray(value) ? `[...${name}]` : `[${name}]`);
    }
  }
  const parts = pathname.split('/').map((part) => names.get(decoded(part)) ?? part);

  return parts.filter((part, i) => !part.startsWith('[...') || part !== parts[i - 1]).join('/');
}

/** Remembered, because the page that shows an error may stand outside the router. */
export function rememberPage(pathname: string, params: Params): void {
  page = pagePattern(pathname, params);
}

/** The places in our own scripts, nearest first. An extension's or another site's are left out. */
function callsOf(stack: string): string[] {
  const calls: string[] = [];
  for (const line of stack.split('\n')) {
    const at = /(https?:\/\/[^\s]+?):(\d+):(\d+)\)?$/.exec(line.trim());
    if (at === null) continue;
    try {
      const url = new URL(at[1]);
      if (url.origin === window.location.origin && url.pathname.endsWith('.js')) {
        calls.push(`${decoded(url.pathname)}:${at[2]}:${at[3]}`);
      }
    } catch {
      // Not an address we can read.
    }
    if (calls.length === MAX_CALLS) break;
  }

  return calls;
}

export function reportBrowserError(error: unknown): void {
  try {
    // A lost connection or a page left halfway is not a fault of ours.
    if (!(error instanceof Error) || error.name === 'AbortError' || !navigator.onLine) return;
    const calls = callsOf(error.stack ?? '');
    if (calls.length === 0) return;
    const key = `${error.name} ${calls[0]} ${page}`;
    if (sent.has(key) || sent.size >= MAX_PER_VISIT) return;
    sent.add(key);

    // WHIT-1819: a look that breaks more often shows in the comparison. The report itself stays without a person.
    if (document.cookie.includes(`${LOOK_COOKIE}=`)) void send({ event: 'error' });
    const react = /^Minified React error #(\d{1,4});/.exec(error.message);
    void api
      .POST('/api/v1/public/browser-errors', {
        body: { kind: error.name, page, calls, ...(react ? { react: Number(react[1]) } : {}) },
        credentials: 'omit',
        keepalive: true,
      })
      .catch(() => undefined);
  } catch {
    // Reporting a fault must never cause one.
  }
}
