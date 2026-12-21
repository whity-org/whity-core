'use client';

/**
 * The host half of plugin web extensions (`@whity/plugin-sdk/web`).
 *
 * A plugin's `web/whity-web-extension.tsx` is compiled into this app by the
 * build (`scripts/plugin-web-extensions.mjs` writes
 * `lib/generated/plugin-web-extensions.tsx`, which calls
 * {@link registerWebExtension} for each one). Registering puts every screen in
 * the same plugin UI registry `lib/plugin-screens.tsx` uses, so the feature
 * host at `/admin/x/[featureId]` renders it exactly as it renders an
 * app-registered override, and the same rule holds: the server's
 * permission-filtered feature list decides whether it renders at all.
 *
 * What an extension adds over an app-registered override:
 *
 *   - it lives in the plugin's repository, not in this app's source;
 *   - it gets {@link WhityHost} through `useWhityHost()`, so it never imports
 *     this app's modules;
 *   - it owns every address under its feature (`/admin/x/<id>/…`), which the
 *     record route and the deeper catch-all hand to it (see
 *     {@link isWebExtensionScreen}).
 */

import { Component, Suspense, useCallback, useMemo, type ErrorInfo, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import {
  WhityHostProvider,
  resolveExtensionHref,
  type WebExtension,
  type WebExtensionAction,
  type WebExtensionOverlay,
  type WebExtensionScreen,
  type WebExtensionWelcome,
  type WhityHost,
  type WhityToastTone,
} from '@whity/plugin-sdk/web';
import { resolveText, type LocalizedText, type PluginFeature } from '@whity/plugin-sdk';
import { useLanguageCode } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { useOptionalPluginFeatures } from '@/lib/plugin-features-context';
import { useDirection } from '@/lib/direction-context';
import { useToast } from '@/lib/toast-context';
import { apiFetch } from '@/lib/api/client';
import { featureHref } from '@/lib/plugin-record-route';
import { registerPluginScreen, type PluginScreenComponent } from '@/lib/plugin-ui-registry';

/** Which plugin registered which feature's screen. */
const extensionScreens = new Map<string, string>();

/** The extensions registered in this browser, in registration order. */
const extensions: WebExtension[] = [];

/** The one "No workspace yet" page a plugin may fill ({@link registeredWelcomeSlot}). */
let welcomeSlot: RegisteredWelcomeSlot | null = null;

/**
 * Register a plugin's web extension. Called by the generated registrations;
 * an app never calls it by hand.
 *
 * Two plugins claiming one feature id is a build mistake, not a choice to make
 * quietly at run time, so it throws and names both.
 */
export function registerWebExtension(extension: WebExtension, options: { folder?: string } = {}): void {
  const assets = pluginAssetsPath(options.folder ?? extension.plugin);
  for (const [featureId, screen] of Object.entries(extension.screens)) {
    const owner = extensionScreens.get(featureId);
    if (owner !== undefined && owner !== extension.plugin) {
      throw new Error(
        `Plugin web extensions: '${featureId}' is claimed by both ${owner} and ${extension.plugin}.`
      );
    }
    extensionScreens.set(featureId, extension.plugin);
    registerPluginScreen(featureId, hostedScreen(screen, assets));
  }
  if (extension.welcome !== undefined) {
    if (welcomeSlot !== null && welcomeSlot.plugin !== extension.plugin) {
      throw new Error(
        `Plugin web extensions: the "No workspace yet" page is claimed by both ${welcomeSlot.plugin} and ${extension.plugin}.`
      );
    }
    welcomeSlot = { ...extension.welcome, plugin: extension.plugin, assets };
  }
  if (!extensions.some((known) => known.plugin === extension.plugin)) {
    extensions.push(extension);
    extensionAssets.set(extension.plugin, assets);
  }
}

/** The "No workspace yet" page a plugin registered, with where its assets are. */
export interface RegisteredWelcomeSlot extends WebExtensionWelcome {
  plugin: string;
  assets: string;
}


/** The plugin's own "No workspace yet" page, or null when no extension in this build has one. */
export function registeredWelcomeSlot(): RegisteredWelcomeSlot | null {
  return welcomeSlot;
}

/** A palette action with the plugin that declared it. */
export interface RegisteredWebExtensionAction extends WebExtensionAction {
  plugin: string;
}

/**
 * Every plugin's Ctrl+K actions, in registration order. The palette lists one
 * only when its feature is in the person's feature list and they hold its
 * permission ({@link visibleWebExtensionActions}).
 */
export function registeredWebExtensionActions(): RegisteredWebExtensionAction[] {
  return extensions.flatMap((extension) =>
    (extension.actions ?? []).map((action) => ({ ...action, plugin: extension.plugin }))
  );
}

/**
 * The actions this person may see: their feature is one the server gave them,
 * and they hold the action's own permission when it names one. Fail closed:
 * `can` answers false until permissions load.
 */
export function visibleWebExtensionActions(
  actions: readonly RegisteredWebExtensionAction[],
  featureIds: ReadonlySet<string>,
  can: (permission: string) => boolean
): RegisteredWebExtensionAction[] {
  return actions.filter(
    (action) => featureIds.has(action.feature) && (action.permission === undefined || can(action.permission))
  );
}

/** Where an action goes: relative to its feature, or an app address. */
export function webExtensionActionHref(action: WebExtensionAction): string {
  return resolveExtensionHref(featureHref(action.feature), action.to);
}

/** An overlay with the plugin that declared it. */
export interface RegisteredWebExtensionOverlay extends WebExtensionOverlay {
  plugin: string;
  /** Where the build copied the plugin's `web/public/`. */
  assets: string;
}

/** The plugin folder each extension was registered from, for its overlays' assets. */
const extensionAssets = new Map<string, string>();

/** Every plugin's overlays, in registration order. */
export function registeredWebExtensionOverlays(): RegisteredWebExtensionOverlay[] {
  return extensions.flatMap((extension) =>
    (extension.overlays ?? []).map((overlay) => ({
      ...overlay,
      plugin: extension.plugin,
      assets: extensionAssets.get(extension.plugin) ?? pluginAssetsPath(extension.plugin),
    }))
  );
}

/**
 * The overlays this person may see, each with its feature: the feature is one
 * the server gave them, and they hold the overlay's own permission when it
 * names one. Fail closed: `can` answers false until permissions load.
 */
export function visibleWebExtensionOverlays(
  overlays: readonly RegisteredWebExtensionOverlay[],
  features: readonly PluginFeature[],
  can: (permission: string) => boolean
): { overlay: RegisteredWebExtensionOverlay; feature: PluginFeature }[] {
  const byId = new Map(features.map((feature) => [feature.id, feature]));
  return overlays.flatMap((overlay) => {
    const feature = byId.get(overlay.feature);
    if (feature === undefined || (overlay.permission !== undefined && !can(overlay.permission))) {
      return [];
    }
    return [{ overlay, feature }];
  });
}

/** True when a plugin web extension renders this feature, sub-paths included. */
export function isWebExtensionScreen(featureId: string): boolean {
  return extensionScreens.has(featureId);
}

/** The registered extensions (for the admin's diagnostics and tests). */
export function registeredWebExtensions(): readonly WebExtension[] {
  return extensions;
}

/** Forget every registration. Tests only. */
export function resetWebExtensionsForTests(): void {
  extensionScreens.clear();
  extensionAssets.clear();
  extensions.length = 0;
  welcomeSlot = null;
}

/**
 * Wrap a plugin screen so it renders inside {@link WhityHostProvider}. Built
 * once per registration, at module level, so the component identity is stable
 * across renders.
 */
function hostedScreen(Screen: WebExtensionScreen, assets: string): PluginScreenComponent {
  function HostedExtensionScreen({ feature }: { feature: PluginFeature }) {
    return (
      <ExtensionHost feature={feature} assets={assets}>
        <Screen feature={feature} />
      </ExtensionHost>
    );
  }
  HostedExtensionScreen.displayName = `HostedExtensionScreen(${Screen.displayName ?? Screen.name ?? 'Screen'})`;
  return HostedExtensionScreen;
}

/**
 * Where the build copied a plugin's `web/public/` (web/scripts/plugin-web-extensions.mjs):
 * `/plugin-assets/<folder>`.
 */
export function pluginAssetsPath(folder: string): string {
  return `/plugin-assets/${encodeURIComponent(folder)}`;
}

/** The address of `file` under a plugin's assets; a leading `/` or `./` is ignored, `..` is refused. */
export function pluginAssetHref(assets: string, file: string): string {
  const parts = file.replace(/^(\.?\/)+/, '').split('/').filter((part) => part !== '' && part !== '.');
  if (parts.some((part) => part === '..')) {
    throw new Error(`host.asset: '${file}' leaves the plugin's assets.`);
  }
  return `${assets}/${parts.map(encodeURIComponent).join('/')}`;
}

/** The segments of `pathname` after `basePath`, decoded; empty when there are none. */
export function extensionPath(pathname: string | null, basePath: string): string[] {
  if (pathname === null || (pathname !== basePath && !pathname.startsWith(`${basePath}/`))) {
    return [];
  }
  return pathname
    .slice(basePath.length)
    .split('/')
    .filter((segment) => segment !== '')
    .map((segment) => {
      try {
        return decodeURIComponent(segment);
      } catch {
        return segment;
      }
    });
}

function ExtensionHost({ feature, assets, children }: { feature: PluginFeature; assets: string; children: ReactNode }) {
  const { user } = useAuth();
  const { has } = useCapabilitiesContext();
  const { dir } = useDirection();
  const language = useLanguageCode() ?? 'en';
  const { addToast } = useToast();
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();
  // A copy: the screen may read and edit it freely without touching the router's.
  const search = useMemo(() => new URLSearchParams(searchParams?.toString() ?? ''), [searchParams]);

  const basePath = featureHref(feature.id);
  const path = useMemo(() => extensionPath(pathname, basePath), [pathname, basePath]);

  const href = useCallback((to: string) => resolveExtensionHref(basePath, to, pathname), [basePath, pathname]);
  const navigate = useCallback(
    (to: string, options?: { replace?: boolean }) => {
      const target = resolveExtensionHref(basePath, to, pathname);
      if (options?.replace) {
        router.replace(target);
      } else {
        router.push(target);
      }
    },
    [basePath, pathname, router]
  );
  const asset = useCallback((file: string) => pluginAssetHref(assets, file), [assets]);
  const toast = useCallback(
    (message: string, tone: WhityToastTone = 'info') => addToast(message, tone),
    [addToast]
  );
  const text = useCallback(
    (value: LocalizedText | string | null | undefined) =>
      typeof value === 'string' ? value : (resolveText(value, language) ?? ''),
    [language]
  );

  const host = useMemo<WhityHost>(
    () => ({
      user:
        user === null
          ? null
          : {
              id: user.id,
              email: user.email,
              displayName: user.display_name ?? null,
              workspaceId: user.tenant_id,
            },
      language,
      direction: dir,
      can: has,
      request: apiFetch,
      toast,
      text,
      basePath,
      pathname: pathname ?? '',
      path,
      search,
      navigate,
      href,
      asset,
    }),
    [user, language, dir, has, toast, text, basePath, pathname, path, search, navigate, href, asset]
  );

  return <WhityHostProvider host={host}>{children}</WhityHostProvider>;
}

/**
 * Drops an overlay that throws, so a broken tour never takes a core page down
 * with it. The page carries on; the error goes to the console for whoever
 * runs the installation.
 */
class OverlayBoundary extends Component<{ name: string; children: ReactNode }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError(): { failed: boolean } {
    return { failed: true };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    console.error(`Plugin overlay ${this.props.name} stopped:`, error, info.componentStack);
  }

  render(): ReactNode {
    return this.state.failed ? null : this.props.children;
  }
}

/**
 * Every plugin overlay this person may see (a tour's step card, say), mounted
 * once in the shell beside the page. Hidden for printing and in focus mode
 * with the rest of the shell chrome. Each gets the same host a screen gets,
 * with its feature's base path, and every page's {@link WhityHost.pathname}.
 */
export function WebExtensionOverlays(): ReactNode {
  const features = useOptionalPluginFeatures()?.features;
  const { has } = useCapabilitiesContext();
  const visible = useMemo(
    () => visibleWebExtensionOverlays(registeredWebExtensionOverlays(), features ?? [], has),
    [features, has]
  );

  if (visible.length === 0) {
    return null;
  }

  return (
    <div data-shell-chrome="" data-plugin-overlays="" className="contents print:hidden">
      <Suspense fallback={null}>
        {visible.map(({ overlay, feature }) => {
          const Overlay = overlay.component;
          const name = `${overlay.plugin}/${overlay.id}`;
          return (
            <OverlayBoundary key={name} name={name}>
              <ExtensionHost feature={feature} assets={overlay.assets}>
                <Overlay feature={feature} />
              </ExtensionHost>
            </OverlayBoundary>
          );
        })}
      </Suspense>
    </div>
  );
}
