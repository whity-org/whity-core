/**
 * Plugin web extensions: a plugin's own React screens, compiled into the host
 * web app and rendered inside its shell.
 *
 * WHY BUILD TIME. A plugin that runs PHP on the server is already an
 * operator's install-wide decision (VERIFIED-PLUGINS-SECURITY.md, decision 2).
 * Its web half takes the same road: the plugin ships a `web/` folder, the web
 * build (`web/scripts/plugin-web-extensions.mjs`) finds it under `plugins/`
 * and compiles it into the same Next.js app. Nothing is fetched or evaluated at
 * run time, so decision 1 (no publishers' same-origin JavaScript loaded at run
 * time) holds. What it buys is a screen that IS the host app: the same React
 * tree, `@whity/ui`, the sidebar, Ctrl+K, the phone layout, Arabic and Larger
 * text. A core release reaches the plugin's screens by rebuilding the web app
 * on the new tag.
 *
 * THE CONTRACT. A plugin's `web/whity-web-extension.tsx` default-exports
 * {@link defineWebExtension}'s result. Each screen is keyed by a feature id the
 * plugin's PHP `getFrontendFeatures()` declares (normally `screen: 'custom'`).
 * The server still decides who sees the feature: a screen whose feature isn't
 * in the caller's permission-filtered list never renders. A screen owns every
 * address under `/admin/x/<feature id>/…` and reads the rest of the path from
 * {@link WhityHost.path}.
 *
 * A screen talks to the host only through {@link useWhityHost}. It never
 * imports the web app's own modules (`@/…`), so the host can change its
 * internals without breaking a plugin. `react` and `@whity/ui` come from the
 * host's install.
 */
import { createContext, createElement, useCallback, useContext, useEffect, useRef, type ComponentType, type ReactNode } from 'react';
import type { PluginFeature } from './blocks';
import type { LocalizedText } from './localized';

/** The person using the screen, as the host knows them. */
export interface WhityHostUser {
  id: number;
  email: string;
  /** Null until the host has read the person's profile. */
  displayName: string | null;
  /** The workspace the person is working in. */
  workspaceId: number;
}

/** How a toast reads. */
export type WhityToastTone = 'success' | 'error' | 'warning' | 'info';

/** A job that was started, so its end can be counted (SDK 1.259). */
export interface WhityJob {
  /** It is finished: saved, printed or sent. Leaving the page without it counts as not finished. */
  done: () => void;
}

