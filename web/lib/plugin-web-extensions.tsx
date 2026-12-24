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

import { Component, Suspense, createContext, useCallback, useContext, useLayoutEffect, useMemo, useState, type ErrorInfo, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import {
  AfterSignInHost,
  WhityHostProvider,
  resolveExtensionHref,
  type AfterSignInPlace,
  type AfterSignInRequest,
  type WebExtension,
  type WebExtensionAction,
  type WebExtensionOverlay,
  type WebExtensionRecordKind,
  type WebExtensionRecordLink,
  type WebExtensionRecordTab,
  type WebExtensionScreen,
  type WebExtensionSlot,
  type WebExtensionSlotName,
  type WhityHost,
  type WhityHostTheme,
  type WhityToastTone,
} from '@whity/plugin-sdk/web';
import { EasyOr } from '@/components/easy/easy-parts';
import { useEasyMode } from '@/lib/easy-mode';
import { useHostSkin } from '@/lib/host-skin';
import { startJob } from '@/lib/look-jobs';
import { useOptionalThemeMode } from '@/lib/theme-mode-context';
import { useBranding } from '@/lib/branding-context';
import { resolveText, type LocalizedText, type PluginFeature } from '@whity/plugin-sdk';
import { useDateLocale } from '@whity/features/datetime';
import { useLanguageCode } from '@whity/features/i18n';
import { useAfterSignIn } from '@/lib/after-sign-in';
import { useAuth } from '@/lib/auth-context';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useOptionalPluginFeatures } from '@/lib/plugin-features-context';
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { ICONS, type IconName } from '@whity/ui/icon-map';
import { TabsContent, TabsTrigger } from '@whity/ui/tabs';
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
    registerPluginScreen(featureId, hostedScreen(screen, assets, extension.plugin, extension.easyScreens?.[featureId]));
  }
  if (!extensions.some((known) => known.plugin === extension.plugin)) {
    extensions.push(extension);
    extensionAssets.set(extension.plugin, assets);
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
  return visibleForFeatures(overlays, features, can).map(({ item, feature }) => ({ overlay: item, feature }));
}

/**
 * The items whose feature is in the person's list and whose permission, when
 * they name one, the person holds; each with its feature. Fail closed.
 */
function visibleForFeatures<T extends { feature: string; permission?: string }>(
  items: readonly T[],
  features: readonly PluginFeature[],
  can: (permission: string) => boolean
): { item: T; feature: PluginFeature }[] {
  const byId = new Map(features.map((feature) => [feature.id, feature]));
  return items.flatMap((item) => {
    const feature = byId.get(item.feature);
    if (feature === undefined || (item.permission !== undefined && !can(item.permission))) {
      return [];
    }
    return [{ item, feature }];
  });
}

/** A record tab with the plugin that declared it. */
export interface RegisteredWebExtensionRecordTab extends WebExtensionRecordTab {
  plugin: string;
  assets: string;
}

/** A record link with the plugin that declared it. */
export interface RegisteredWebExtensionRecordLink extends WebExtensionRecordLink {
  plugin: string;
}

/** Every plugin's tabs for one kind of core record page, in registration order. */
export function registeredWebExtensionRecordTabs(record: WebExtensionRecordKind): RegisteredWebExtensionRecordTab[] {
  return extensions.flatMap((extension) =>
    (extension.recordTabs ?? [])
      .filter((tab) => tab.record === record)
      .map((tab) => ({
        ...tab,
        plugin: extension.plugin,
        assets: extensionAssets.get(extension.plugin) ?? pluginAssetsPath(extension.plugin),
      }))
  );
}

/** Every plugin's links for one kind of core record, in registration order. */
export function registeredWebExtensionRecordLinks(record: WebExtensionRecordKind): RegisteredWebExtensionRecordLink[] {
  return extensions.flatMap((extension) =>
    (extension.recordLinks ?? [])
      .filter((link) => link.record === record)
      .map((link) => ({ ...link, plugin: extension.plugin }))
  );
}

/** Where a record link goes for one record: `{id}` filled, relative to its feature or an app address. */
export function webExtensionRecordLinkHref(link: WebExtensionRecordLink, recordId: number): string {
  return resolveExtensionHref(featureHref(link.feature), link.to.split('{id}').join(String(recordId)));
}

/** The tab value a plugin tab uses, so it never collides with core's own (`agenda`, …). */
export function webExtensionRecordTabValue(tab: { plugin: string; id: string }): string {
  return `plugin:${tab.plugin}:${tab.id}`;
}

/** True when a plugin web extension renders this feature, sub-paths included. */
export function isWebExtensionScreen(featureId: string): boolean {
  return extensionScreens.has(featureId);
}

