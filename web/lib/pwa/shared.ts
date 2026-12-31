/**
 * Installing the web app as a phone app (#1733): the pure parts — the manifest,
 * the service worker's source and the offline page — kept free of request APIs
 * so they can be tested directly.
 *
 * WHAT THE SERVICE WORKER IS ALLOWED TO KEEP
 * ------------------------------------------
 * Only build output under `/_next/static/`, which is content-hashed, public,
 * and identical for every account. It never stores a page, an `/api` response,
 * an uploaded file or anything else that could carry one reader's data into
 * another's session on a shared phone. Pages always come from the network; when
 * the network is not there, the reader gets the offline page, which is drawn
 * from the worker's own source and holds nothing but the app's name and colour.
 *
 * With a skin (WHIT-1754) the worker also keeps the few files that page shows:
 * the skin's logo, drawing and fonts, each named by address. They are public,
 * the same for everyone, and shown from there only when the network is gone.
 */
import type { OfflineSkin } from '@/lib/pwa/offline-skin';

/** Whity Blue, the colour an unbranded installation uses (decision register). */
export const WHITY_BLUE = '#0961bb';

/** The background an installed app shows while it starts, unless its look has its own. */
export const LAUNCH_BACKGROUND = '#ffffff';

/** The prefix of every cache the worker owns, so it can clear only its own. */
export const CACHE_PREFIX = 'whity-';

/** The Arabic name of the product (the same word the Arabic catalogue uses). */
export const WHITY_ARABIC_NAME = 'وايتي';

export type AppInstall = {
  /** `unknown`: the backend did not answer, so nothing should change. */
  state: 'on' | 'off' | 'unknown';
  siteName: string;
  /** The skin's Arabic name, when the name shown is the skin's (WHIT-1754). */
  arabicName?: string | null;
  /** What the offline page needs to wear the skin or theme; null without either. */
  skin?: OfflineSkin | null;
  themeColor: string;
  /** The colour that reads on `themeColor`: white unless that is a light colour. */
  labelColor?: string;
  /** The look's own page colour, for the first screen of an installed app. */
  background?: string | null;
  logoSquareUrl: string | null;
  /** The skin's square logo for Arabic, when it has one (SDK 1.248). */
  arabicLogoSquareUrl?: string | null;
  /** The skin's complete icons, background included, when it has them (SDK 1.256). */
  icon?: { app: string; maskable: string | null } | null;
  /** Changes when the name, colour or logo does; busts cached icons. */
  version: string;
};

/** This host's manifest in each language (relative: resolved against the manifest itself). */
export const MANIFEST_URLS = { en: '/manifest.webmanifest', ar: '/manifest.webmanifest?lang=ar' } as const;

/** The icons the icon route draws, and their pixel sizes. */
export const APP_ICONS = {
  '180': { size: 180, maskable: false },
  '192': { size: 192, maskable: false },
  '512': { size: 512, maskable: false },
  'maskable-192': { size: 192, maskable: true },
  'maskable-512': { size: 512, maskable: true },
} as const;

export type AppIconName = keyof typeof APP_ICONS;

export function isAppIconName(value: string): value is AppIconName {
  return Object.prototype.hasOwnProperty.call(APP_ICONS, value);
}

export function appIconUrl(name: AppIconName, version: string, lang: 'en' | 'ar' = 'en'): string {
  const query = [...(version ? [`v=${version}`] : []), ...(lang === 'ar' ? ['lang=ar'] : [])].join('&');
  return `/app-icon/${name}${query ? `?${query}` : ''}`;
}

/**
 * The name to install under in a language. A workspace's own name is the
 * workspace's to write and is shown as written; only the product's own name
 * has an Arabic form, or a skin's, which carries both.
 */
export function installName(siteName: string, lang: 'en' | 'ar', arabicName: string | null = null): string {
  if (lang === 'en') return siteName;
  return arabicName ?? (siteName.trim() === 'Whity' ? WHITY_ARABIC_NAME : siteName);
}

/** `ar…` is Arabic; anything else installs in English. */
export function manifestLang(raw: string | null | undefined): 'en' | 'ar' {
  return typeof raw === 'string' && raw.toLowerCase().startsWith('ar') ? 'ar' : 'en';
}

const DESCRIPTION = {
  en: 'Your workspace: forms, documents, approvals and people.',
  ar: 'مساحة عملك: النماذج والمستندات والموافقات والأشخاص.',
} as const;