/** What the host gives a plugin screen. */
export interface WhityHost {
  /** The signed-in person, or null while the host is still finding out. */
  user: WhityHostUser | null;
  /** The reading language's code, such as `en` or `ar`. */
  language: string;
  /**
   * The locale to write dates in (SDK 1.262): `new Intl.DateTimeFormat(host.dateLocale, …)`.
   * It is the reading language with the workspace's Arabic month names, كانون
   * الأول or ديسمبر by its country, Western digits, and the day first in English,
   * so the plugin's dates read like the app's. Absent on an older host: use
   * {@link language}.
   */
  dateLocale?: string;
  /** The page's direction. Use logical CSS properties rather than branching on it where you can. */
  direction: 'ltr' | 'rtl';
  /** True when the person holds the permission. The server still checks every request. */
  can: (permission: string) => boolean;
  /**
   * A request with the person's session, on the host's own origin (`/api/v1/…`).
   * Never throws on a status: read `response.ok`.
   */
  request: (path: string, init?: RequestInit) => Promise<Response>;
  /** Show a toast. */
  toast: (message: string, tone?: WhityToastTone) => void;
  /** The text of a bilingual value in the reading language, falling back to the other one. */
  text: (value: LocalizedText | string | null | undefined) => string;
  /** `/admin/x/<feature id>`: the address the screen lives at. */
  basePath: string;
  /**
   * The app address showing now, such as `/admin/settings`. On a screen it
   * starts with {@link basePath}; an overlay sees every page's.
   */
  pathname: string;
  /** The path segments after {@link basePath}, decoded. Empty on the screen's first page. */
  path: readonly string[];
  /** The address's query (`?course=12`). Change it with {@link navigate}: `navigate('?course=12')`. */
  search: URLSearchParams;
  /**
   * Go to another page. A path that starts with `/` is an address in the app;
   * any other is relative to {@link basePath}, so `navigate('12')` opens
   * `/admin/x/<feature id>/12` and `navigate('')` the screen's first page.
   */
  navigate: (to: string, options?: { replace?: boolean }) => void;
  /** The address {@link navigate} would go to, for links. */
  href: (to: string) => string;
  /**
   * The address of a file from the plugin's `web/public/` folder, which the
   * build serves at `/plugin-assets/<Plugin>/`: `host.asset('scan/zbar.wasm')`.
   */
  asset: (file: string) => string;
  /**
   * How the app looks right now (SDK 1.238): for a canvas, a chart or a map
   * the plugin draws itself. HTML needs none of this: `var(--primary)` and
   * `@whity/ui` follow the skin on their own. Changes with light and dark.
   */
  skin: WhityHostSkin;
  /**
   * Starts one of the extension's {@link WebExtension.jobs} (SDK 1.259), such as
   * writing a question. While the operator compares two looks, it is counted
   * how long the job takes and whether it is finished, with nobody's name;
   * otherwise it does nothing. {@link useWhityJob} is the usual way to call it.
   */
  job: (id: string) => WhityJob;
  /**
   * Whether the person uses easy mode here (SDK 1.252): larger text and
   * controls, and core's own bar in place of the menu. For a screen that needs
   * only small changes; a screen of its own is {@link WebExtension.easyScreens}.
   */
  easy: boolean;
  /**
   * Light or dark, and a way to change it at once, without a reload (SDK
   * 1.252). It is the person's own setting, the one in My settings, so change
   * it only when they press something that says so.
   */
  theme: WhityHostTheme;
}

export interface WhityHostTheme {
  /** What shows now. The same as `skin.mode`. */
  mode: 'light' | 'dark';
  /** What the person chose; `system` follows their device. */
  preference: 'light' | 'dark' | 'system';
  set: (preference: 'light' | 'dark' | 'system') => void;
}

/** The live skin, resolved: every colour has a value. */
export interface WhityHostSkin {
  /** The skin's id, or `whity.default`. */
  id: string;
  mode: 'light' | 'dark';
  /** One colour as `#rrggbb`: `primary`, `brand`, `card`, `border`… Throws for a role that doesn't exist, and names the ones that do. */
  colour: (role: string) => string;
  /** The five chart colours in order, checked for colour-blind readers. */
  charts: readonly string[];
  /** Black or white, whichever reads better on this colour. */
  labelOn: (hex: string) => string;
  /** The font stacks, ready for `ctx.font` or an SVG. */
  fonts: { body: string; heading: string };
  /** The control radius in pixels. */
  radius: number;
  /** The product's name in the reading language. */
  brandName: string;
  /** Which variant of each component family is on: `variants.button` is `poster`. */
  variants: Readonly<Record<string, string>>;
  /** True while the operator compares two looks and this person takes part (SDK 1.259). Absent on an older host. */
  compared?: boolean;
  /** The brand's word for an interface string, or null: `word('common:sidebar.item.contacts')`. */
  word: (key: string) => string | null;
}

/**
 * The places in core pages a product's build may fill (SDK 1.238,
 * docs/design/50-skins.md 6). Each name is versioned by its props: a new
 * version is a new name with `@2`, and the old one keeps working for the
 * SDK's deprecation period.
 *
 *   - `sign-in.aside`: the panel beside the sign-in form, in place of artwork.
 *   - `home.hero`: above the cards on Home. Empty without a slot.
 */
export const WEB_EXTENSION_SLOTS = ['sign-in.aside', 'home.hero'] as const;
export type WebExtensionSlotName = (typeof WEB_EXTENSION_SLOTS)[number];

