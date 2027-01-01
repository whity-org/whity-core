'use client';

/**
 * The easy frame (WHIT-1800, docs/design/53-easy-mode.md section 3): what
 * stands around every page while a person uses easy mode, in place of the
 * sidebar, the search bar and the phone's tab bar. The workspace, Home, All of
 * Whity, Light or Dark and Leave easy mode, always on screen, each with its
 * words. Under 640px the places are at the bottom, under the thumb.
 *
 * `data-easy-frame` also carries the larger sizes (globals.css), so dialogs and
 * menus, which render outside the shell, are larger too.
 */
import { useId } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { Icon, type IconName } from '@whity/ui/icon';
import { useKeyboardOpen } from '@whity/ui/phone-tab-bar';
import { cn } from '@whity/ui/utils';
import { useTranslation } from '@whity/features/i18n';
import { TenantSwitcher } from '@/components/sidebar';
import { MORE_PATH } from '@/components/shell/phone-nav';
import { ReportInBar } from '@/components/problem-reports/report-problem';
import { ProductBrand } from '@/components/shell/product-brand';
import { useAuth } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { useLeaveEasyMode } from '@/lib/easy-mode';
import { useThemeMode } from '@/lib/theme-mode-context';

/** The page itself, for the skip link. */
export const EASY_PAGE_ID = 'easy-page';

const FOCUS = 'outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2';

const isUnder = (pathname: string, href: string) => pathname === href || pathname.startsWith(`${href}/`);

/**
 * Light and Dark side by side, the one in use filled: the same setting as in
 * My settings. `compact` leaves the pictures out on a phone; the words stay.
 */
export function EasyThemeSwitch({ compact = false }: { compact?: boolean }) {
  const t = useTranslation('common');
  const { resolved, setPreference } = useThemeMode();
  // The question after sign-in shows this switch over the frame's own.
  const name = useId();
  const options: { value: 'light' | 'dark'; icon: IconName; label: string }[] = [
    { value: 'light', icon: 'sun', label: t('easy.theme.light', 'Light') },
    { value: 'dark', icon: 'moon', label: t('easy.theme.dark', 'Dark') },
  ];
  return (
    <div
      role="radiogroup"
      aria-label={t('easy.theme', 'Light or dark')}
      className="flex shrink-0 gap-0.5 rounded-control border border-input bg-card p-0.5"
    >
      {options.map((option) => (
        <label
          key={option.value}
          className="relative flex min-h-13 cursor-pointer items-center gap-1.5 rounded-control-sm px-2.5 text-sm font-medium text-foreground has-checked:bg-foreground has-checked:text-background has-focus-visible:ring-2 has-focus-visible:ring-ring has-focus-visible:ring-offset-2 sm:px-3"
        >
          <input
            type="radio"
            name={name}
            className="sr-only"
            checked={resolved === option.value}
            onChange={() => setPreference(option.value)}
          />
          <Icon name={option.icon} size={20} className={compact ? 'max-sm:hidden' : undefined} />
          {option.label}
        </label>
      ))}
    </div>
  );
}

/** Home and All of Whity, the two places both bars offer. */
function usePlaces() {
  const t = useTranslation('common');
  const pathname = usePathname() ?? '';
  const home = useHomePath();
  return [
    { id: 'home', href: home, icon: 'dashboard' as const, label: t('phoneNav.home', 'Home'), active: isUnder(pathname, home) },
    { id: 'all', href: MORE_PATH, icon: 'menu' as const, label: t('easy.all', 'All of {product}'), active: isUnder(pathname, MORE_PATH) },
  ];
}

