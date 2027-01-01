import 'server-only';
import { cache } from 'react';
import { cookies, headers } from 'next/headers';
import { LOOK_COOKIE, type Look } from './look-cookie';
import { backendUrl } from '@/lib/backend-url';
import { trustedForwardedHostFrom, visitorAddressHeaders } from '@/lib/trusted-client-ip';
import { brandThemeCss } from '@/lib/brand-theme-css';
import { DEFAULT_HOME_PATH, parseBackToProduct, safeHomePath, type BackToProduct } from '@/lib/home-path';
import { parseOperatorCredit, type OperatorCredit } from '@/lib/operator-credit';
import { parseLogoWideSize, type LogoWideSize } from '@/lib/logo-size';
import { parseProductName } from '@/lib/product-name';
import { parseSkin, parseTokens, skinStyleCss, type ThemeTokens } from '@/lib/skin';
import type { SkinPayload } from '@whity/plugin-sdk/skin';

export type Branding = {
  siteName: string;
  logoWideUrl: string | null;
  logoSquareUrl: string | null;
  faviconUrl: string | null;
  /** Whether public pages show "Built on Whity"; false when the plan removes it (WHIT-932). */
  builtOnWhity: boolean;
  /** WHIT-2180: this address is a workspace's own site, so its sign-in page belongs to that workspace. */
  workspaceSite?: boolean;
  /** What that workspace calls itself there, whoever is signed in; `siteName` may be another's or the installation's. */
  workspaceSiteName?: string | null;
  /**
   * The workspace's currency (CU.4), an ISO code: what Money shows and new
   * amounts start in when a screen has no row of its own. Absent means USD.
   */
  currency?: string;
  /** #2386: where people land after signing in and where home links go. */
  homePath?: string;
  /** #2386: the sidebar's link back to the product Whity runs beside. */
  backToProduct?: BackToProduct | null;
  /** The operator's credit beside "Built on Whity", or null for none. */
  credit?: OperatorCredit | null;
  /** WHIT-1553: the logos for dark mode; absent or null shows the light one. */
  logoWideDarkUrl?: string | null;
  logoSquareDarkUrl?: string | null;
  /** WHIT-1553: how tall the wide logo shows on sign-in. */
  logoWideSize?: LogoWideSize;
  /** PI.1: the installation's product name, what `{product}` reads. Absent means Whity. */
  productName?: string;
  /** WHIT-1722: the skin in use, or null for Whity's own look. */
  skin?: SkinPayload | null;
  /** WHIT-1819: the person's look while the operator compares two; absent otherwise. */
  look?: Look | null;
  /** WHIT-1722: the theme's values as data, for a plugin screen's `host.skin`. */
  tokens?: ThemeTokens;
};


const FALLBACK: Branding = {
  siteName: 'Whity',
  logoWideUrl: null,
  logoSquareUrl: null,
  faviconUrl: null,
  builtOnWhity: true,
  homePath: DEFAULT_HOME_PATH,
  backToProduct: null,
  credit: null,
};

/**
 * The raw `GET /api/v1/branding` body, fetched server-side once per request.
 * Forwards the request host (so the backend host-resolver can pick the tenant
 * pre-auth) and the auth cookie (so an authenticated request resolves to the
 * JWT tenant). React.cache dedupes the call between generateMetadata, the
 * layout body and getBrandThemeCss within one request.
 */
export const fetchBranding = cache(async (): Promise<Record<string, unknown> | null> => {
  try {
    const h = await headers();
    const sent = (await cookies()).getAll();
    const cookieHeader = sent.map((c) => `${c.name}=${c.value}`).join('; ');
    // WHIT-1819: the session stays with the browser, so the look it had last says how to draw this page.
    const look = sent.find((c) => c.name === LOOK_COOKIE)?.value;
    // Never the browser's own X-Forwarded-Host (WHIT-1295, #2195).
    const host = trustedForwardedHostFrom(h);

    const res = await fetch(`${backendUrl()}/api/v1/branding`, {
      headers: {
        cookie: cookieHeader,
        ...(look ? { 'X-Whity-Look': look } : {}),
        ...(host !== null ? { 'X-Forwarded-Host': host } : {}),
        ...visitorAddressHeaders(h),
      },
      cache: 'no-store',
    });
    if (!res.ok) return null;
    const body = (await res.json()) as { data?: unknown };
    const d = body?.data;
    return typeof d === 'object' && d !== null && !Array.isArray(d) ? (d as Record<string, unknown>) : null;
  } catch {
    return null;
  }
});

/**
 * Host-only branding fetch without user cookies (#2676).
 * Used by publicly cacheable endpoints (`/manifest.webmanifest`, `/app-icon/*`)
 * so an authenticated user's session cookie can never poison a shared CDN cache
 * with private tenant branding.
 */
export const fetchPublicBranding = cache(async (): Promise<Record<string, unknown> | null> => {
  try {
    const h = await headers();
    const host = trustedForwardedHostFrom(h);

    const res = await fetch(`${backendUrl()}/api/v1/branding`, {
      headers: {
        ...(host !== null ? { 'X-Forwarded-Host': host } : {}),
        ...visitorAddressHeaders(h),
      },
      cache: 'no-store',
    });
    if (!res.ok) return null;
    const body = (await res.json()) as { data?: unknown };
    const d = body?.data;
    return typeof d === 'object' && d !== null && !Array.isArray(d) ? (d as Record<string, unknown>) : null;
  } catch {
    return null;
  }
});

/** Resolve effective branding server-side. */
export const getBranding = cache(async (): Promise<Branding> => {
  const d = await fetchBranding();
  if (!d || typeof d.siteName !== 'string') return FALLBACK;
  return {
    siteName: d.siteName,
    logoWideUrl: typeof d.logoWideUrl === 'string' ? d.logoWideUrl : null,
    logoSquareUrl: typeof d.logoSquareUrl === 'string' ? d.logoSquareUrl : null,
    faviconUrl: typeof d.faviconUrl === 'string' ? d.faviconUrl : null,
    builtOnWhity: d.builtOnWhity !== false,
    workspaceSite: d.workspaceSite === true,
    workspaceSiteName: typeof d.workspaceSiteName === 'string' ? d.workspaceSiteName : null,
    currency: typeof d.currency === 'string' && /^[A-Z]{3}$/.test(d.currency) ? d.currency : undefined,
    homePath: safeHomePath(d.homePath),
    backToProduct: parseBackToProduct(d.backToProduct),
    credit: parseOperatorCredit(d.credit),
    logoWideDarkUrl: typeof d.logoWideDarkUrl === 'string' ? d.logoWideDarkUrl : null,
    logoSquareDarkUrl: typeof d.logoSquareDarkUrl === 'string' ? d.logoSquareDarkUrl : null,
    logoWideSize: parseLogoWideSize(d.logoWideSize),
    productName: parseProductName(d.productName),
    skin: parseSkin(d.skin),
    tokens: parseTokens(d.theme),
  };
});

/** The main colour's CSS for this request's workspace (see brandThemeCss). */
export const getBrandThemeCss = cache(async (): Promise<string> => {
  const d = await fetchBranding();
  return d ? skinStyleCss(parseSkin(d.skin)) + brandThemeCss(d.theme, d.themeHigh) : '';
});