export interface WebExtensionSlotProps {
  skin: WhityHostSkin;
  language: string;
  direction: 'ltr' | 'rtl';
  /** A file from the plugin's `web/public/` folder. */
  asset: (file: string) => string;
}

/**
 * A component in one of those places, compiled with the app at build time. It
 * shows only while the skin it names is in use, and the host's own content
 * comes back if it throws.
 */
export interface WebExtensionSlot {
  slot: WebExtensionSlotName;
  /** The skin it belongs to: `acme.harbour`. */
  skin: string;
  component: ComponentType<WebExtensionSlotProps>;
}

/** Props every plugin web screen receives. */
export interface WebExtensionScreenProps {
  /** The feature this screen renders, as the server described it to this person. */
  feature: PluginFeature;
}

/** A plugin web screen. */
export type WebExtensionScreen = ComponentType<WebExtensionScreenProps>;

/**
 * A row the plugin adds to Ctrl+K's Actions, such as "New exam". It only opens
 * a page: like every palette action, it creates, sends or decides nothing on
 * its own. It is listed only for people who have its feature (the server's
 * permission-filtered list) and, when it names one, its permission.
 */
export interface WebExtensionAction {
  /** Unique within the plugin, kebab-case: `new-exam`. */
  id: string;
  /** The feature it belongs to; the action is listed only when that feature is. */
  feature: string;
  /** What the row says, in English and Arabic. */
  label: LocalizedText;
  /** One line under it, optional. */
  hint?: LocalizedText;
  /** More words it answers to, any language. Both languages of `label` always count. */
  keywords?: readonly string[];
  /**
   * Where it goes: relative to the feature (`new` opens
   * `/admin/x/<feature>/new`) or an app address starting with `/`.
   */
  to: string;
  /** A permission the person must also hold, such as `learnco_exams:write`. */
  permission?: string;
  /** A Tabler icon name, such as `file-plus`. */
  icon?: string;
}

/** Props every overlay receives. */
export interface WebExtensionOverlayProps {
  /** The feature the overlay belongs to, as the server sent it. */
  feature: PluginFeature;
}

/**
 * Something the plugin shows over every page of the app, core pages included,
 * such as a guided tour's step card. It is mounted once in the shell, beside
 * the page, never in place of it: it can point at what a page shows, but it
 * never changes or hides a core component (branding rule, 19 Nov 2026). It is
 * mounted only for people who have its feature and, when it names one, its
 * permission, and it hides for printing and on a screen in focus mode.
 *
 * It renders nothing until it has something to show, and it must not block
 * the page: a step card sits beside what it points at, with a way to close it.
 * If it throws, the host drops it and the page carries on.
 */
export interface WebExtensionOverlay {
  /** Unique within the plugin, kebab-case: `tours`. */
  id: string;
  /** The feature it belongs to; it mounts only when that feature is in the person's list. */
  feature: string;
  /** The component. It reads the page through {@link WhityHost.pathname}. */
  component: ComponentType<WebExtensionOverlayProps>;
  /** A permission the person must also hold. */
  permission?: string;
}

/**
 * The core record pages a plugin can add to. Each one names a page that
 * shows one record; more join as plugins need them.
 *
 *   - `meeting`: a formal meeting (`/calendar/meetings/<id>`).
 *   - `meeting-body`: a committee or board (its card on `/calendar/meetings/bodies`).
 */
export type WebExtensionRecordKind = 'meeting' | 'meeting-body';

export const WEB_EXTENSION_RECORD_KINDS: readonly WebExtensionRecordKind[] = ['meeting', 'meeting-body'];

/** Props a record tab receives. */
export interface WebExtensionRecordTabProps {
  /** The feature the tab belongs to, as the server sent it. */
  feature: PluginFeature;
  /** The id of the record the page shows. */
  recordId: number;
}

/**
 * A tab the plugin adds to a core record page, after core's own tabs, such as
 * Minutes on a meeting. It renders only for people who have its feature and,
 * when it names one, its permission. It adds to the page; it never replaces
 * or reorders core's tabs.
 */