export function EasyTopBar() {
  const t = useTranslation('common');
  const { user, memberships } = useAuth();
  const { siteName } = useBranding();
  const home = useHomePath();
  const several = memberships.length > 1;
  const leave = useLeaveEasyMode();
  const places = usePlaces();
  return (
    <header
      data-easy-frame=""
      data-easy-bar=""
      className="relative z-30 flex min-h-18 shrink-0 items-center gap-2 border-b border-border bg-card px-3 py-2 sm:px-4 print:hidden"
    >
      <a
        href={`#${EASY_PAGE_ID}`}
        onClick={(event) => {
          event.preventDefault();
          document.getElementById(EASY_PAGE_ID)?.focus();
        }}
        className="sr-only z-40 rounded-control bg-foreground px-4 py-3 text-sm font-medium text-background focus:not-sr-only focus:absolute focus:start-3 focus:top-2"
      >
        {t('easy.skip', 'Skip to the page')}
      </a>
      {/* The product's logo always shows; beside the workspace's name its mark is enough until there is room. */}
      <Link
        href={home}
        aria-label={t('sidebar.homeLink', '{name}: home', { name: siteName })}
        data-testid="easy-brand"
        className={cn(
          'flex min-h-14 items-center rounded-control [&_p]:line-clamp-2 [&_p]:text-lg [&_p]:leading-tight',
          several ? 'min-w-9 shrink-0 justify-center' : 'max-w-72 min-w-0',
          FOCUS,
        )}
      >
        {several && (
          <span className="xl:hidden">
            <ProductBrand square />
          </span>
        )}
        <span className={cn('min-w-0', several && 'max-w-48 max-xl:hidden')}>
          <ProductBrand />
        </span>
      </Link>
      {several && (
        <div className="max-w-72 min-w-0 max-sm:flex-1 [&_[data-slot=tenant-switcher]]:min-h-14 max-sm:[&_.truncate]:line-clamp-2 max-sm:[&_.truncate]:text-sm max-sm:[&_.truncate]:leading-tight max-sm:[&_.truncate]:whitespace-normal">
          <TenantSwitcher memberships={memberships} activeTenantId={user?.tenant_id} collapsed={false} />
        </div>
      )}
      <nav aria-label={t('sidebar.navLabel', 'Main')} className="flex gap-1 max-sm:hidden sm:ms-2">
        {places.map((place) => (
          <Link
            key={place.id}
            href={place.href}
            aria-current={place.active ? 'page' : undefined}
            className={cn(
              'flex min-h-14 items-center gap-2 rounded-control px-3 text-sm font-medium text-foreground hover:bg-muted aria-[current=page]:bg-primary-tint aria-[current=page]:text-primary-tint-foreground',
              FOCUS,
            )}
          >
            <span data-slot="nav-icon" className="max-lg:hidden"><Icon name={place.icon} size={22} /></span>
            {place.label}
          </Link>
        ))}
      </nav>
      <div className="ms-auto flex items-center gap-2">
        <ReportInBar easy />
        <EasyThemeSwitch compact={several} />
        <button
          type="button"
          onClick={leave}
          className={cn(
            'flex min-h-14 items-center gap-2 rounded-control border border-input bg-card px-3 text-sm font-medium text-foreground hover:bg-muted max-sm:hidden',
            FOCUS,
          )}
        >
          <Icon name="logout" size={22} className="max-lg:hidden" />
          {t('easy.leave', 'Leave easy mode')}
        </button>
      </div>
    </header>
  );
}

const PHONE_PLACE =
  'flex min-h-18 flex-1 basis-0 flex-col items-center justify-center gap-1 rounded-control px-1 text-center text-sm leading-tight font-medium text-foreground outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring aria-[current=page]:bg-primary-tint aria-[current=page]:text-primary-tint-foreground';

/** The phone's bar. It steps aside while the keyboard is open, as the tab bar does. */
export function EasyPhoneBar() {
  const t = useTranslation('common');
  const leave = useLeaveEasyMode();
  const places = usePlaces();
  const keyboardOpen = useKeyboardOpen();
  return (
    <nav
      aria-label={t('sidebar.navLabel', 'Main')}
      data-easy-bar=""
      hidden={keyboardOpen}
      className={cn('shrink-0 gap-1 border-t border-border bg-card p-1 sm:hidden print:hidden', !keyboardOpen && 'flex')}
    >
      {places.map((place) => (
        <Link key={place.id} href={place.href} aria-current={place.active ? 'page' : undefined} className={PHONE_PLACE}>
          <span data-slot="nav-icon"><Icon name={place.icon} size={24} /></span>
          {place.label}
        </Link>
      ))}
      <button type="button" onClick={leave} className={PHONE_PLACE}>
        <Icon name="logout" size={24} />
        {t('easy.leave', 'Leave easy mode')}
      </button>
    </nav>
  );
}
