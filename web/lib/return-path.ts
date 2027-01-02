/**
 * The page a signed-out person asked for, to open once they are signed in
 * (WHIT-2342). It travels as `/login?next=<path>`.
 *
 * The same rule as the server's `src/Core/Http/ReturnPath.php`, which a sign-in
 * through a provider goes by. Both are tested against
 * `tests/fixtures/return-paths.json`; change them together.
 */

const MAX_LENGTH = 500;

/** First parts of an address that act, lead back to signing in, or are no page. */
const CLOSED = new Set([
  'login', 'logout', 'sign-out', 'signout', 'operator-sign-in', 'register', 'forgot-password',
  'reset-password', 'account-recovery', 'verify-email', 'accept-invitation', 'join', 'welcome', 'onboarding',
  'api', 'mcp', 'odata', '_next', '_whity', '.well-known', 'web-build', 'csp-report', 'plugin-assets',
  'app-icon', 'push-icon', 'stop-reminders', 'sw.js', 'manifest.webmanifest', 'openapi.json',
]);

const SECRET = /[?&#](?:[a-z_]*token|code|[a-z_]*secret|password|otp|signature|api_?key)=/i;

/** `value` when it is a plain page on this site, else null. */
export function safeReturnPath(value: string | null | undefined): string | null {
  if (
    typeof value !== 'string' ||
    value.length > MAX_LENGTH ||
    !/^\/[\x21-\x5B\x5D-\x7E]*$/.test(value) ||
    /%(?![0-9a-f]{2})|%[01][0-9a-f]|%7f/i.test(value) ||
    SECRET.test(value)
  ) {
    return null;
  }
  const path = value.split(/[?#]/, 1)[0];
  if (/\/\/|\/\.{1,2}(?:\/|$)|%(?:2f|5c|2e|25)/i.test(path)) return null;
  const first = path.split('/')[1].toLowerCase();

  return first === '' || first.includes('%') || CLOSED.has(first) ? null : value;
}

/** The sign-in page, coming back to `path` when it may be kept. Home needs no keeping. */
export function signInHref(path: string, homePath: string): string {
  const next = safeReturnPath(path);

  return next === null || next === homePath || next === '/dashboard' ? '/login' : `/login?next=${encodeURIComponent(next)}`;
}

/**
 * Somebody who signed out is done with the page they were on, and the next
 * person at this screen has no business with it. Held for this tab only, until
 * somebody signs in.
 */
let signedOut = false;

export function rememberSignedOut(value: boolean): void {
  signedOut = value;
}

export function hasSignedOut(): boolean {
  return signedOut;
}
