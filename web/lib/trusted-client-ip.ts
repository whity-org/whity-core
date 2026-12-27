import { createHmac } from 'node:crypto';

/**
 * Trusted client-IP derivation for the API proxy (WC-b19ff21a).
 *
 * The Next.js API proxy is the platform's single trusted front door to the
 * backend. To give the backend a client IP it can trust for rate limiting and
 * audit, the proxy derives the real client IP HERE and forwards it in an
 * internal header ({@link CLIENT_IP_HEADER}); the backend trusts only that
 * header and ignores raw client-supplied `X-Forwarded-For` / `X-Real-IP`.
 *
 * ## Why the Nth-from-the-right entry
 *
 * `X-Forwarded-For` reads left→right as `client, proxy1, proxy2, …`, where each
 * proxy APPENDS the address it received the connection from. The RIGHTMOST
 * entries are therefore written by infrastructure we control and cannot be
 * forged by the client; the leftmost entries are client-claimed and spoofable.
 * With `hops` trusted proxies in front of this app, the real client is the
 * `hops`-th entry counting from the right — anything an attacker prepends only
 * lands further left and is ignored.
 *
 * ## TRUSTED_PROXY_HOPS (operator contract)
 *
 * `hops` comes from the `TRUSTED_PROXY_HOPS` env var and MUST match the number
 * of trusted proxies between the public internet and this Next.js app:
 *   - `1` — one reverse proxy / ingress / cloud LB in front (the common case).
 *   - `2` — e.g. CDN → LB → app.
 *   - `0` (DEFAULT) — trust nothing from `X-Forwarded-For`; returns null, so no
 *     (spoofable) client IP is propagated. This is the FAIL-SAFE default: per-IP
 *     rate limiting and audit IPs are simply absent until an operator who knows
 *     their topology opts in by setting a correct hop count. Setting it too low
 *     would trust a client-claimed entry (spoofable); too high yields null.
 *
 * NOTE — Next.js does NOT sanitize `X-Forwarded-For`: it forwards a
 * client-supplied header through unchanged (verified on the real path). So
 * `hops` counts appending proxies IN FRONT OF Next.js, not Next.js itself. A
 * value `≥ 1` is safe only when such a proxy appends the connecting peer (nginx
 * `proxy_add_x_forwarded_for`, AWS ALB, …); with nothing in front, keep `0`.
 */
export const CLIENT_IP_HEADER = 'x-whity-client-ip';

/**
 * Proves to the backend that this proxy set {@link CLIENT_IP_HEADER}
 * (#2386, READINESS CE-4). `v1=<unix time>.<hex HMAC-SHA256 of "v1\n<time>\n<ip>">`
 * under `WHITY_CLIENT_IP_SECRET`, the same secret the backend holds; see
 * src/Core/RateLimit/ClientIp.php. Without the secret nothing is signed.
 */
export const CLIENT_IP_SIGNATURE_HEADER = 'x-whity-client-ip-signature';

/** Shorter than this and the backend treats the secret as unset, so this does too. */
const MIN_SECRET_LENGTH = 32;

/** The signature header value for an IP at a time, or null without a usable secret. */
export function signClientIp(ip: string, secret: string | undefined = process.env.WHITY_CLIENT_IP_SECRET, time: number = Math.floor(Date.now() / 1000)): string | null {
  const key = secret?.trim() ?? '';
  if (key.length < MIN_SECRET_LENGTH) return null;
  return `v1=${time}.${createHmac('sha256', key).update(`v1\n${time}\n${ip}`).digest('hex')}`;
}

/** Set the trusted client IP on a forwarded request, signed when the secret is set. */
export function setClientIpHeaders(headers: Headers, ip: string | null): void {
  if (!ip) return;
  headers.set(CLIENT_IP_HEADER, ip);
  const signature = signClientIp(ip);
  if (signature !== null) headers.set(CLIENT_IP_SIGNATURE_HEADER, signature);
}

/**
 * The visitor's trusted address (and its signature) for a request this app
 * makes to the backend while it answers that visitor. Without it the backend
 * counts every visitor's page under this app's one address, and they all share
 * one allowance. Empty when the address isn't known.
 */
export function visitorAddressHeaders(from: { get(name: string): string | null }): Record<string, string> {
  const headers = new Headers();
  setClientIpHeaders(headers, trustedClientIpFrom(from));
  return Object.fromEntries(headers.entries());
}

/** IPv6 textual maximum; also the backend audit column width. */
const MAX_IP_LENGTH = 45;

/**
 * Read the configured number of trusted proxy hops from the environment.
 * Non-numeric / negative values collapse to 0 (fail-safe: no trusted IP).
 */
export function trustedProxyHops(): number {
  const raw = process.env.TRUSTED_PROXY_HOPS;
  const hops = raw === undefined ? 0 : Number.parseInt(raw, 10);
  return Number.isInteger(hops) && hops > 0 ? hops : 0;
}

/**
 * Derive the trusted client IP from an incoming request's `X-Forwarded-For`.
 *
 * Returns null when no trustworthy IP can be determined (hops disabled, header
 * absent, or not enough entries for the configured hop count). The result is
 * capped at {@link MAX_IP_LENGTH}.
 *
 * @param request The incoming request to the Next.js proxy.
 * @param hops    Trusted proxy hop count; defaults to {@link trustedProxyHops}.
 */
