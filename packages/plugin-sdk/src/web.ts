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
import { createContext, createElement, useContext, type ComponentType, type ReactNode } from 'react';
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

/** What the host gives a plugin screen. */
export interface WhityHost {
  /** The signed-in person, or null while the host is still finding out. */
  user: WhityHostUser | null;
  /** The reading language's code, such as `en` or `ar`. */
  language: string;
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

/** Which "No workspace yet" screen the backend says applies. */
export type WelcomeState = 'create' | 'waiting' | 'needs_invite';

/** A workspace the person already has a place in that isn't active yet. */
export interface WelcomeWaitingWorkspace {
  name: string;
  /** `invited` (waiting for an administrator) or `suspended`. */
  status: string;
}

/**
 * What a plugin's "No workspace yet" page receives. The person has no session
 * yet, only the short-lived sign-in the identity provider left, so there is no
 * {@link WhityHost} here: the props are all the host gives.
 */
export interface WelcomeSlotProps {
  /** Which screen applies now. The page renders only for the states it asked for. */
  state: WelcomeState;
  /** The address the identity provider verified. */
  email: string;
  /** A name to start the workspace's name with (the person's own), when creating. */
  suggestedName: string;
  /** Places still waiting, for `waiting`. */
  workspaces: readonly WelcomeWaitingWorkspace[];
  /** The reading language's code, such as `en` or `ar`. */
  language: string;
  /** The page's direction. */
  direction: 'ltr' | 'rtl';
  /** The text of a bilingual value in the reading language. */
  text: (value: LocalizedText | string | null | undefined) => string;
  /** The address of a file from the plugin's `web/public/` folder. */
  asset: (file: string) => string;
  /**
   * Create the workspace through core's `POST /api/v1/auth/sso/workspace`,
   * which re-checks every gate itself. `details` is what the product asks of
   * a new workspace besides its name (at most 4 KB of JSON); core keeps none of
   * it and hands it to the plugin's PHP in `workspace.self_provisioned`, with
   * the profile and the address the provider verified.
   *
   * On success the host signs the person in and takes them on, and the promise
   * resolves to `{ ok: true }`. When the workspace waits for approval it
   * resolves to `{ ok: true, waiting: true }` and the page shows `waiting`.
   * Otherwise it resolves to `{ ok: false, code }`: `name_required`,
   * `name_too_long`, `invalid_details`, `invalid_locale`, `invalid_colour`,
   * `expired`, `not_allowed` or `busy`.
   */
  create: (input: WelcomeCreateInput) => Promise<WelcomeCreateResult>;
  /** Ask the backend again which screen applies (after a change elsewhere). */
  reload: () => Promise<void>;
  /** Leave: back to sign-in, for another account or to start over. */
  signInAgain: () => void;
}

/** What {@link WelcomeSlotProps.create} sends. */
export interface WelcomeCreateInput {
  name: string;
  /** The workspace's main language, `en` or `ar`. */
  locale?: string;
  /** `#rrggbb`, or empty for the default colour. */
  mainColor?: string;
  /** The product's own questions for a new workspace. */
  details?: Readonly<Record<string, unknown>>;
}

/** What {@link WelcomeSlotProps.create} answers. */
export type WelcomeCreateResult = { ok: true; waiting?: boolean } | { ok: false; code: string };

/**
 * A plugin's own "No workspace yet" page (`/welcome`), shown after a sign-in
 * with the instance's identity provider that found no workspace. It replaces
 * core's card for the states it names and core's card stays for the rest,
 * and always for an expired sign-in. A build may have only one. If it throws,
 * the host shows core's card instead.
 */
export interface WebExtensionWelcome {
  component: ComponentType<WelcomeSlotProps>;
  /** The states it renders. Default: `create` and `needs_invite`. */
  states?: readonly WelcomeState[];
}

/** A plugin's web extension. */
export interface WebExtension {
  /** The plugin's name, as its PHP `getName()` answers. */
  plugin: string;
  /** Screens by the feature id they render. */
  screens: Readonly<Record<string, WebExtensionScreen>>;
  /** Rows for Ctrl+K's Actions (optional). */
  actions?: readonly WebExtensionAction[];
  /** Things shown over every page, such as tours (optional). */
  overlays?: readonly WebExtensionOverlay[];
  /** The plugin's own "No workspace yet" page (optional, one per build). */
  welcome?: WebExtensionWelcome;
}

const WELCOME_STATES: readonly WelcomeState[] = ['create', 'waiting', 'needs_invite'];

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
  if (ids.length === 0) {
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

  let welcome: WebExtensionWelcome | undefined;
  if (extension.welcome !== undefined) {
    const where = `defineWebExtension(${extension.plugin}) welcome`;
    const { component, states = ['create', 'needs_invite'] } = extension.welcome ?? {};
    if (typeof component !== 'function' && typeof component !== 'object') {
      throw new Error(`${where}: component is not a component.`);
    }
    if (!Array.isArray(states) || states.length === 0 || states.some((state) => !WELCOME_STATES.includes(state))) {
      throw new Error(`${where}: states must name some of ${WELCOME_STATES.join(', ')}.`);
    }
    welcome = Object.freeze({ component, states: Object.freeze([...new Set(states)]) });
  }

  return Object.freeze({
    plugin: extension.plugin,
    screens: Object.freeze({ ...extension.screens }),
    actions: Object.freeze(actions.map((action) => Object.freeze({ ...action }))),
    overlays: Object.freeze(overlays.map((overlay) => Object.freeze({ ...overlay }))),
    ...(welcome === undefined ? {} : { welcome }),
  });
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
