'use client';

/**
 * The top bar of the standard shell (WHIT-147; the app-shell cards): the
 * one search field, with its shortcut: this page's list first, or everywhere
 * (page-search.tsx). On a phone it is at the bottom, PhoneSearch. The end of
 * the bar holds Report a problem (WHIT-2180).
 *
 * WHIT-1801: where the sidebar is not on screen (under 768px), somebody in
 * more than one workspace finds the switcher here, on every page: which one
 * they are in, and two taps to another. The product's full logo stands before
 * it (SDK 1.256), and on a phone Whity's own does too.
 */

import Link from 'next/link';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { SkinBrand } from '@/components/skin/skin-brand';
import { cn } from '@whity/ui/utils';
import { ReportInBar } from '@/components/problem-reports/report-problem';
import { ProductBrand } from './product-brand';
import { TenantSwitcher } from '@/components/sidebar';
import { usePageSearchView, useSearchPlace } from '@whity/ui/page-search';
import { openSearch } from './open-search';
import { PageSearchField, useSearchName, useSearchShortcut } from './page-search';

export function TopBar() {
  const t = useTranslation('common');
  const { user, memberships } = useAuth();
  const branding = useBranding();
  const homePath = useHomePath();
  const shortcut = useSearchShortcut();
  const page = usePageSearchView();
  const place = useSearchPlace();
  const searchName = useSearchName();

  return (
    <header data-top-bar="" className="sticky top-0 z-30 flex items-center gap-3 border-b border-border bg-card py-3 ps-4 pe-4 sm:ps-17 md:px-6">
      <Link
        href={homePath}
        aria-label={t('sidebar.homeLink', '{name}: home').replace('{name}', branding.siteName)}
        data-testid="top-bar-brand"
        className={cn(
          'flex min-h-11 min-w-0 items-center rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 md:hidden [&_img]:max-w-full [&_p]:truncate',
          !branding.skin && 'sm:hidden',
        )}
      >
        {branding.skin ? <SkinBrand className="max-w-full truncate text-lg" /> : <ProductBrand />}
      </Link>
      {memberships.length > 1 && (
        <div className="ms-auto w-1/2 max-w-60 shrink-0 sm:ms-0 md:hidden" data-testid="top-bar-workspace">
          <TenantSwitcher memberships={memberships} activeTenantId={user?.tenant_id} collapsed={false} className="min-h-11" />
        </div>
      )}
      {page !== null && place === 'page' ? (
        <PageSearchField view={page} className="hidden w-full max-w-[420px] sm:block" />
      ) : (
      <button
        type="button"
        data-search-anchor=""
        onClick={() => openSearch()}
        aria-label={searchName}
        aria-keyshortcuts="Control+K Meta+K"
        data-slot="top-bar-search"
        data-testid="top-bar-search"
        className="hidden h-11 min-w-0 w-full max-w-[360px] sm:flex items-center md:h-10 gap-2 rounded-control border border-input bg-background px-2.5 text-sm text-muted-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
      >
        <Icon name="search" size={16} />
        <span className="min-w-0 flex-1 truncate text-start">{searchName}</span>
        <kbd className="hidden rounded border border-border px-1 font-mono text-xs md:inline" dir="ltr">
          {shortcut}
        </kbd>
      </button>
      )}
      <ReportInBar className={memberships.length > 1 ? 'sm:ms-auto' : 'ms-auto'} />
    </header>
  );
}
