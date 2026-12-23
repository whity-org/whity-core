'use client';

/**
 * The top bar of the standard shell (WHIT-147; the app-shell cards): the
 * search field that opens ⌘K, with its shortcut. The cards also draw a bell
 * and help at the end; those wait for a destination to point at, so the end
 * of the bar is left empty rather than holding buttons that go nowhere.
 *
 * WHIT-1801: where the sidebar is not on screen (under 768px), somebody in
 * more than one workspace finds the switcher here, on every page: which one
 * they are in, and two taps to another. The product's logo stands before it
 * (SDK 1.256): the square mark beside the switcher, the wordmark without one.
 */

import { useSyncExternalStore } from 'react';
import Link from 'next/link';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { TenantSwitcher } from '@/components/sidebar';
import { SkinArt } from '@/components/skin/skin-art';
import { SkinBrand } from '@/components/skin/skin-brand';
import { OPEN_COMMAND_PALETTE_EVENT } from './app-command-palette';

/** The platform never changes while the page is open. */
const noSubscription = () => () => {};

export function TopBar() {
  const t = useTranslation('common');
  const { user, memberships } = useAuth();
  const { siteName, skin, logoSquareUrl, logoSquareDarkUrl } = useBranding();
  const homePath = useHomePath();
  const several = memberships.length > 1;
  const mark = logoSquareUrl ? { light: logoSquareUrl, dark: logoSquareDarkUrl ?? null } : null;
  // ⌘ on Apple keyboards, Ctrl elsewhere. The server snapshot is Ctrl, so the
  // server render and hydration agree before the client's answer lands.
  const shortcut = useSyncExternalStore(
    noSubscription,
    () => (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent) ? '⌘K' : 'Ctrl K'),
    () => 'Ctrl K',
  );

  return (
    <header data-top-bar="" className="sticky top-0 z-30 flex items-center gap-3 border-b border-border bg-card py-3 ps-4 pe-4 sm:ps-17 md:px-6">
      {skin && (!several || mark) && (
        <Link
          href={homePath}
          aria-label={t('sidebar.homeLink', '{name}: home').replace('{name}', siteName)}
          data-testid="top-bar-brand"
          className="flex min-h-11 shrink-0 items-center rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 md:hidden"
        >
          {several && mark ? <SkinArt art={mark} className="size-8 object-contain" /> : <SkinBrand className="block max-w-32 truncate text-lg" />}
        </Link>
      )}
      {several && (
        <div className="w-1/2 max-w-60 shrink-0 md:hidden" data-testid="top-bar-workspace">
          <TenantSwitcher memberships={memberships} activeTenantId={user?.tenant_id} collapsed={false} className="min-h-11" />
        </div>
      )}
      <button
        type="button"
        onClick={() => window.dispatchEvent(new Event(OPEN_COMMAND_PALETTE_EVENT))}
        aria-label={t('topBar.search', 'Search')}
        aria-keyshortcuts="Control+K Meta+K"
        data-slot="top-bar-search"
        data-testid="top-bar-search"
        className="flex h-11 min-w-0 w-full max-w-[360px] items-center md:h-10 gap-2 rounded-control border border-input bg-background px-2.5 text-sm text-muted-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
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