export interface WebExtensionRecordTab {
  /** Unique within the plugin, kebab-case: `minutes`. */
  id: string;
  /** The feature it belongs to. */
  feature: string;
  /** The page it goes on. */
  record: WebExtensionRecordKind;
  /** The tab's name, in English and Arabic. */
  label: LocalizedText;
  /** What the tab shows. */
  component: ComponentType<WebExtensionRecordTabProps>;
  /** A permission the person must also hold. */
  permission?: string;
}

/**
 * A link the plugin adds to a core record, shown as an outline button beside
 * core's own, such as "Members" on a committee. It only opens a page.
 */
export interface WebExtensionRecordLink {
  /** Unique within the plugin, kebab-case: `members`. */
  id: string;
  /** The feature it belongs to. */
  feature: string;
  /** The record it goes on. */
  record: WebExtensionRecordKind;
  /** The button's words, in English and Arabic. */
  label: LocalizedText;
  /**
   * Where it goes, with `{id}` for the record's id: relative to the feature
   * (`committees/{id}` opens `/admin/x/<feature>/committees/12`) or an app
   * address starting with `/`.
   */
  to: string;
  /** A permission the person must also hold. */
  permission?: string;
  /** A Tabler icon name, such as `users`. */
  icon?: string;
}

/**
 * Something people do with the product that is worth timing when two looks are
 * compared (SDK 1.259), such as writing a question. Name a few that matter.
 */
export interface WebExtensionJob {
  /** Unique within the plugin, kebab-case: `write-question`. Keep it: results are counted under it. */
  id: string;
  /** What the operator reads in the result, in English and Arabic: `{ en: 'Writing a question', ar: 'كتابة سؤال' }`. */
  label: LocalizedText;
}

/** A plugin's web extension. */
export interface WebExtension {
  /** The plugin's name, as its PHP `getName()` answers. */
  plugin: string;
  /** Screens by the feature id they render. */
  screens: Readonly<Record<string, WebExtensionScreen>>;
  /**
   * What some of those screens show in easy mode, by the same feature id and at
   * the same address (optional, SDK 1.252). Build them from `@whity/ui/easy`.
   * `?whole=1` in the address shows the ordinary screen.
   */
  easyScreens?: Readonly<Record<string, WebExtensionScreen>>;
  /** Rows for Ctrl+K's Actions (optional). */
  actions?: readonly WebExtensionAction[];
  /** Things shown over every page, such as tours (optional). */
  overlays?: readonly WebExtensionOverlay[];
  /** Tabs on core record pages (optional). */
  recordTabs?: readonly WebExtensionRecordTab[];
  /** Links on core records (optional). */
  recordLinks?: readonly WebExtensionRecordLink[];
  /** Components in core's named places, with one of the plugin's skins (optional, SDK 1.238). */
  slots?: readonly WebExtensionSlot[];
  /** Jobs to time while two looks are compared (optional, SDK 1.259). */
  jobs?: readonly WebExtensionJob[];
}

const FEATURE_ID = /^[a-z][a-z0-9-]*$/;

/**
 * Declare a plugin's web extension. Checks the shape at once, so a mistake
 * fails the build that compiles it rather than a screen at run time.
 */