/** The slot component for a place while its skin is in use, or null. The first plugin registered wins. */
export function useSkinSlot(name: WebExtensionSlotName): (WebExtensionSlot & { plugin: string; assets: string }) | null {
  const skin = useBranding().skin?.id ?? null;
  if (skin === null) return null;
  for (const extension of extensions) {
    const slot = extension.slots?.find((item) => item.slot === name && item.skin === skin);
    if (slot) return { ...slot, plugin: extension.plugin, assets: extensionAssets.get(extension.plugin) ?? pluginAssetsPath(extension.plugin) };
  }
  return null;
}

/**
 * One of core's named places (WHIT-1722). Works signed out, so it gives the
 * component the look and the language, never the person or their session.
 */
export function SkinSlot({ name, className }: { name: WebExtensionSlotName; className?: string }): ReactNode {
  const slot = useSkinSlot(name);
  const skin = useHostSkin();
  const { dir } = useDirection();
  const language = useLanguageCode() ?? 'en';
  if (slot === null) return null;
  const Content = slot.component;
  return (
    <div data-skin-slot={name} className={className}>
      <ExtensionBoundary name={`${slot.plugin}/${name}`}>
        <Content skin={skin} language={language} direction={dir} asset={(file) => pluginAssetHref(slot.assets, file)} />
      </ExtensionBoundary>
    </div>
  );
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
}

/**
 * Wrap a plugin screen so it renders inside {@link WhityHostProvider}. Built
 * once per registration, at module level, so the component identity is stable
 * across renders.
 */
