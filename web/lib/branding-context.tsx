'use client';

/**
 * The effective branding (site name, logos, favicon) and the workspace main
 * colour's theme CSS (decision 2.8), for every client component.
 *
 * Seeded by the root layout from its server-side fetch, then kept current IN
 * THE BROWSER, because the server-side fetch cannot see who is signed in: the
 * session cookies are scoped to `Path=/api`, so a page request never carries
 * them and the layout's `GET /api/v1/branding` resolves by host alone (on a
 * shared host, the global layer). The browser's own call to that endpoint does
 * carry the cookie and answers for the signed-in tenant. That gap is #1716: a
 * workspace saved its colour and the app kept the host's.
 *
 * So this provider owns the brand `<style>`: it starts from the server's CSS
 * (no flash for an anonymous reader, whose answer is the same) and replaces it
 * whenever `refreshBranding()` runs — on sign-in, on a tenant switch
 * (BrandingSync, inside AuthProvider) and after a branding save. The light set
 * is on `:root` and the dark set on `.dark`, so one refresh re-themes both
 * modes without a reload.
 */

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { ArabicMonthsProvider, readArabicMonths } from '@whity/features/datetime';
import { useLanguageCode } from '@whity/features/i18n';
import type { SkinPayload } from '@whity/plugin-sdk/skin';
import type { Branding } from '@/lib/branding';
import { brandThemeCss } from '@/lib/brand-theme-css';
import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';
import { DEFAULT_HOME_PATH, parseBackToProduct, safeHomePath } from '@/lib/home-path';
import { parseOperatorCredit } from '@/lib/operator-credit';
import { parseLogoWideSize } from '@/lib/logo-size';
import { parseLook, rememberLook } from '@/lib/look-cookie';
import { PageWorkspaceProvider } from '@/lib/problem-reports/page-workspace';
import { parseProductName } from '@/lib/product-name';
import { brandingIn, parseSkin, parseTokens, skinAttributes, skinStyleCss } from '@/lib/skin';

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

const BrandingContext = createContext<Branding>(FALLBACK);
const RefreshBrandingContext = createContext<() => Promise<void>>(async () => {});
/**
 * How a page in another workspace's brand tells the app's provider which skin
 * to show (WHIT-1722): that workspace's, or null for none. `undefined` gives
 * the page back. Null outside a provider.
 */
const PageSkinContext = createContext<((skin: SkinPayload | null | undefined) => void) | null>(null);

/** A `GET /api/v1/branding` body as Branding plus its theme CSS, or null if malformed. */
export function parseBrandingResponse(body: unknown): { branding: Branding; themeCss: string } | null {
  const d = typeof body === 'object' && body !== null ? (body as { data?: unknown }).data : null;
  if (typeof d !== 'object' || d === null || Array.isArray(d)) return null;
  const r = d as Record<string, unknown>;
  if (typeof r.siteName !== 'string') return null;
  const url = (v: unknown): string | null => (typeof v === 'string' ? v : null);
  const skin = parseSkin(r.skin);
  return {
    branding: {
      siteName: r.siteName,
      logoWideUrl: url(r.logoWideUrl),
      logoSquareUrl: url(r.logoSquareUrl),
      faviconUrl: url(r.faviconUrl),
      // Shown unless the server says the plan removes it (WHIT-932).
      builtOnWhity: r.builtOnWhity !== false,
      workspaceSite: r.workspaceSite === true,
      workspaceSiteName: url(r.workspaceSiteName),
      currency: typeof r.currency === 'string' && /^[A-Z]{3}$/.test(r.currency) ? r.currency : undefined,
      homePath: safeHomePath(r.homePath),
      backToProduct: parseBackToProduct(r.backToProduct),
      credit: parseOperatorCredit(r.credit),
      logoWideDarkUrl: url(r.logoWideDarkUrl),
      logoSquareDarkUrl: url(r.logoSquareDarkUrl),
      logoWideSize: parseLogoWideSize(r.logoWideSize),
      productName: parseProductName(r.productName),
      skin,
      tokens: parseTokens(r.theme),
      look: parseLook(r.look),
    },
    themeCss: skinStyleCss(skin) + brandThemeCss(r.theme, r.themeHigh),
  };
}

