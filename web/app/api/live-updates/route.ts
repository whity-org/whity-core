import { backendUrl } from '@/lib/backend-url';
import { setClientIpHeaders, trustedClientIp, trustedForwardedHost } from '@/lib/trusted-client-ip';

/**
 * `GET /api/live-updates` — an open line that says when one of the reader's chats
 * changed (design section 47 §4, WC.1, WHIT-1495).
 *
 * Its own route rather than the `/api` proxy, which reads a whole answer before
 * passing it on. This server asks the API for the reader's short-lived listening
 * token and opens the hub with it, so the token never reaches a page and the
 * hub needs no public address. Any answer but 200 tells the browser to keep
 * polling.
 *
 * Under `/api` because the session cookies are only sent there. A same-origin
 * setup that sends `/api` straight to the backend routes this one path here
 * (docs/wiki/Same-Origin-Setup.md); without that, chat polls.
 */
export const dynamic = 'force-dynamic';

/** Said by the server alone, on the reader's own topic, when they may not come in any more (`RealtimeHub::endLine()`). */
const ENDED = /(^|\n)data: ?\{"access":"ended"\}\r?\n/;

/** The hub's events, until the reader's access ends: then the line closes, here and at the hub. */
function untilEnded(events: ReadableStream<Uint8Array>): ReadableStream<Uint8Array> {
  const decoder = new TextDecoder();
  let tail = '';
  return events.pipeThrough(
    new TransformStream<Uint8Array, Uint8Array>({
      transform(chunk, line) {
        const text = tail + decoder.decode(chunk, { stream: true });
        if (ENDED.test(text)) {
          line.terminate();
          return;
        }
        // An event can arrive in two pieces.
        tail = text.slice(-64);
        line.enqueue(chunk);
      },
    })
  );
}

const unavailable = (status: number) => new Response(null, { status, headers: { 'Cache-Control': 'no-store' } });

export async function GET(request: Request): Promise<Response> {
  try {
    const headers = new Headers({ Accept: 'application/json', 'Accept-Encoding': 'identity', 'X-Requested-With': 'XMLHttpRequest' });
    const cookie = request.headers.get('cookie');
    if (cookie) headers.set('Cookie', cookie);
    setClientIpHeaders(headers, trustedClientIp(request));
    const forwardedHost = trustedForwardedHost(request);
    if (forwardedHost) headers.set('X-Forwarded-Host', forwardedHost);

    const allowed = await fetch(`${backendUrl()}/api/v1/chat/live`, { headers, redirect: 'manual', cache: 'no-store', signal: request.signal });
    if (!allowed.ok) return unavailable(allowed.status === 401 || allowed.status === 403 ? allowed.status : 503);
    const { data } = (await allowed.json()) as { data: { token: string; topics: string[] } };

    const query = data.topics.map((topic) => `match=${encodeURIComponent(topic)}`).join('&');
    const hub = await fetch(`${backendUrl()}/.well-known/mercure?${query}`, {
      headers: { Accept: 'text/event-stream', 'Accept-Encoding': 'identity', Authorization: `Bearer ${data.token}` },
      redirect: 'manual',
      cache: 'no-store',
      // The reader left: the hub's side closes too.
      signal: request.signal,
    });
    if (!hub.ok || hub.body === null || !hub.headers.get('content-type')?.includes('text/event-stream')) {
      await hub.body?.cancel().catch(() => undefined);
      return unavailable(503);
    }

    return new Response(untilEnded(hub.body), {
      headers: {
        'Content-Type': 'text/event-stream',
        // Nothing on the way may hold events back to compress or batch them.
        'Cache-Control': 'no-cache, no-transform',
        'X-Accel-Buffering': 'no',
      },
    });
  } catch {
    return unavailable(503);
  }
}
