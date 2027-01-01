'use client';

/**
 * The `topbar` shell (WHIT-1722, 50-skins 5.4), from a skin or chosen in
 * Settings, Branding (WHIT-2332), with a skin or without one: the brand and the
 * navigation across the top, the page below at full width. The same entries,
 * counts and permissions as the sidebar, from useShellNav. The first group's
 * entries are tabs; each other group is a menu. On a phone the bar holds the
 * brand and the account, and PhoneNav's tab bar carries the navigation.
 */
import Link from 'next/link';
import { IconArrowLeft, IconChevronDown } from '@tabler/icons-react';
import { Icon } from '@whity/ui/icon';
import { cn } from '@whity/ui/utils';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { AccountMenu, TenantSwitcher } from '@/components/sidebar';
import { usePageSearchView, useSearchPlace } from '@whity/ui/page-search';
import { openSearch } from '@/components/shell/open-search';
import { PageSearchField, useSearchName } from '@/components/shell/page-search';
import { useShellNav } from '@/components/shell/use-shell-nav';
import { ProductBrand } from '@/components/shell/product-brand';
import { SkinBrand } from '@/components/skin/skin-brand';

const TAB = 'relative flex min-h-11 shrink-0 items-center gap-2 px-3 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-current';

export function BrandBar() {
  const t = useTranslation('common');
  const { groups } = useShellNav();
  const { user, memberships } = useAuth();
  const homePath = useHomePath();
  const branding = useBranding();
  const page = usePageSearchView();
  const place = useSearchPlace();
  const searchName = useSearchName();
  const [first, ...rest] = groups;
  const back = branding.backToProduct ?? null;

  return (
    <header data-slot="brand-bar" className="relative z-30 shrink-0">
      <div className="mx-auto flex max-w-7xl items-center gap-3 px-4 py-3 sm:px-6 md:px-8">
        <Link
          href={homePath}
          aria-label={t('sidebar.homeLink', '{name}: home').replace('{name}', branding.siteName)}
          className="me-auto min-w-0 rounded-md outline-none focus-visible:ring-2 focus-visible:ring-current"
        >
          {branding.skin ? (
            <SkinBrand onBrand={branding.skin.shell.tone !== 'page'} className="block truncate text-2xl sm:text-3xl" />
          ) : (
            <ProductBrand />
          )}
        </Link>
        {back && (
          <a
            href={back.url}
            aria-label={back.label}
            title={back.label}
            data-testid="brand-bar-back-to-product"
            className="inline-flex min-h-11 min-w-11 items-center justify-center gap-1 rounded-control px-2 text-sm outline-none focus-visible:ring-2 focus-visible:ring-current"
          >
            <IconArrowLeft size={16} className="shrink-0 rtl:rotate-180" aria-hidden="true" />
            <span className="hidden max-w-48 truncate sm:inline">{back.label}</span>
          </a>
        )}
        {page !== null && place === 'page' ? (
          <PageSearchField view={page} className="hidden w-80 shrink sm:block" />
        ) : (
        <button
          type="button"
          data-search-anchor=""
          onClick={() => openSearch()}
          aria-label={searchName}
          title={searchName}
          data-slot="brand-bar-button"
          className="hidden size-11 items-center justify-center rounded-control sm:flex outline-none focus-visible:ring-2 focus-visible:ring-current"
        >
          <Icon name="search" size={22} />
        </button>
        )}
        {memberships.length > 1 && (
          <TenantSwitcher memberships={memberships} activeTenantId={user?.tenant_id} collapsed className="size-11" />
        )}
        <AccountMenu collapsed side="bottom" />
      </div>
      <nav aria-label={t('sidebar.navLabel', 'Main')} data-slot="brand-bar-nav" className="hidden sm:block">
        <div className="mx-auto flex max-w-7xl items-stretch overflow-x-auto px-3 sm:px-5 md:px-6">
          {first?.items.map((item) => (
            <Link key={item.id} href={item.href} aria-current={item.active ? 'page' : undefined} data-slot="brand-bar-link" className={TAB}>
              {item.label}
              {item.count ? (
                <span data-slot="brand-bar-count" data-urgent={item.countUrgent || undefined} className="rounded-full px-1.5 text-xs leading-5 font-semibold tabular-nums">
                  <span aria-hidden="true">{item.count}</span>
                  <span className="sr-only">{item.countLabel}</span>
                </span>
              ) : null}
            </Link>
          ))}
          {rest.map((group, index) => {
            const active = group.items.some((item) => item.active);
            if (group.items.length === 1) {
              const [item] = group.items;
              return (
                <Link key={group.id} href={item.href} aria-current={active ? 'page' : undefined} data-slot="brand-bar-link" className={cn(TAB, index === rest.length - 1 && 'ms-auto')}>
                  {item.label}
                </Link>
              );
            }
            return (
              <DropdownMenu key={group.id}>
                <DropdownMenuTrigger data-slot="brand-bar-link" data-current={active || undefined} className={TAB}>
                  {group.label}
                  <IconChevronDown size={14} aria-hidden />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" className="min-w-52">
                  {group.items.map((item) => (
                    <DropdownMenuItem key={item.id} asChild>
                      <Link href={item.href}>
                        {item.icon}
                        {item.label}
                      </Link>
                    </DropdownMenuItem>
                  ))}
                </DropdownMenuContent>
              </DropdownMenu>
            );
          })}
        </div>
      </nav>
    </header>
  );
}
