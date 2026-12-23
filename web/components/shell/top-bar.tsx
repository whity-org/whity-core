'use client';

/**
 * The top bar of the standard shell (WHIT-147; the app-shell cards): the
 * search field that opens ⌘K, with its shortcut (on a phone it is at the
 * bottom, PhoneSearch). The cards also draw a bell
 * and help at the end; those wait for a destination to point at, so the end
 * of the bar is left empty rather than holding buttons that go nowhere.
 *
 * WHIT-1801: where the sidebar is not on screen (under 768px), somebody in
 * more than one workspace finds the switcher here, on every page: which one
 * they are in, and two taps to another.
 */

import { useSyncExternalStore } from 'react';
import Link from 'next/link';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { Lockup } from '@whity/ui/lockup';
import { SkinBrand } from '@/components/skin/skin-brand';
import { DEFAULT_SITE_NAME, TenantSwitcher } from '@/components/sidebar';
import { openSearch } from './open-search';

/** The platform never changes while the page is open. */
const noSubscription = () => () => {};

export function TopBar() {
  const t = useTranslation('common');
  const { user, memberships } = useAuth();
  const branding = useBranding();
  const homePath = useHomePath();
  const whity = branding.siteName === DEFAULT_SITE_NAME && !branding.skin && !branding.logoWideUrl;
  // ⌘ on Apple keyboards, Ctrl elsewhere. The server snapshot is Ctrl, so the
  // server render and hydration agree before the client's answer lands.
  const shortcut = useSyncExternalStore(
    noSubscription,
    () => (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent) ? '⌘K' : 'Ctrl K'),
    () => 'Ctrl K',
  );

  return (
    <header data-top-bar="" className="sticky top-0 z-30 flex items-center gap-3 border-b border-border bg-card py-3 ps-4 pe-4 sm:ps-17 md:px-6">
      {/* A phone's search is at the bottom (WHIT-1813); with no switcher either, the bar holds the logo. */}
      {memberships.length <= 1 && (
        <Link
          href={homePath}
          aria-label={t('sidebar.homeLink', '{name}: home').replace('{name}', branding.siteName)}
          data-testid="top-bar-brand"
          className="flex min-h-11 items-center rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 sm:hidden"
        >
          {whity ? <Lockup size={24} /> : <SkinBrand className="block max-w-60 truncate text-lg" />}
        </Link>
      )}
      {memberships.length > 1 && (
        <div className="w-[55%] max-w-60 shrink-0 md:hidden" data-testid="top-bar-workspace">
          <TenantSwitcher memberships={memberships} activeTenantId={user?.tenant_id} collapsed={false} className="min-h-11" />
        </div>
      )}
      <button
        type="button"
        onClick={() => openSearch()}
        aria-label={t('topBar.search', 'Search')}
        aria-keyshortcuts="Control+K Meta+K"
        data-testid="top-bar-search"
        className="hidden h-11 min-w-0 w-full max-w-[360px] sm:flex items-center md:h-10 gap-2 rounded-control border border-input bg-background px-2.5 text-sm text-muted-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
      >
        <Icon name="search" size={16} />
        <span className="min-w-0 flex-1 truncate text-start">{t('topBar.search', 'Search')}</span>
        <kbd className="hidden rounded border border-border px-1 font-mono text-xs md:inline" dir="ltr">
          {shortcut}
        </kbd>
      </button>
    </header>
  );
}