function hostedScreen(Screen: WebExtensionScreen, assets: string, plugin: string, Easy?: WebExtensionScreen): PluginScreenComponent {
  function HostedExtensionScreen({ feature }: { feature: PluginFeature }) {
    return (
      <ExtensionHost feature={feature} assets={assets} plugin={plugin}>
        {Easy ? (
          <EasyOr easy={<Easy feature={feature} />}>
            <Screen feature={feature} />
          </EasyOr>
        ) : (
          <Screen feature={feature} />
        )}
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

function ExtensionHost({ feature, assets, plugin, children }: { feature: PluginFeature; assets: string; plugin: string; children: ReactNode }) {
  const { user } = useAuth();
  const { has } = useCapabilitiesContext();
  const { dir } = useDirection();
  const language = useLanguageCode() ?? 'en';
  const dateLocale = useDateLocale();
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

  const skin = useHostSkin();
  const compared = skin.compared === true;
  const job = useCallback((id: string) => startJob(compared, `${plugin}:${id}`), [compared, plugin]);
  const easy = useEasyMode();
  const themeMode = useOptionalThemeMode();
  const theme = useMemo<WhityHostTheme>(
    () => ({ mode: themeMode?.resolved ?? 'light', preference: themeMode?.preference ?? 'system', set: (preference) => themeMode?.setPreference(preference) }),
    [themeMode]
  );
  const host = useMemo<WhityHost>(
    () => ({
      skin,
      easy,
      theme,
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
      dateLocale,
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
      job,
    }),
    [job, skin, easy, theme, user, language, dateLocale, dir, has, toast, text, basePath, pathname, path, search, navigate, href, asset]
  );

  return <WhityHostProvider host={host}>{children}</WhityHostProvider>;
}

/**
 * Drops a plugin overlay or tab that throws, so a broken one never takes a
 * core page down with it. The page carries on; the error goes to the console for whoever
 * runs the installation.
 */
class ExtensionBoundary extends Component<{ name: string; children: ReactNode }, { failed: boolean }> {
  state = { failed: false };

  static getDerivedStateFromError(): { failed: boolean } {
    return { failed: true };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    console.error(`Plugin ${this.props.name} stopped:`, error, info.componentStack);
  }

  render(): ReactNode {
    return this.state.failed ? null : this.props.children;
  }
}

/** An overlay's way into the queue after sign-in, under its own name so two plugins never share a place. */
function useOverlayPlace({ id, kind, wants }: AfterSignInRequest): AfterSignInPlace {
  const overlay = useContext(OverlayName);
  // Core's own kinds are not for plugins, whatever a plugin built without types says.
  return useAfterSignIn({ id: `${overlay}/${id}`, kind: kind === 'tour' ? 'tour' : 'setup', wants });
}

const OverlayName = createContext('');

/**
 * Stands in while an overlay's code is still coming, so a splash doesn't take
 * the turn of a question that hasn't had the chance to ask. The parent hears it
 * too and holds on until after the overlays' own first effects.
 */
function OverlaysComing({ onChange }: { onChange: (coming: boolean) => void }) {
  useAfterSignIn({ id: 'plugins-coming', kind: 'setup', wants: null });
  useLayoutEffect(() => {
    onChange(true);
    return () => onChange(false);
  }, [onChange]);
  return null;
}

/**
 * Every plugin overlay this person may see (a tour's step card, say), mounted
 * once in the shell beside the page. Hidden for printing and in focus mode
 * with the rest of the shell chrome. Each gets the same host a screen gets,
 * with its feature's base path, and every page's {@link WhityHost.pathname}.
 */
export function WebExtensionOverlays(): ReactNode {
  const plugins = useOptionalPluginFeatures();
  const features = plugins?.features;
  const { has } = useCapabilitiesContext();
  const visible = useMemo(
    () => visibleWebExtensionOverlays(registeredWebExtensionOverlays(), features ?? [], has),
    [features, has]
  );
  // An overlay mounts only when the features are known and its code is here. Until
  // then nothing that goes after a plugin's question may take the moment after sign-in.
  const [coming, setComing] = useState(false);
  const unknown = plugins?.isLoading === true && registeredWebExtensionOverlays().length > 0;
  useAfterSignIn({ id: 'plugins', kind: 'setup', wants: unknown || coming ? null : false });

  if (visible.length === 0) {
    return null;
  }

  return (
    <div data-shell-chrome="" data-plugin-overlays="" className="contents print:hidden">
      <Suspense fallback={<OverlaysComing onChange={setComing} />}>
        {visible.map(({ overlay, feature }) => {
          const Overlay = overlay.component;
          const name = `${overlay.plugin}/${overlay.id}`;
          return (
            <ExtensionBoundary key={name} name={name}>
              <ExtensionHost feature={feature} assets={overlay.assets} plugin={overlay.plugin}>
                <OverlayName.Provider value={name}>
                  <AfterSignInHost use={useOverlayPlace}>
                    <Overlay feature={feature} />
                  </AfterSignInHost>
                </OverlayName.Provider>
              </ExtensionHost>
            </ExtensionBoundary>
          );
        })}
      </Suspense>
    </div>
  );
}

function useVisibleRecordItems<T extends { feature: string; permission?: string }>(
  items: readonly T[]
): { item: T; feature: PluginFeature }[] {
  const features = useOptionalPluginFeatures()?.features;
  // The hook core screens already use, so a screen's own tests mock one thing.
  const { has } = useCapabilities();
  return useMemo(() => visibleForFeatures(items, features ?? [], has), [items, features, has]);
}

function useRecordTabs(record: WebExtensionRecordKind) {
  const tabs = useMemo(() => registeredWebExtensionRecordTabs(record), [record]);
  return useVisibleRecordItems(tabs);
}

/**
 * Plugins' tab triggers for a core record page, rendered inside the page's
 * own `<TabsList>` after core's tabs. Nothing when no plugin adds one.
 */
export function ExtensionRecordTabTriggers({ record }: { record: WebExtensionRecordKind }): ReactNode {
  const visible = useRecordTabs(record);
  const language = useLanguageCode() ?? 'en';
  return visible.map(({ item }) => (
    <TabsTrigger key={webExtensionRecordTabValue(item)} value={webExtensionRecordTabValue(item)} data-plugin-tab={item.id}>
      {resolveText(item.label, language) ?? item.id}
    </TabsTrigger>
  ));
}

/**
 * Plugins' tab panels for a core record page, rendered inside the page's own
 * `<Tabs>`. Each gets the host, with its feature, and the record's id; one
 * that throws is dropped and the page carries on.
 */
export function ExtensionRecordTabContents({
  record,
  recordId,
  className,
}: {
  record: WebExtensionRecordKind;
  recordId: number;
  className?: string;
}): ReactNode {
  const visible = useRecordTabs(record);
  return visible.map(({ item, feature }) => {
    const Tab = item.component;
    const value = webExtensionRecordTabValue(item);
    return (
      <TabsContent key={value} value={value} className={className}>
        <ExtensionBoundary name={`${item.plugin}/${item.id}`}>
          <Suspense fallback={null}>
            <ExtensionHost feature={feature} assets={item.assets} plugin={item.plugin}>
              <Tab feature={feature} recordId={recordId} />
            </ExtensionHost>
          </Suspense>
        </ExtensionBoundary>
      </TabsContent>
    );
  });
}

/**
 * Plugins' links for one core record, as small outline buttons beside the
 * record's own. Nothing when no plugin adds one.
 */
export function ExtensionRecordLinks({
  record,
  recordId,
}: {
  record: WebExtensionRecordKind;
  recordId: number;
}): ReactNode {
  const links = useMemo(() => registeredWebExtensionRecordLinks(record), [record]);
  const visible = useVisibleRecordItems(links);
  const language = useLanguageCode() ?? 'en';
  return visible.map(({ item }) => (
    <Button key={`${item.plugin}/${item.id}`} asChild variant="outline" size="sm">
      <Link href={webExtensionRecordLinkHref(item, recordId)} data-plugin-link={item.id}>
        {item.icon !== undefined && item.icon in ICONS && <Icon name={item.icon as IconName} />}
        {resolveText(item.label, language) ?? item.id}
      </Link>
    </Button>
  ));
}
