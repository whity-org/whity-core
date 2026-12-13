/**
 * Open a page of this site with a full load, for when the session has just
 * changed and the app should start again with it. A module so tests can mock
 * it: jsdom's `window.location` cannot be spied on. Paths only.
 */
export function openPage(path: string): void {
  if (!/^\/(?!\/)/.test(path)) {
    throw new Error(`Not a path on this site: ${path}`);
  }
  window.location.assign(path);
}