/**
 * Strip every client-suppliable client-IP header from a to-be-forwarded header
 * set, so the backend sees ONLY the trusted {@link CLIENT_IP_HEADER} the proxy
 * sets itself.
 *
 * Removes the raw forwarding headers (`X-Forwarded-For`, `X-Real-IP`,
 * `Forwarded`), any inbound copy of the internal header, AND — critically — any
 * header whose name contains an underscore. PHP/FrankenPHP folds `-` and `_`
 * onto the SAME `$_SERVER['HTTP_*']` key, so a client-supplied
 * `X_Whity_Client_Ip` would otherwise collide with the trusted
 * `X-Whity-Client-Ip` and re-open spoofing regardless of the runtime's
 * patch level (the header-smuggling CVE class). Standard HTTP headers use
 * hyphens, so dropping underscore-named headers is safe defense-in-depth.
 */
export function stripClientIpHeaders(headers: Headers): void {
  for (const name of [...headers.keys()]) {
    if (name.includes('_')) {
      headers.delete(name);
    }
  }
  headers.delete(CLIENT_IP_HEADER);
  headers.delete(CLIENT_IP_SIGNATURE_HEADER);
  headers.delete('x-forwarded-for');
  headers.delete('x-real-ip');
  headers.delete('forwarded');
  // WHIT-1287 (#2195): the proxy sets this itself, from trustedForwardedHost().
  headers.delete('x-forwarded-host');
}

export function trustedClientIp(request: Request, hops: number = trustedProxyHops()): string | null {
  return trustedClientIpFrom(request.headers, hops);
}

/** {@link trustedClientIp} for a header set alone, as `headers()` from `next/headers` gives. */
export function trustedClientIpFrom(
  headers: { get(name: string): string | null },
  hops: number = trustedProxyHops(),
): string | null {
  if (hops < 1) {
    return null;
  }

  const forwardedFor = headers.get('x-forwarded-for');
  if (!forwardedFor) {
    return null;
  }

  const parts = forwardedFor
    .split(',')
    .map(part => part.trim())
    .filter(part => part.length > 0);

  const index = parts.length - hops;
  if (index < 0 || index >= parts.length) {
    return null;
  }

  const ip = parts[index];
  return ip ? ip.slice(0, MAX_IP_LENGTH) : null;
}

/**
 * The host the browser asked for, for the backend's `X-Forwarded-Host`
 * (WHIT-1287, #2195).
 *
 * The backend picks a workspace by host (custom domains, branding, SSO,
 * public booking and chat) and reads `X-Forwarded-Host` first. This proxy
 * replaces `Host` with the backend's own, so it must say which host the
 * browser used, and it must not pass on one the browser made up.
 *
 * With no trusted proxy in front (`hops` 0), that is the `Host` this app
 * received. With trusted proxies in front, it is the last `X-Forwarded-Host`
 * value, the one the nearest of them wrote, as for `X-Forwarded-For`; `Host`
 * when they sent none. Anything that isn't a plain host name or address with
 * an optional port gives null, and no `X-Forwarded-Host` is sent.
 */
export function trustedForwardedHost(request: Request, hops: number = trustedProxyHops()): string | null {
  return trustedForwardedHostFrom(request.headers, hops);
}

/**
 * {@link trustedForwardedHost} for a header set alone, such as the one
 * `headers()` from `next/headers` gives a server component. The server-side
 * fetches for branding, theme, UI preferences and share cards use it, so a
 * browser can't pick another workspace's answer for the page it is shown by
 * sending its own `X-Forwarded-Host` (WHIT-1295, #2195).
 */
export function trustedForwardedHostFrom(
  headers: { get(name: string): string | null },
  hops: number = trustedProxyHops(),
): string | null {
  let host = headers.get('host');
  if (hops > 0) {
    const forwarded = (headers.get('x-forwarded-host') ?? '')
      .split(',')
      .map(part => part.trim())
      .filter(part => part.length > 0);
    if (forwarded.length > 0) {
      host = forwarded[forwarded.length - 1] ?? null;
    }
  }
  if (!host) {
    return null;
  }
  host = host.trim().toLowerCase();

  return host.length <= 260 && /^(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(:\d{1,5})?$/.test(host) ? host : null;
}

/**
 * The scheme the client used, `https` or `http` (WHIT-1470). The data feed
 * answers over HTTPS only, and behind this app the backend only ever sees
 * plain HTTP, so the forwarder states what the client used.
 *
 * With no trusted proxy in front (`hops` 0) it is this request's own scheme.
 * With trusted proxies in front, it is the last `X-Forwarded-Proto` value, the
 * one the nearest of them wrote; the request's scheme when they sent none.
 */
export function trustedForwardedProto(request: Request, hops: number = trustedProxyHops()): 'https' | 'http' {
  let proto = new URL(request.url).protocol.replace(':', '');
  if (hops > 0) {
    const forwarded = (request.headers.get('x-forwarded-proto') ?? '')
      .split(',')
      .map(part => part.trim().toLowerCase())
      .filter(part => part.length > 0);
    if (forwarded.length > 0) {
      proto = forwarded[forwarded.length - 1] ?? proto;
    }
  }

  return proto === 'https' ? 'https' : 'http';
}
