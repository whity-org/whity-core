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

import { useCallback, useMemo, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import {
  WhityHostProvider,
  resolveExtensionHref,
  type WebExtension,
  type WebExtensionAction,
  type WebExtensionScreen,
  type WhityHost,
  type WhityToastTone,
} from '@whity/plugin-sdk/web';
import { resolveText, type LocalizedText, type PluginFeature } from '@whity/plugin-sdk';
import { useLanguageCode } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { useDirection } from '@/lib/direction-context';
import { useToast } from '@/lib/toast-context';
import { apiFetch } from '@/lib/api/client';
import { featureHref } from '@/lib/plugin-record-route';
import { registerPluginScreen, type PluginScreenComponent } from '@/lib/plugin-ui-registry';

/** Which plugin registered which feature's screen. */
const extensionScreens = new Map<string, string>();

/** The extensions registered in this browser, in registration order. */
const extensions: WebExtension[] = [];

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
  if (!extensions.some((known) => known.plugin === extension.plugin)) {
    extensions.push(extension);
  }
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
  extensions.length = 0;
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
      path,
      search,
      navigate,
      href,
      asset,
    }),
    [user, language, dir, has, toast, text, basePath, path, search, navigate, href, asset]
  );

  return <WhityHostProvider host={host}>{children}</WhityHostProvider>;
}