/** The web app manifest for this host in one language. */
export function buildManifest(install: AppInstall, lang: 'en' | 'ar', scope: string = '/'): Record<string, unknown> {
  const name = installName(install.siteName, lang, install.arabicName);
  const icon = (n: AppIconName, purpose: 'any' | 'maskable') => ({
    src: appIconUrl(n, install.version, lang === 'ar' && install.arabicLogoSquareUrl ? 'ar' : 'en'),
    sizes: `${APP_ICONS[n].size}x${APP_ICONS[n].size}`,
    type: 'image/png',
    purpose,
  });

  return {
    // #2386: the whole origin, or the prefix WHITY_PWA_SCOPE narrows it to.
    id: scope,
    name,
    // A home-screen label is cut at about 12 characters; a longer workspace
    // name is still the right one, so it is kept whole rather than guessed at.
    short_name: name,
    description: DESCRIPTION[lang],
    lang,
    dir: lang === 'ar' ? 'rtl' : 'ltr',
    start_url: scope,
    scope,
    display: 'standalone',
    orientation: 'any',
    background_color: install.background ?? LAUNCH_BACKGROUND,
    theme_color: install.themeColor,
    // WHIT-1155: lets the site ask the browser whether this app is installed
    // (navigator.getInstalledRelatedApps, Chrome on Android). Both languages'
    // manifests are listed: either may be the one that was installed. Never
    // prefer them over the site itself.
    related_applications: [
      { platform: 'webapp', url: MANIFEST_URLS.en },
      { platform: 'webapp', url: MANIFEST_URLS.ar },
    ],
    prefer_related_applications: false,
    icons: [
      icon('192', 'any'),
      icon('512', 'any'),
      icon('maskable-192', 'maskable'),
      icon('maskable-512', 'maskable'),
    ],
  };
}

/**
 * The worker's version: what the browser runs, then the branding (WHIT-1622).
 * Either changing ships a new worker. The page compares the first part with
 * its own build (`isCurrentWorker`) to tell whether it already runs the
 * version that is waiting.
 */
export function workerVersion(web: string | null | undefined, branding: string): string {
  return `${web || 'dev'}-${branding}`;
}

/** True when a worker of `version` serves the same web build the page runs. */
export function isCurrentWorker(version: unknown, pageWeb: string | null | undefined): boolean {
  return typeof version === 'string' && !!pageWeb && version.startsWith(`${pageWeb}-`);
}

/**
 * The installed worker, as JavaScript source.
 *
 * `version` is the web build: a new deploy changes the bytes, the browser
 * installs the new worker next to the old one, and it WAITS there until the
 * reader agrees to reload (the update prompt) — swapping code under an open
 * form would lose what they typed.
 *
 * `cacheStatic` is off in development, where build output is not hashed and a
 * cached copy would hide the change being worked on.
 */
