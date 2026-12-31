import 'server-only';
import { createHash } from 'node:crypto';
import { cache } from 'react';
import { fetchBranding, fetchPublicBranding } from '@/lib/branding';
import { offlineSkin } from '@/lib/pwa/offline-skin';
import { type AppInstall, WHITY_BLUE } from '@/lib/pwa/shared';
import { artIn, bestLabel } from '@whity/plugin-sdk/skin';
import { brandColour, parseSkin, parseTokens } from '@/lib/skin';

function toAppInstall(d: Record<string, unknown> | null): AppInstall {
  if (!d || typeof d.siteName !== 'string') {
    return { state: 'unknown', siteName: 'Whity', themeColor: WHITY_BLUE, logoSquareUrl: null, version: '' };
  }

  const tokens = parseTokens(d.theme);
  const themeColor = brandColour(d.mainColor, tokens) ?? WHITY_BLUE;
  const skin = parseSkin(d.skin);
  // An installed app's icon has one form per manifest, and there is one per language.
  const logoSquareUrl = artIn(skin?.brand.mark, 'en')?.light ?? (typeof d.logoSquareUrl === 'string' ? d.logoSquareUrl : null);
  const arabicLogoSquareUrl = skin?.brand.mark?.ar?.light ?? null;
  const icon = skin?.brand.icon ?? null;
  const own = offlineSkin(skin, tokens);
  const background = tokens.light.background ?? '';

  return {
    // An older backend does not send the field at all. Absent means the switch
    // predates it, and the default is on.
    state: d.installable === false ? 'off' : 'on',
    siteName: d.siteName,
    // A name set by hand in Settings wins, and has one form.
    arabicName: skin?.brand.name?.en === d.siteName ? (skin.brand.name.ar ?? null) : null,
    skin: own,
    themeColor,
    labelColor: bestLabel(themeColor),
    background: /^#[0-9a-f]{6}$/i.test(background) ? background : null,
    logoSquareUrl,
    arabicLogoSquareUrl,
    icon,
    // Changes whenever anything drawn on the icons changes, so an installed
    // app's icon URLs change with the branding instead of staying cached.
    version: createHash('sha256').update(`${d.siteName}|${themeColor}|${logoSquareUrl ?? ''}${arabicLogoSquareUrl ?? ''}${icon ? JSON.stringify(icon) : ''}${own ? JSON.stringify(own) : ''}`).digest('hex').slice(0, 10),
  };
}

/**
 * Whether this request's host offers the web app as an installable app
 * (#1733), and the branding the manifest, icons and offline page are drawn
 * from.
 *
 * Read from `GET /api/v1/branding`, which `getBranding()` already fetches for
 * the layout, so it costs no extra round trip. The switch is an INSTANCE
 * setting (`app.installable`, else `PWA_ENABLED`, else on); the name, colour
 * and logo follow the host, so a tenant's custom domain installs as that
 * tenant's app.
 *
 * `unknown` when the backend did not answer. That is deliberately not "off":
 * a page rendered during a backend blip must not unregister every reader's
 * service worker, and it must not install one the operator switched off.
 * Nothing changes until an answer comes back.
 */
export const getAppInstall = cache(async (): Promise<AppInstall> => toAppInstall(await fetchBranding()));

/**
 * Host-only app install branding without cookies (#2676) for publicly cached
 * routes (`/manifest.webmanifest`, `/app-icon/*`).
 */
export const getPublicAppInstall = cache(async (): Promise<AppInstall> => toAppInstall(await fetchPublicBranding()));
