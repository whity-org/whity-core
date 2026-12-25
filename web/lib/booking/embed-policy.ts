import { backendUrl } from '@/lib/backend-url';
import { visitorAddressHeaders } from '@/lib/trusted-client-ip';

/**
 * Who may show a workspace's booking page in their own pages (WHIT-1445,
 * design section 39 §9.1, AP.24): the `frame-ancestors` of
 * `/book/{workspace}/embed`, from the sites the workspace lists in
 * Settings › Calendar › Your website.
 *
 * Read from the backend's public `GET /api/v1/public/booking/{workspace}/embed`
 * and kept for EMBED_TTL_MS per workspace. When the backend can't be asked or
 * refuses, the last list it gave is used, for EMBED_KEEP_MS at most, and the
 * failure itself is never kept: one visitor over their limit changes nothing
 * for the next. Fails closed otherwise: with no such list, or an answer that
 * isn't a list of https origins, the page may be framed by nobody (`'none'`).
 */
export const EMBED_TTL_MS = 60_000;
export const EMBED_KEEP_MS = 3_600_000;
const FETCH_TIMEOUT_MS = 2_000;
const NOBODY = "'none'";
const ORIGIN = /^https:\/\/[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+(?::\d{1,5})?$/;

const cache = new Map<string, { value: string; at: number }>();

/** The path with its percent-escapes read, or as it is when they can't be. */
function decoded(pathname: string): string {
  try {
    return decodeURIComponent(pathname);
  } catch {
    return pathname;
  }
}

/**
 * Whether a path is a booking widget's page, whatever stands for the
 * workspace: every address next.config.ts leaves its framing headers off.
 */
export function isEmbedPage(pathname: string): boolean {
  const page = /^\/book\/[^/]+\/embed\/?$/i;
  return page.test(pathname) || page.test(decoded(pathname));
}

/**
 * `/book/example-bakery/embed` → `example-bakery`; null for any other path.
 * The name is read as the backend reads it, so `/book/Example-Bakery/embed`
 * is the same workspace's page and has the same list.
 */
export function embedWorkspace(pathname: string): string | null {
  const match = /^\/book\/([a-z0-9][a-z0-9-]{0,254})\/embed\/?$/i.exec(decoded(pathname));
  return match === null ? null : match[1].toLowerCase();
}

/**
 * The source list as the backend gave it, kept only when every entry is an
 * https origin; anything else is `'none'`.
 */
export function cleanAncestors(raw: unknown): string {
  if (typeof raw !== 'string') return NOBODY;
  const value = raw.trim();
  if (value === NOBODY) return NOBODY;
  const origins = value.split(/\s+/).filter((o) => o !== '');
  if (origins.length === 0 || origins.length > 10 || !origins.every((o) => ORIGIN.test(o))) return NOBODY;
  return origins.join(' ');
}

/** `visitor`: the headers of the request being answered, for the visitor's own address. */
export async function frameAncestorsFor(workspace: string, visitor: { get(name: string): string | null }): Promise<string> {
  const hit = cache.get(workspace);
  if (hit !== undefined && Date.now() - hit.at < EMBED_TTL_MS) return hit.value;
  const last = hit !== undefined && Date.now() - hit.at < EMBED_KEEP_MS ? hit.value : NOBODY;
  let value = NOBODY;
  try {
    const response = await fetch(`${backendUrl()}/api/v1/public/booking/${encodeURIComponent(workspace)}/embed`, {
      signal: AbortSignal.timeout(FETCH_TIMEOUT_MS),
      cache: 'no-store',
      headers: visitorAddressHeaders(visitor),
    });
    if (!response.ok) return last;
    const body = (await response.json()) as { data?: { frame_ancestors?: unknown } };
    value = cleanAncestors(body.data?.frame_ancestors);
  } catch {
    return last;
  }
  if (cache.size > 500) cache.clear();
  cache.set(workspace, { value, at: Date.now() });
  return value;
}

/** Test seam: forget what was read. */
export function resetEmbedPolicyCache(): void {
  cache.clear();
}