export function BrandingProvider({
  initial,
  initialThemeCss = '',
  children,
}: {
  initial: Branding;
  /** The server's brand CSS (brandThemeCss), rendered until the first refresh. */
  initialThemeCss?: string;
  children: React.ReactNode;
}) {
  const [branding, setBranding] = useState<Branding>(initial);
  const [themeCss, setThemeCss] = useState(initialThemeCss);
  // WHIT-1553: the wide logo's size tokens follow the branding in use.
  const logoSize = branding.logoWideSize ?? 'standard';
  useEffect(() => {
    document.documentElement.dataset.logoSize = logoSize;
  }, [logoSize]);
  // WHIT-1722: the skin's component variants and shell tone, for skin.css.
  // One provider writes them: a nested one, for a public page of another
  // workspace, hands its skin up, so two brands never meet on one page.
  const setOuterSkin = useContext(PageSkinContext);
  const [pageSkin, setPageSkin] = useState<SkinPayload | null | undefined>(undefined);
  const { skin } = branding;
  const shown = pageSkin === undefined ? skin : pageSkin;
  useEffect(() => {
    if (setOuterSkin === null) return;
    setOuterSkin(skin ?? null);
    return () => setOuterSkin(undefined);
  }, [setOuterSkin, skin]);
  useEffect(() => {
    if (setOuterSkin !== null) return;
    const root = document.documentElement;
    const attributes = skinAttributes(shown);
    for (const [name, value] of Object.entries(attributes)) root.setAttribute(name, value);
    return () => Object.keys(attributes).forEach((name) => root.removeAttribute(name));
  }, [setOuterSkin, shown]);
  // The app's own look gives way to the page's whole: a theme leaves out what
  // it doesn't change, so an outer one would fill those gaps with its own
  // fonts, corners and colours (WHIT-2312).
  const covered = pageSkin !== undefined;
  // Only the latest refresh may land: a slow answer for the previous tenant
  // must not overwrite the current one's.
  const latest = useRef(0);

  const refreshBranding = useCallback(async () => {
    const ticket = ++latest.current;
    try {
      const { data, response: res } = await api.GET('/api/v1/branding', { cache: 'no-store' });
      if (!res.ok) return;
      const parsed = parseBrandingResponse(data);
      if (parsed === null || ticket !== latest.current) return;
      setBranding(parsed.branding);
      rememberLook(parsed.branding.look ?? null);
      setThemeCss(parsed.themeCss);
    } catch {
      // Keep what is showing: a failed refresh is no reason to drop the theme.
    }
  }, []);

  return (
    <BrandingContext.Provider value={branding}>
      <RefreshBrandingContext.Provider value={refreshBranding}>
        <PageSkinContext.Provider value={setOuterSkin ?? setPageSkin}>
        {/* Safe as text: brandThemeCss only passes token names and hex values. */}
        {themeCss !== '' && !covered && <style data-brand-theme="">{themeCss}</style>}
        {children}
        </PageSkinContext.Provider>
      </RefreshBrandingContext.Provider>
    </BrandingContext.Provider>
  );
}

/**
 * A workspace's public brand as a public page's API sends it (WHIT-1014): the
 * booking page and the manage link carry the brand of the workspace they are
 * for, because on a shared host the layout's branding is the instance's.
 */
export interface WorkspaceBrand {
  name: string;
  logo_wide_url: string | null;
  logo_square_url: string | null;
  /** The token sets derived from the main colour (TenantTheme), or null for the default. */
  theme?: unknown;
  /** WHIT-2312: what the reader's Higher contrast changes (TH.12). Absent: nothing. */
  theme_high?: unknown;
  /** False when the workspace's plan removes "Built on Whity" (WHIT-932). Absent: the host's. */
  built_on_whity?: boolean;
  /** WHIT-1837: which Arabic month names the workspace's country uses. Absent: the host's. */
  arabic_months?: string;
  /** WHIT-1722: the skin the workspace shows, when it has one. */
  skin?: unknown;
}

