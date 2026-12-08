import { backendUrl } from '@/lib/backend-url';
import { fetchBackend } from '@/lib/fetch-backend';
import {
  setClientIpHeaders,
  stripClientIpHeaders,
  trustedClientIp,
  trustedForwardedHost,
  trustedForwardedProto,
} from '@/lib/trusted-client-ip';

/**
 * Forward the data feed, `/odata/v1/...`, to the backend (WHIT-1470, design
 * section 43 §5.1). Power BI, Excel and Tableau read it at the workspace's own
 * address, which this app serves.
 *
 * Like `/mcp`, narrower than the `/api` proxy on purpose: the feed signs in
 * with a feed key in the Authorization header only, so the browser's cookies
 * are never forwarded and a page cannot ride a signed-in session into the
 * feed. The scheme the client used goes along, because the feed refuses plain
 * HTTP before it reads a key.
 */
const FORWARDED_REQUEST_HEADERS = ['authorization', 'accept', 'user-agent', 'odata-version', 'odata-maxversion'];

export async function forwardFeed(request: Request, upstreamPath: string): Promise<Response> {
  try {
    const url = new URL(request.url);
    const headers = new Headers();
    for (const name of FORWARDED_REQUEST_HEADERS) {
      const value = request.headers.get(name);
      if (value !== null) headers.set(name, value);
    }
    stripClientIpHeaders(headers);
    setClientIpHeaders(headers, trustedClientIp(request));
    const forwardedHost = trustedForwardedHost(request);
    if (forwardedHost) headers.set('X-Forwarded-Host', forwardedHost);
    headers.set('X-Forwarded-Proto', trustedForwardedProto(request));
    headers.set('Accept-Encoding', 'identity');

    const upstream = await fetchBackend(`${backendUrl()}${upstreamPath}${url.search}`, { method: 'GET', headers, redirect: 'manual' }, request.signal);
    const responseHeaders = new Headers(upstream.headers);
    responseHeaders.delete('transfer-encoding');
    responseHeaders.delete('content-encoding');
    responseHeaders.delete('set-cookie');

    return new Response(upstream.status === 304 ? null : upstream.body, {
      status: upstream.status,
      statusText: upstream.statusText,
      headers: responseHeaders,
    });
  } catch (error) {
    console.error('Feed proxy error:', error);
    return new Response(JSON.stringify({ error: { code: 'Unavailable', message: 'The feed could not be reached. Try again in a few minutes.' } }), {
      status: 502,
      headers: { 'Content-Type': 'application/json' },
    });
  }
}

/**
 * The feed's own shapes only: nothing, `$metadata`, a dataset, or a dataset's
 * `$count`. Nothing that could leave `/odata/v1`.
 */
export function isFeedSubpath(path: string[]): boolean {
  if (path.length === 0) return true;
  if (path.length === 1) return path[0] === '$metadata' || /^[A-Z][A-Za-z0-9]*$/.test(path[0]);
  return path.length === 2 && /^[A-Z][A-Za-z0-9]*$/.test(path[0]) && path[1] === '$count';
}