export function defineWebExtension(extension: WebExtension): WebExtension {
  if (typeof extension.plugin !== 'string' || extension.plugin.trim() === '') {
    throw new Error('defineWebExtension: `plugin` must name the plugin.');
  }
  const ids = Object.keys(extension.screens ?? {});
  const slots = extension.slots ?? [];
  if (ids.length === 0 && slots.length === 0) {
    throw new Error(`defineWebExtension(${extension.plugin}): declare at least one screen.`);
  }
  for (const id of ids) {
    if (!FEATURE_ID.test(id)) {
      throw new Error(
        `defineWebExtension(${extension.plugin}): '${id}' is not a feature id (lowercase letters, digits and hyphens).`
      );
    }
    if (typeof extension.screens[id] !== 'function' && typeof extension.screens[id] !== 'object') {
      throw new Error(`defineWebExtension(${extension.plugin}): screen '${id}' is not a component.`);
    }
  }
  for (const [id, screen] of Object.entries(extension.easyScreens ?? {})) {
    if (!ids.includes(id)) {
      throw new Error(`defineWebExtension(${extension.plugin}): easy screen '${id}' has no ordinary screen in \`screens\`.`);
    }
    if (typeof screen !== 'function' && typeof screen !== 'object') {
      throw new Error(`defineWebExtension(${extension.plugin}): easy screen '${id}' is not a component.`);
    }
  }

  const jobs = new Set<string>();
  for (const job of extension.jobs ?? []) {
    const where = `defineWebExtension(${extension.plugin}) job '${String(job?.id)}'`;
    if (!FEATURE_ID.test(job?.id ?? '') || job.id.length > 39) {
      throw new Error(`${where}: an id is up to 39 lowercase letters, digits and hyphens.`);
    }
    if (jobs.has(job.id)) {
      throw new Error(`${where}: this id is used twice.`);
    }
    jobs.add(job.id);
    if (!job.label?.en || !job.label?.ar) {
      throw new Error(`${where}: the label needs both English and Arabic.`);
    }
  }

  for (const slot of slots) {
    const where = `defineWebExtension(${extension.plugin}) slot '${String(slot?.slot)}'`;
    if (!WEB_EXTENSION_SLOTS.includes(slot?.slot)) {
      throw new Error(`${where}: there is no such place. Places: ${WEB_EXTENSION_SLOTS.join(', ')}.`);
    }
    if (typeof slot.skin !== 'string' || !/^[a-z0-9-]+\.[a-z0-9-]+$/.test(slot.skin)) {
      throw new Error(`${where}: skin must be the id of a skin this plugin ships, such as 'acme.harbour'.`);
    }
    if (typeof slot.component !== 'function' && typeof slot.component !== 'object') {
      throw new Error(`${where}: component is not a component.`);
    }
  }

  const actions = extension.actions ?? [];
  const actionIds = new Set<string>();
  for (const action of actions) {
    const where = `defineWebExtension(${extension.plugin}) action '${String(action?.id)}'`;
    if (typeof action?.id !== 'string' || !FEATURE_ID.test(action.id) || actionIds.has(action.id)) {
      throw new Error(`${where}: id must be a unique kebab-case name.`);
    }
    actionIds.add(action.id);
    if (typeof action.feature !== 'string' || !FEATURE_ID.test(action.feature)) {
      throw new Error(`${where}: feature must be a feature id.`);
    }
    const label = action.label ?? {};
    if (!(label.en ?? '').trim() || !(label.ar ?? '').trim()) {
      throw new Error(`${where}: label needs both English and Arabic.`);
    }
    if (typeof action.to !== 'string') {
      throw new Error(`${where}: to must be a path.`);
    }
  }

  const overlays = extension.overlays ?? [];
  const overlayIds = new Set<string>();
  for (const overlay of overlays) {
    const where = `defineWebExtension(${extension.plugin}) overlay '${String(overlay?.id)}'`;
    if (typeof overlay?.id !== 'string' || !FEATURE_ID.test(overlay.id) || overlayIds.has(overlay.id)) {
      throw new Error(`${where}: id must be a unique kebab-case name.`);
    }
    overlayIds.add(overlay.id);
    if (typeof overlay.feature !== 'string' || !FEATURE_ID.test(overlay.feature)) {
      throw new Error(`${where}: feature must be a feature id.`);
    }
    if (typeof overlay.component !== 'function' && typeof overlay.component !== 'object') {
      throw new Error(`${where}: component is not a component.`);
    }
  }

  const checkRecordItems = (kind: string, items: readonly (WebExtensionRecordTab | WebExtensionRecordLink)[]) => {
    const seen = new Set<string>();
    for (const item of items) {
      const where = `defineWebExtension(${extension.plugin}) ${kind} '${String(item?.id)}'`;
      if (typeof item?.id !== 'string' || !FEATURE_ID.test(item.id) || seen.has(item.id)) {
        throw new Error(`${where}: id must be a unique kebab-case name.`);
      }
      seen.add(item.id);
      if (typeof item.feature !== 'string' || !FEATURE_ID.test(item.feature)) {
        throw new Error(`${where}: feature must be a feature id.`);
      }
      if (!WEB_EXTENSION_RECORD_KINDS.includes(item.record)) {
        throw new Error(`${where}: record must be one of ${WEB_EXTENSION_RECORD_KINDS.join(', ')}.`);
      }
      const label = item.label ?? {};
      if (!(label.en ?? '').trim() || !(label.ar ?? '').trim()) {
        throw new Error(`${where}: label needs both English and Arabic.`);
      }
    }
  };
  const recordTabs = extension.recordTabs ?? [];
  checkRecordItems('record tab', recordTabs);
  for (const tab of recordTabs) {
    if (typeof tab.component !== 'function' && typeof tab.component !== 'object') {
      throw new Error(`defineWebExtension(${extension.plugin}) record tab '${tab.id}': component is not a component.`);
    }
  }
  const recordLinks = extension.recordLinks ?? [];
  checkRecordItems('record link', recordLinks);
  for (const link of recordLinks) {
    if (typeof link.to !== 'string' || link.to.trim() === '') {
      throw new Error(`defineWebExtension(${extension.plugin}) record link '${link.id}': to must be a path.`);
    }
  }

  return Object.freeze({
    plugin: extension.plugin,
    screens: Object.freeze({ ...extension.screens }),
    easyScreens: Object.freeze({ ...extension.easyScreens }),
    actions: Object.freeze(actions.map((action) => Object.freeze({ ...action }))),
    overlays: Object.freeze(overlays.map((overlay) => Object.freeze({ ...overlay }))),
    recordTabs: Object.freeze(recordTabs.map((tab) => Object.freeze({ ...tab }))),
    recordLinks: Object.freeze(recordLinks.map((link) => Object.freeze({ ...link }))),
    slots: Object.freeze(slots.map((slot) => Object.freeze({ ...slot }))),
    jobs: Object.freeze((extension.jobs ?? []).map((job) => Object.freeze({ ...job }))),
  });
}

