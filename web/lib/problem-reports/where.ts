/** Which workspace a problem on this page goes to (WHIT-2180). */

export interface PublicPage {
  /** As the server knows it: `PublicPageWorkspace`. */
  page: string;
  key: string;
}

/** The pages a stranger opens for one workspace, by the code or the handle in their address. */
const PAGES: readonly (readonly [RegExp, string])[] = [
  [/^\/f\/([^/]+)$/, 'form'],
  [/^\/verify\/([^/]+)$/, 'verify'],
  [/^\/booking\/offer\/([^/]+)$/, 'waitlist-offer'],
  [/^\/booking\/([^/]+)$/, 'manage-booking'],
  [/^\/quote\/([^/]+)$/, 'quote'],
  [/^\/proposal\/([^/]+)$/, 'proposal'],
  [/^\/proposal-scope\/([^/]+)$/, 'proposal-scope'],
  [/^\/proposal-questions\/([^/]+)$/, 'proposal-questions'],
  [/^\/book\/([^/]+)(?:\/embed)?$/, 'booking'],
  [/^\/menu\/([^/]+)$/, 'menu'],
  [/^\/chat\/([^/]+)$/, 'chat'],
  [/^\/join\/(?!confirm$)([^/]+)$/, 'join'],
  [/^\/(?:w\/|@|%40)([^/]+)(?!\/sell$)(?:\/.*)?$/, 'customer-area'],
];

export function publicPageOf(pathname: string): PublicPage | null {
  const path = pathname.length > 1 ? pathname.replace(/\/$/, '') : pathname;
  for (const [pattern, page] of PAGES) {
    const key = pattern.exec(path)?.[1];
    if (key === undefined) continue;
    const bare = key.replace(/^(?:@|%40)/, '');
    return /^[A-Za-z0-9_-]{1,255}$/.test(bare) ? { page, key: bare } : null;
  }
  return null;
}
