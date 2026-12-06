'use client';

/**
 * The Platform console's frame (WHIT-1519, design section 45 §4.4, MK.2):
 * Operations › Platform, in the workspace that owns the platform. It loads the
 * platform once for every tab; a workspace without one is offered to start it.
 *
 * Each tab is its own page, so a link or a reload lands on the same one. Screens
 * that plugins add to the platform come after core's, each on its own address.
 */

import { createContext, useContext, useEffect, useRef, type ReactNode } from 'react';
import { useRouter } from 'next/navigation';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { StartPlatform } from '@/components/platform/start-platform';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useNavigation } from '@/lib/navigation-context';
import { PLATFORM_READ, platformApi, type Platform } from '@/lib/platform/api';
import { usePluginFeatures } from '@/lib/plugin-features-context';
import { useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useLocalName } from './bits';

interface Loaded {
  platform: Platform;
  refetch: () => void;
}

const PlatformContext = createContext<Loaded | null>(null);

/** The workspace's platform; only under {@link PlatformFrame}. */
export function usePlatform(): Loaded {
  const loaded = useContext(PlatformContext);
  if (loaded === null) throw new Error('usePlatform() is only for pages of the Platform console');
  return loaded;
}

export function PlatformFrame({ children }: { children: ReactNode }) {
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const mayRead = has(PLATFORM_READ);
  const { refresh: refreshMenu } = useNavigation();
  const platform = useFetch(() => (mayRead ? platformApi.platform() : Promise.resolve(null)), [mayRead]);
  const area = t('marketplace.area', 'the platform');

  if (loading || (mayRead && platform.loading && platform.data === null)) {
    return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }
  if (!mayRead) return <NoAccess area={area} permission={PLATFORM_READ} />;
  if (platform.error) {
    return <LoadProblem forbidden={platform.forbidden} message={t('marketplace.error.load', 'The platform could not be loaded.')} onRetry={() => void platform.refetch()} area={area} />;
  }
  if (platform.data === null) {
    return (
      <StartPlatform
        onStarted={() => {
          void platform.refetch();
          // Platform is in the menu from now on.
          void refreshMenu();
        }}
      />
    );
  }

  return <PlatformContext.Provider value={{ platform: platform.data, refetch: () => void platform.refetchSilent() }}>{children}</PlatformContext.Provider>;
}

export type PlatformTab = 'vendors' | 'plans' | 'categories' | 'rules' | 'reports' | 'settings';
const TABS: PlatformTab[] = ['vendors', 'plans', 'categories', 'rules', 'reports', 'settings'];

/** A tab's page: the platform's name, the tabs, and what the tab shows. */
export function PlatformPage({ tab, description, action, children }: { tab: PlatformTab; description: string; action?: ReactNode; children: ReactNode }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const { platform } = usePlatform();

  return (
    <div className="space-y-6 pb-24">
      <AdminHeader title={name(platform.name, t('marketplace.title', 'Platform'))} description={description} action={action} />
      <PlatformTabs current={tab} />
      {platform.status !== 'live' && tab !== 'settings' && (
        <Alert data-testid="platform-not-open">
          <AlertDescription>
            {platform.status === 'draft'
              ? t('marketplace.notOpen.draft', 'Your platform isn’t open yet, so nobody can join it.')
              : t('marketplace.notOpen.paused', 'Your platform is paused, so nobody new can join it.')}{' '}
            <Link href="/platform/settings" className="text-primary underline-offset-4 hover:underline">
              {t('marketplace.notOpen.link', 'Open it in Settings')}
            </Link>
          </AlertDescription>
        </Alert>
      )}
      {children}
    </div>
  );
}

function PlatformTabs({ current }: { current: PlatformTab }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const router = useRouter();
  const { platform } = usePlatform();
  const { features } = usePluginFeatures();
  const label: Record<PlatformTab, string> = {
    vendors: t('marketplace.tab.vendors', 'Vendors'),
    plans: t('marketplace.tab.plans', 'Plans'),
    categories: t('marketplace.tab.categories', 'Categories'),
    rules: t('marketplace.tab.rules', 'Rules'),
    reports: t('marketplace.tab.reports', 'Reports'),
    settings: t('marketplace.tab.settings', 'Settings'),
  };
  // A screen this person may not open is not among their features, so it has no tab.
  const screens = platform.screens.flatMap((screen) => features.filter((feature) => feature.id === screen.id));
  // On a phone the strip scrolls; keep the open tab whole and in view.
  const list = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const strip = list.current;
    const open = strip?.querySelector<HTMLElement>('[data-state=active]');
    if (!strip || !open) return;
    const a = strip.getBoundingClientRect();
    const b = open.getBoundingClientRect();
    if (b.left < a.left || b.right > a.right) strip.scrollLeft += b.left + b.width / 2 - (a.left + a.width / 2);
  }, [current]);

  return (
    <Tabs value={current} onValueChange={(value) => router.push(value.startsWith('x:') ? `/admin/x/${encodeURIComponent(value.slice(2))}` : `/platform/${value}`)}>
      <TabsList ref={list} data-testid="platform-tabs" className="max-w-full overflow-x-auto">
        {TABS.map((tab) => (
          <TabsTrigger key={tab} value={tab}>
            {label[tab]}
            {tab === 'vendors' && (platform.vendors.applied ?? 0) > 0 && (
              <span className="ms-1 font-mono text-xs" data-testid="platform-applied-count">
                {platform.vendors.applied}
              </span>
            )}
          </TabsTrigger>
        ))}
        {screens.map((screen) => (
          <TabsTrigger key={screen.id} value={`x:${screen.id}`}>
            {name(screen.label as unknown as Record<string, string>, screen.id)}
          </TabsTrigger>
        ))}
      </TabsList>
    </Tabs>
  );
}