/**
 * What wants the moment after sign-in (SDK 1.254): `setup`, a question the
 * plugin needs answered before it can help; `tour`, which can always wait.
 */
export type AfterSignInKind = 'setup' | 'tour';

export interface AfterSignInRequest {
  /** Unique within the plugin, kebab-case: `level-question`. */
  id: string;
  kind: AfterSignInKind;
  /** Whether you have something to show; `null` while you don't know yet. */
  wants: boolean | null;
}

export interface AfterSignInPlace {
  /** True while the moment is yours: show yourself. */
  active: boolean;
  /** Call it when the person has answered or closed you. */
  done: () => void;
}

const AfterSignInContext = createContext<((request: AfterSignInRequest) => AfterSignInPlace) | null>(null);

/** Provided by the host around every overlay. `use` is a hook, and always the same one. Plugins don't render it. */
export function AfterSignInHost({ use, children }: { use: (request: AfterSignInRequest) => AfterSignInPlace; children?: ReactNode }) {
  return createElement(AfterSignInContext.Provider, { value: use }, children);
}

/**
 * Take a place in the queue for the moment after sign-in (SDK 1.254), in an
 * overlay. At most one splash screen, question or tour opens for each sign-in,
 * so a person is never met by two:
 *
 * ```tsx
 * const place = useAfterSignIn({ id: 'level-question', kind: 'setup', wants: level === undefined ? null : level === null });
 * if (!place.active) return null;
 * return <LevelQuestion onAnswer={place.done} />;
 * ```
 *
 * Ask from the overlay's first render, with `wants: null` until you know. After
 * 3 seconds, or once the person starts to click or type, nothing opens and the
 * next sign-in is yours to ask again. It never opens for somebody who followed
 * a link, nor on a reload.
 */