/**
 * Shows `children` in a workspace's own brand (WHIT-1014): the same branding
 * context and theme `<style>` as the app-wide BrandingProvider, nested, so
 * TenantLogo and every `primary` token below read the workspace's. The app's
 * own style is taken out while it shows, so the two never mix; the label
 * colours on the brand colour are the server's (TenantTheme, 4.5:1). Without
 * a brand, the app's branding stays as it is.
 */
export function WorkspaceBrandProvider({ brand, children }: { brand: WorkspaceBrand | null | undefined; children: React.ReactNode }) {
  const outer = useBranding();
  if (!brand) return <>{children}</>;
  const skin = parseSkin(brand.skin);
  const branding: Branding = {
    ...outer,
    skin,
    tokens: parseTokens(brand.theme),
    siteName: brand.name || outer.siteName,
    logoWideUrl: brand.logo_wide_url,
    logoSquareUrl: brand.logo_square_url,
    // The host's dark logos are not this workspace's (WHIT-1553).
    logoWideDarkUrl: null,
    logoSquareDarkUrl: null,
    logoWideSize: outer.logoWideSize,
    // The workspace's own plan decides the credit, not the host it is seen on.
    builtOnWhity: typeof brand.built_on_whity === 'boolean' ? brand.built_on_whity : outer.builtOnWhity,
  };
  const themeCss = skinStyleCss(skin) + brandThemeCss(brand.theme, brand.theme_high);
  // Keyed: BrandingProvider takes `initial` once, so a different brand starts afresh.
  return (
    <BrandingProvider key={`${branding.siteName}|${branding.logoWideUrl}|${branding.logoSquareUrl}|${branding.builtOnWhity}|${themeCss}`} initial={branding} initialThemeCss={themeCss}>
      <ArabicMonthsProvider months={brand.arabic_months === undefined ? undefined : readArabicMonths(brand.arabic_months)}>
        <PageWorkspaceProvider name={brand.name}>{children}</PageWorkspaceProvider>
      </ArabicMonthsProvider>
    </BrandingProvider>
  );
}

/**
 * Re-reads branding whenever the signed-in identity changes (sign-in, sign-out,
 * tenant switch). Renders nothing; sits inside AuthProvider.
 */
export function BrandingSync() {
  const { user, isLoading } = useAuth();
  const refresh = useRefreshBranding();
  const userId = user?.id ?? null;
  const tenantId = user?.tenant_id ?? null;

  useEffect(() => {
    if (isLoading) return;
    void refresh();
  }, [isLoading, userId, tenantId, refresh]);

  return null;
}

/** The branding in use, with the skin's pictures for the reader's language (SDK 1.248). */
export function useBranding(): Branding {
  const branding = useContext(BrandingContext);
  const language = useLanguageCode();
  return useMemo(() => brandingIn(branding, language), [branding, language]);
}

/** The default currency since design 3.5.1 (CU.1). */
export const DEFAULT_CURRENCY = 'USD';

/**
 * The workspace's currency (CU.4): what a new price, service or promotion
 * starts in. An amount that has a currency of its own (a row from the API)
 * always shows in that one, never in this.
 */
export function useWorkspaceCurrency(): string {
  return useBranding().currency ?? DEFAULT_CURRENCY;
}

/** Re-reads branding and the main colour's theme; a no-op outside BrandingProvider. */
export function useRefreshBranding(): () => Promise<void> {
  return useContext(RefreshBrandingContext);
}

/**
 * The instance's home page (#2386): where a sign-in lands and every home link
 * goes. `/dashboard` unless the operator chose another.
 */
export function useHomePath(): string {
  return safeHomePath(useBranding().homePath);
}
