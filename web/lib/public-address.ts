import { trustedForwardedHostFrom, trustedProxyHops } from '@/lib/trusted-client-ip';

/**
 * The address the visitor used for this app, such as `https://app.example.com`.
 *
 * Next.js needs it to write full addresses into a page: the main address a
 * search engine should keep (canonical), and the picture in a link preview.
 * Without it, Next.js writes `http://localhost:3000`.
 *
 * The host follows the same trust rule as everywhere else. The scheme is the
 * last `X-Forwarded-Proto` value, which Next.js fills in itself when no proxy
 * sent one. Null when the host isn't a plain host name or address.
 */
export function publicAddressFrom(
  headers: { get(name: string): string | null },
  hops: number = trustedProxyHops(),
): URL | null {
  const host = trustedForwardedHostFrom(headers, hops);
  if (host === null) {
    return null;
  }
  const proto = (headers.get('x-forwarded-proto') ?? '').split(',').pop()?.trim().toLowerCase();
  const address = `${proto === 'https' ? 'https' : 'http'}://${host}`;

  return URL.canParse(address) ? new URL(address) : null;
}