export function useAfterSignIn(request: AfterSignInRequest): AfterSignInPlace {
  const usePlace = useContext(AfterSignInContext);
  if (usePlace === null) {
    throw new Error('useAfterSignIn() is only available inside an overlay the host renders.');
  }
  return usePlace(request);
}

const WhityHostContext = createContext<WhityHost | null>(null);

/** Provided by the host around every plugin web screen. Plugins don't render it. */
export function WhityHostProvider({ host, children }: { host: WhityHost; children?: ReactNode }) {
  return createElement(WhityHostContext.Provider, { value: host }, children);
}

/** The host, inside a plugin web screen. */
export function useWhityHost(): WhityHost {
  const host = useContext(WhityHostContext);
  if (host === null) {
    throw new Error('useWhityHost() is only available inside a plugin web screen the host renders.');
  }
  return host;
}

/** The live skin, inside a plugin web screen: `useWhityHost().skin`. */
export function useWhitySkin(): WhityHostSkin {
  return useWhityHost().skin;
}

/**
 * The relative-path rule {@link WhityHost.navigate} follows, shared so the host
 * and tests agree: `/x` stays as it is, `?a=1` changes only the query of the
 * page the screen is on (`currentPath`, when given and under `basePath`),
 * anything else hangs off `basePath`.
 */
export function resolveExtensionHref(basePath: string, to: string, currentPath?: string | null): string {
  if (to.startsWith('/')) {
    return to;
  }
  if (to.startsWith('?')) {
    const here =
      currentPath && (currentPath === basePath || currentPath.startsWith(`${basePath}/`)) ? currentPath : basePath;
    return `${here}${to}`;
  }
  const trimmed = to.replace(/^\.\/?/, '').replace(/^\/+/, '');
  return trimmed === '' ? basePath : `${basePath}/${trimmed}`;
}

/** How a plugin screen sits in the staff shell. */
export interface ScreenLayoutProps {
  /**
   * `'full'` takes the whole width of the content area instead of the
   * reading width (as the calendar does). Use it for wide tables, boards and
   * side-by-side editors.
   */
  width?: 'full';
  /**
   * Hide the sidebar, top bar, banners and phone tab bar while this screen is
   * showing, for work that needs the whole window: composing a paper,
   * scanning, a letter editor. Implies full width. The screen must give the
   * person its own way back (a Back or Done button), because the menu is gone.
   * In easy mode core's own bar stays, with Home and Leave easy mode (SDK 1.252).
   */
  focus?: boolean;
}

/**
 * Render anywhere in a plugin screen to change how the shell lays it out. It
 * is a hidden marker the shell's CSS reads, so the layout follows the screen:
 * it applies while the marker is mounted and goes away with it, including on
 * a sub-address of the same screen. Printing (window.print()) always hides
 * the shell; hide the screen's own controls with Tailwind's `print:hidden`.
 */
export function ScreenLayout({ width, focus }: ScreenLayoutProps) {
  return createElement('span', {
    hidden: true,
    'data-whity-screen-layout': '',
    'data-full-width': width === 'full' || focus ? '' : undefined,
    'data-whity-focus': focus ? '' : undefined,
  });
}

/**
 * Times one job on a screen (SDK 1.259): it starts when `started` turns true,
 * and the function it answers ends it. Call that when the work is saved. For
 * one record after another on the same screen, give the record's id instead:
 * another id starts another job.
 *
 *     const saved = useWhityJob('write-question', text !== '');
 *     // after the save succeeded:
 *     saved();
 */
export function useWhityJob(id: string, started: boolean | string | number | null = true): () => void {
  const host = useWhityHost();
  const job = useRef<{ of: boolean | string | number; running: WhityJob } | null>(null);
  const start = useRef(host.job);
  useEffect(() => {
    start.current = host.job;
  });
  useEffect(() => {
    // A failed save turns `started` off and on again: that is still the same job.
    if (started === null || started === false || job.current?.of === started) return;
    job.current = { of: started, running: start.current(id) };
  }, [id, started]);

  return useCallback(() => {
    job.current?.running.done();
    job.current = null;
  }, []);
}
