/**
 * "You left {workspace}" on the sign-in page (WHIT-1366): leaving the only
 * workspace signs the person out, so the page they land on says what happened.
 *
 * Kept in this tab only, for a few minutes, and not taken on reading: the
 * sign-out and the page load that follows may each show the page once.
 */

const KEY = 'whity.workspaces.left';
const FRESH_MS = 5 * 60 * 1000;

export function rememberLeftWorkspace(name: string): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify({ name, at: Date.now() }));
  } catch {
    // Storage off: the sign-in page simply says nothing about it.
  }
}

/** The name of the workspace just left, or null. */
export function leftWorkspace(): string | null {
  try {
    const kept = JSON.parse(window.sessionStorage.getItem(KEY) ?? 'null') as { name?: unknown; at?: unknown } | null;
    return typeof kept?.name === 'string' && typeof kept.at === 'number' && Date.now() - kept.at < FRESH_MS ? kept.name : null;
  } catch {
    return null;
  }
}

export function forgetLeftWorkspace(): void {
  try {
    window.sessionStorage.removeItem(KEY);
  } catch {
    // Nothing was kept then.
  }
}