export function serviceWorkerSource(opts: {
  version: string;
  cacheStatic: boolean;
  name: { en: string; ar: string };
  themeColor: string;
  labelColor?: string;
  skin?: OfflineSkin | null;
  /** #2386: Whity's top-level paths; navigations anywhere else are left alone. Empty: every path. */
  ownPaths?: string[];
}): string {
  const config = JSON.stringify({
    version: opts.version || 'dev',
    cacheStatic: opts.cacheStatic,
    prefix: CACHE_PREFIX,
    name: opts.name,
    color: opts.themeColor,
    label: opts.labelColor ?? '#ffffff',
    skin: opts.skin ?? null,
    own: opts.ownPaths ?? [],
  });

  return `/* Whity app worker (#1733). Generated per host; do not cache. */
'use strict';
const CONFIG = ${config};
const STATIC_CACHE = CONFIG.prefix + 'static-' + CONFIG.version;

self.addEventListener('install', (event) => {
  // Wait: the page asks for the swap (SKIP_WAITING) when the reader agrees.
  // The skin's files are fetched now, for when there is no network. One that
  // can't be had never stops the install.
  if (CONFIG.skin) {
    event.waitUntil(caches.open(STATIC_CACHE).then((cache) => Promise.all(CONFIG.skin.files.map((file) =>
      fetch(file).then((res) => (res.ok ? cache.put(file, res) : undefined)).catch(() => undefined)))));
  }
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys
      .filter((k) => k.startsWith(CONFIG.prefix) && k !== STATIC_CACHE)
      .map((k) => caches.delete(k)));
    await self.clients.claim();
  })());
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') self.skipWaiting();
  // WHIT-1622: the page asks which build a waiting worker serves.
  if (event.data && event.data.type === 'VERSION' && event.ports && event.ports[0]) {
    event.ports[0].postMessage({ version: CONFIG.version });
  }
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  if (req.mode === 'navigate') {
    // #2386: on a shared origin, another app's pages are not ours to answer.
    const first = url.pathname.split('/')[1] || '';
    if (CONFIG.own.length > 0 && !CONFIG.own.includes(first)) return;
    // Pages are never stored: always the network, else the offline page.
    event.respondWith(fetch(req).catch(() => offlinePage()));
    return;
  }

  if (CONFIG.cacheStatic && url.pathname.startsWith('/_next/static/')) {
    event.respondWith(staticFirst(req));
    return;
  }
  if (CONFIG.skin && CONFIG.skin.files.includes(url.pathname + url.search)) {
    // The network first, so an edited file shows at once.
    event.respondWith(fetch(req).catch(async () => (await (await caches.open(STATIC_CACHE)).match(url.pathname + url.search)) || Response.error()));
    return;
  }
  // Everything else, /api above all, goes straight to the network untouched.
});

// Web push (WHIT-1075). The message is the workspace's: its name in the
// title, its icon, the person's language. Notifications only open the app
// (M.44): no action buttons. Paths only, opened on this site.
function localPath(p) {
  return typeof p === 'string' && /^\\/(?![\\/\\\\])[^\\s\\\\]*$/.test(p) ? p : '/admin/inbox';
}

function sameSite(u) {
  if (typeof u !== 'string' || u === '') return undefined;
  try {
    const url = new URL(u, self.location.origin);
    return url.origin === self.location.origin ? url.href : undefined;
  } catch (e) {
    return undefined;
  }
}

self.addEventListener('push', (event) => {
  let d = {};
  try { d = event.data ? event.data.json() : {}; } catch (e) { d = {}; }
  const ar = d.lang === 'ar';
  const title = typeof d.title === 'string' && d.title ? d.title : (ar ? CONFIG.name.ar : CONFIG.name.en);
  event.waitUntil(self.registration.showNotification(title, {
    body: typeof d.body === 'string' ? d.body : '',
    tag: typeof d.tag === 'string' && d.tag ? d.tag : undefined,
    lang: ar ? 'ar' : 'en',
    dir: d.dir === 'rtl' ? 'rtl' : 'ltr',
    icon: sameSite(d.icon) || '/app-icon/192',
    badge: sameSite(d.badge),
    timestamp: Date.now(),
    data: { url: localPath(d.url) },
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = new URL(localPath(event.notification.data && event.notification.data.url), self.location.origin).href;
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of windows) {
      if (new URL(w.url).origin !== self.location.origin) continue;
      const focused = await w.focus();
      if (focused && 'navigate' in focused) {
        try { await focused.navigate(target); return; } catch (e) { /* fall through to a new window */ }
      } else if (focused) {
        return;
      }
    }
    await self.clients.openWindow(target);
  })());
});

// The browser renewed the subscription: tell the server, under the same key.
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const old = event.oldSubscription;
    const sub = event.newSubscription || (old && old.options && old.options.applicationServerKey
      ? await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: old.options.applicationServerKey })
      : null);
    if (!sub) return;
    const json = sub.toJSON();
    await fetch('/api/v1/me/push-subscriptions', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ endpoint: json.endpoint, keys: json.keys }),
    }).catch(() => undefined);
  })());
});

async function staticFirst(req) {
  const cache = await caches.open(STATIC_CACHE);
  const hit = await cache.match(req);
  if (hit) return hit;
  const res = await fetch(req);
  if (res.ok && res.type === 'basic') cache.put(req, res.clone());
  return res;
}

function esc(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// The offline page in the skin: its colours, fonts and corners on the same words.
function skinCss(skin) {
  return skin.css
    + 'body{font-family:var(--body)}'
    + 'main{box-sizing:border-box;width:100%;padding:40px 24px;text-align:center;background:var(--card);border:1px solid var(--line);border-radius:var(--corner)}'
    + '.brand{font:600 24px/1.25 var(--heading);margin-block-end:24px}.brand img{height:40px;max-width:220px;object-fit:contain}'
    + '.art img{height:128px;width:192px;object-fit:contain;margin-block-end:16px}'
    + 'h1{font-family:var(--heading)}button{background:var(--brand);color:var(--on);border-radius:var(--control)}';
}

// A skin's picture; one with a version for a language is there twice, and the page shows the reader's.
function picture(art) {
  if (!art) return '';
  const one = (files, attributes) => '<picture' + attributes + '>' + (files.dark ? '<source media="(prefers-color-scheme:dark)" srcset="' + esc(files.dark) + '">' : '')
    + '<img src="' + esc(files.light) + '" alt=""></picture>';
  return art.en || art.ar ? one(art.en || art, ' data-l="en"') + one(art.ar || art, ' data-l="ar" hidden') : one(art, '');
}

function skinHead(skin, en, ar) {
  const name = '<span data-l="en">' + en + '</span><span data-l="ar" lang="ar" hidden>' + ar + '</span>';
  return '<div class="brand">' + (picture(skin.logo) || name) + '</div>' + (skin.art ? '<div class="art">' + picture(skin.art) + '</div>' : '');
}

function offlinePage() {
  const en = esc(CONFIG.name.en);
  const ar = esc(CONFIG.name.ar);
  const color = /^#[0-9a-f]{6}$/i.test(CONFIG.color) ? CONFIG.color : '#0961bb';
  const label = /^#[0-9a-f]{6}$/i.test(CONFIG.label) ? CONFIG.label : '#ffffff';
  const html = '<!doctype html><html lang="en" dir="ltr"><head><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
    + '<meta name="theme-color" content="' + color + '"><title>' + en + '</title>'
    + '<style>'
    + ':root{color-scheme:light dark;--bg:#fff;--fg:#0a0a0a;--muted:#5b5f66}'
    + '@media (prefers-color-scheme:dark){:root{--bg:#0d0f12;--fg:#f2f3f5;--muted:#a6abb3}}'
    + 'html,body{height:100%;margin:0}'
    + 'body{background:var(--bg);color:var(--fg);font:15px/1.5 "Noto Sans","Noto Sans Arabic",system-ui,sans-serif;display:flex;align-items:center;justify-content:center;'
    + 'padding:max(24px,env(safe-area-inset-top)) max(24px,env(safe-area-inset-right)) max(24px,env(safe-area-inset-bottom)) max(24px,env(safe-area-inset-left));box-sizing:border-box}'
    + 'main{max-width:28rem;text-align:start}'
    + '.mark{width:48px;height:48px;border-radius:12px;background:' + color + ';margin-block-end:24px}'
    + 'h1{font-size:20px;font-weight:600;margin:0 0 8px}'
    + 'p{margin:0 0 24px;color:var(--muted)}'
    + 'button{font:inherit;font-weight:500;min-height:40px;padding:0 14px;border:0;border-radius:8px;background:' + color + ';color:' + label + ';cursor:pointer}'
    + '[lang=ar]{line-height:1.7}'
    + (CONFIG.skin ? skinCss(CONFIG.skin) : '')
    + '</style></head><body><main>'
    + (CONFIG.skin ? skinHead(CONFIG.skin, en, ar) : '<div class="mark" aria-hidden="true"></div>')
    + '<div data-l="en"><h1>You are offline</h1><p>' + en + ' needs a connection to open this page. Check your connection, then try again.</p></div>'
    + '<div data-l="ar" lang="ar" dir="rtl" hidden><h1>أنت غير متصل بالإنترنت</h1><p>يحتاج ' + ar + ' إلى اتصال لفتح هذه الصفحة. تحقّق من اتصالك ثم حاول مرة أخرى.</p></div>'
    + '<button type="button" onclick="location.reload()"><span data-l="en">Try again</span><span data-l="ar" lang="ar" hidden>حاول مرة أخرى</span></button>'
    + '</main><script>'
    + 'try{var l=localStorage.getItem("i18n_language")||navigator.language||"";'
    + 'if(/^ar/i.test(l)){document.documentElement.lang="ar";document.documentElement.dir="rtl";document.title=' + JSON.stringify(CONFIG.name.ar).replace(/</g, '\\\\u003c').replace(/\\u2028/g, '\\\\u2028').replace(/\\u2029/g, '\\\\u2029') + ';'
    + 'document.querySelectorAll("[data-l]").forEach(function(e){e.hidden=e.getAttribute("data-l")!=="ar"})}}catch(e){}'
    + 'addEventListener("online",function(){location.reload()});'
    + '</script></body></html>';
  return new Response(html, {
    status: 503,
    headers: {
      'Content-Type': 'text/html; charset=utf-8',
      'Cache-Control': 'no-store',
      'X-Content-Type-Options': 'nosniff',
      'Content-Security-Policy': "default-src 'none'; " + (CONFIG.skin ? "img-src 'self'; font-src 'self'; " : '') + "style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
    },
  });
}
`;
}

/**
 * The worker served once the operator has switched installing off: it clears
 * the caches the app owned and unregisters itself, so a phone that installed
 * the app before stops running any of it — even one that never opens a page
 * that could unregister it.
 */
export function killSwitchWorkerSource(): string {
  return `/* Whity app worker: installing is switched off on this installation (#1733). */
'use strict';
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter((k) => k.startsWith(${JSON.stringify(CACHE_PREFIX)})).map((k) => caches.delete(k)));
    await self.registration.unregister();
  })());
});
`;
}
