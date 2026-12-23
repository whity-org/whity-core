'use client';

import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import type { Membership } from '@/lib/auth-context';
import { useBranding, useHomePath } from '@/lib/branding-context';
import { useLookSwitch } from '@/lib/look';
import { inLanguage } from '@/lib/skin';
import { useThemeMode } from '@/lib/theme-mode-context';
import { useToast } from '@/lib/toast-context';
import { Avatar } from '@whity/ui/avatar';
import { Lockup } from '@whity/ui/lockup';
import { Mark } from '@whity/ui/mark';
import { cn } from '@whity/ui/utils';
import { RailTooltip } from '@whity/ui/tooltip';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { TenantSwitcher as WorkspaceSwitcher } from '@whity/ui/tenant-switcher';
import { AppSidebar, useForcedRail } from '@whity/ui/app-sidebar';
import { useSwitchRefusalMessage } from '@/lib/workspace-switch';
import { useCurrentLanguage, useLanguageCode, useI18nEnabled, useTranslation } from '@whity/features/i18n';
import { RoleSummary } from '@whity/ui/role-summary';
import { useMembershipRoles, useRoleWords } from '@/hooks/useRoleWords';
import { useRoleSummaryLabels } from '@/hooks/useRoleSummaryLabels';
import { useCanOfferWorkspaceCreate } from '@/lib/use-workspace-create';
import { recentFirst } from '@/lib/workspaces/recent';
import { MY_WORKSPACES_HREF, useCanManageWorkspaces } from '@/lib/workspaces/my-workspaces';
import { NOTIFICATIONS_HREF } from '@/lib/pwa/push';
import {
  IconArrowLeft,
  IconBuildingCommunity,
  IconLogout,
  IconPalette,
  IconUserCog,
  IconBell,
  IconSelector,
  IconSun,
  IconMoon,
  IconLanguage,
} from '@tabler/icons-react';
import { useState, useCallback, useMemo } from 'react';
import { useShellNav } from '@/components/shell/use-shell-nav';
import { localizedText } from '@whity/ui/localized-text';
import { useCalendarSidebarOpen } from '@/lib/calendar/choices';

const NEVER_HIDDEN = (): boolean => false;

/** Settings stays at the foot with the account row on short windows (PW.10). */
const PINNED_GROUP_IDS = ['settings'];

/** The installation's name when nobody has renamed it: the header shows the lockup. */
const DEFAULT_SITE_NAME = 'Whity';
// ---------------------------------------------------------------------------
// TenantSwitcher — uses the shared Switcher primitive from @whity/ui.
// ---------------------------------------------------------------------------

interface TenantSwitcherProps {
  /** The profile's active memberships (from auth-context). */
  memberships: Membership[];
  /** The currently active tenant_id (from user.tenant_id). */
  activeTenantId: number | undefined;
  /** Whether the sidebar is in icon-only (collapsed) mode. */
  collapsed: boolean;
  className?: string;
}

export function TenantSwitcher({ memberships, activeTenantId, collapsed, className }: TenantSwitcherProps) {
  const { switchTenant } = useAuth();
  const router = useRouter();
  const canCreate = useCanOfferWorkspaceCreate();
  const canManage = useCanManageWorkspaces();
  const { refresh: refreshNav } = useNavigation();
  const { addToast } = useToast();
  const t = useTranslation('common');
  const refusalMessage = useSwitchRefusalMessage();
  const currentLanguage = useLanguageCode();
  const [isSwitching, setIsSwitching] = useState(false);
  const membershipRoles = useMembershipRoles();
  const roleSummaryLabels = useRoleSummaryLabels();

  const workspaces = useMemo(
    () =>
      recentFirst(memberships, activeTenantId).map((m) => ({
        id: String(m.tenant_id),
        // #821: the reader's language, else the original name.
        name: localizedText(m.tenant_names, currentLanguage, m.tenant_name_language, m.tenant_name),
        otherNames: [m.tenant_name, ...Object.values(m.tenant_names ?? {})],
        logoUrl: m.logo_url,
        logoDarkUrl: m.logo_dark_url,
        // "Owner" first when they own it (WHIT-1169), then the first role and
        // "+N more" on one line (WHIT-1175).
        roleBefore: m.is_owner ? t('sidebar.tenantSwitcher.owner', 'Owner') : undefined,
        roles: membershipRoles(m),
      })),
    [memberships, activeTenantId, currentLanguage, t, membershipRoles],
  );

  const handleSwitch = useCallback(
    (idStr: string) => {
      const tenantId = Number(idStr);
      if (tenantId === activeTenantId || isSwitching) return;
      setIsSwitching(true);
      void (async () => {
        try {
          await switchTenant(tenantId);
        } catch (err) {
          // Never silent (2026-11-22): the reason, in plain words.
          addToast(refusalMessage(err), 'error');
          setIsSwitching(false);
          return;
        }
        try {
          // The switch happened; a menu that fails to reload is not a refusal.
          await refreshNav();
        } catch {
          // The menu catches up on the next navigation.
        } finally {
          setIsSwitching(false);
        }
      })();
    },
    [activeTenantId, isSwitching, switchTenant, refreshNav, addToast, refusalMessage],
  );

  if (workspaces.length === 0) return null;

  return (
    <WorkspaceSwitcher
      workspaces={workspaces}
      currentId={activeTenantId !== undefined ? String(activeTenantId) : undefined}
      onChange={handleSwitch}
      collapsed={collapsed}
      className={className}
      disabled={isSwitching}
      onCreate={canCreate ? () => router.push('/workspaces/new') : undefined}
      onManage={canManage ? () => router.push(MY_WORKSPACES_HREF) : undefined}
      labels={{
        create: t('sidebar.tenantSwitcher.create', 'Create workspace'),
        manage: t('sidebar.tenantSwitcher.manage', 'Manage workspaces'),
        trigger: t('sidebar.tenantSwitcher.trigger', 'Switch workspace, current: {name}'),
        list: t('sidebar.tenantSwitcher.list', 'Workspaces'),
        find: t('sidebar.tenantSwitcher.find', 'Find a workspace'),
        noResults: t('sidebar.tenantSwitcher.noResults', 'No workspace matches'),
        roles: roleSummaryLabels,
      }}
    />
  );
}

// ---------------------------------------------------------------------------
/**
 * The person: avatar, name and role in one row that opens the account menu.
 * The sidebar's foot, and the end of the top-bar shell (WHIT-1722).
 */
export function AccountMenu({
  collapsed,
  side = 'top',
  onNavigate,
}: {
  collapsed: boolean;
  side?: 'top' | 'bottom';
  onNavigate?: () => void;
}) {
  const router = useRouter();
  const { logout, user, memberships } = useAuth();
  const { resolved: resolvedTheme, setPreference } = useThemeMode();
  const t = useTranslation('common');
  // Whether this instance offers a language choice at all (`i18n.enabled`).
  const isI18nEnabled = useI18nEnabled();
  // #2386: links the operator hid leave the account menu too.
  const { isHidden = NEVER_HIDDEN } = useNavigation();
  const { currentLanguage, availableLanguages, setLanguage } = useCurrentLanguage();
  const canManageWorkspaces = useCanManageWorkspaces();
  const roleWords = useRoleWords();
  const membershipRoles = useMembershipRoles();

  const handleLogout = () => {
    logout();
    router.push('/login');
  };

  // The foot is the person, as on every 3.3 card: avatar, name and role in one
  // row that opens the account menu (account settings, language, light or
  // dark, sign out). The user menu has no card of its own yet (WHIT-827), so
  // it is built to the nearest one: the row is the cards', and the menu holds
  // what the old foot showed as four stacked controls.
  const displayName = user?.display_name || user?.email || '';
  const activeMembership = memberships.find((membership) => membership.tenant_id === user?.tenant_id);
  // Every role held here, in words; the row shows the first and "+N more"
  // (WHIT-1175) and the menu it opens lists them all.
  const activeRoles = activeMembership ? membershipRoles(activeMembership) : [];
  if (activeRoles.length === 0 && user?.role) activeRoles.push(roleWords(user.role));
  const roleSummaryLabels = useRoleSummaryLabels();
  const look = useLookSwitch();
  return (
    <DropdownMenu>
      {/* In the rail: a 40px square on the icons' column, like the workspace
          chip above, named by a tooltip (AppShellCollapsed). */}
      <RailTooltip label={displayName} show={collapsed}>
      <DropdownMenuTrigger
        className={
          collapsed
            ? 'flex size-10 shrink-0 items-center justify-center rounded-lg transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring'
            : 'flex min-h-12 w-full items-center gap-3 rounded-lg px-2 py-2 text-start transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring'
        }
        aria-label={t('sidebar.accountMenu', 'Account menu')}
        data-testid="account-menu"
      >
        <Avatar name={displayName} size={32} />
        {!collapsed && (
          <>
            <span className="min-w-0 flex-1">
              <span className="block truncate text-sm font-medium" data-testid="account-name">
                {displayName}
              </span>
              <RoleSummary
                roles={activeRoles}
                labels={roleSummaryLabels}
                className="text-xs text-muted-foreground"
              />
            </span>
            <IconSelector size={16} className="shrink-0 text-muted-foreground" aria-hidden />
          </>
        )}
      </DropdownMenuTrigger>
      </RailTooltip>
      <DropdownMenuContent side={side} align={side === 'top' ? 'start' : 'end'} className="w-72">
        <DropdownMenuLabel className="font-normal">
          <span className="block truncate text-sm font-medium text-foreground">{displayName}</span>
          {user?.email && user.email !== displayName && (
            <span className="block truncate text-xs text-muted-foreground">{user.email}</span>
          )}
          {activeRoles.length > 1 && (
            // The row shows the first role and "+N more"; the menu names them all,
            // wrapping, so keyboard users reach the list too (WHIT-1175).
            <span className="mt-1 block text-xs text-muted-foreground" data-testid="account-roles">
              {activeRoles.join(roleSummaryLabels.separator ?? ', ')}
            </span>
          )}
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        {/* #2386: the operator may hide your own settings pages. */}
        {!isHidden('/settings') && (
          <DropdownMenuItem asChild>
            <Link href="/settings" onClick={() => onNavigate?.()}>
              <IconUserCog />
              {t('sidebar.accountSettings', 'My settings')}
            </Link>
          </DropdownMenuItem>
        )}
        {/* WHIT-1365: about the person, so it's here as well as in the switcher. */}
        {canManageWorkspaces && (
          <DropdownMenuItem asChild>
            <Link href={MY_WORKSPACES_HREF} onClick={() => onNavigate?.()} data-testid="account-menu-workspaces">
              <IconBuildingCommunity />
              {t('myWorkspaces.title', 'My workspaces')}
            </Link>
          </DropdownMenuItem>
        )}
        {/* WHIT-1078: notifications on this device, straight to the card. */}
        {!isHidden(NOTIFICATIONS_HREF) && (
          <DropdownMenuItem asChild>
            <Link href={NOTIFICATIONS_HREF} onClick={() => onNavigate?.()} data-testid="account-menu-notifications">
              <IconBell />
              {t('sidebar.notifications', 'Notifications')}
            </Link>
          </DropdownMenuItem>
        )}
        {isI18nEnabled && availableLanguages.length > 1 && (
          // The language is also the direction (lib/direction-context.tsx):
          // choosing Arabic mirrors the interface. Stored on the profile, so it
          // follows the person across devices.
          <DropdownMenuSub>
            <DropdownMenuSubTrigger data-testid="language-switcher">
              <IconLanguage />
              <span className="flex-1">{t('sidebar.language', 'Language')}</span>
              <span className="text-xs text-muted-foreground">
                {availableLanguages.find((language) => language.code === (currentLanguage || 'en'))?.name}
              </span>
            </DropdownMenuSubTrigger>
            <DropdownMenuSubContent>
              <DropdownMenuRadioGroup
                value={currentLanguage || 'en'}
                onValueChange={(code) => void setLanguage(code)}
              >
                {availableLanguages.map((language) => (
                  <DropdownMenuRadioItem key={language.code} value={language.code} lang={language.code}>
                    {language.name}
                  </DropdownMenuRadioItem>
                ))}
              </DropdownMenuRadioGroup>
            </DropdownMenuSubContent>
          </DropdownMenuSub>
        )}
        {/* Appearance as two choices, as on PwShortSidebar: Light or Dark. */}
        <div
          role="group"
          aria-label={t('sidebar.appearance', 'Appearance')}
          data-testid="theme-toggle"
          className="flex min-h-9 items-center gap-2 px-2 py-1 text-sm"
        >
          <IconSun className="size-4 text-muted-foreground" aria-hidden />
          <span className="flex-1">{t('sidebar.appearance', 'Appearance')}</span>
          <span className="flex rounded-md bg-muted p-0.5">
            {(['light', 'dark'] as const).map((mode) => (
              <button
                key={mode}
                type="button"
                aria-pressed={resolvedTheme === mode}
                onClick={() => setPreference(mode)}
                className={`flex min-h-7 items-center gap-1 rounded px-2 text-xs outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                  resolvedTheme === mode ? 'bg-background text-foreground shadow-sm' : 'text-muted-foreground'
                }`}
              >
                {mode === 'light' ? <IconSun className="size-3.5" aria-hidden /> : <IconMoon className="size-3.5" aria-hidden />}
                {mode === 'light' ? t('sidebar.theme.lightShort', 'Light') : t('sidebar.theme.darkShort', 'Dark')}
              </button>
            ))}
          </span>
        </div>
        {/* WHIT-1819: only while the operator compares two looks. */}
        {look && (
          <DropdownMenuItem disabled={look.busy} onSelect={() => void look.change()} data-testid="account-menu-look">
            <IconPalette />
            {look.label}
          </DropdownMenuItem>
        )}
        <DropdownMenuSeparator />
        <DropdownMenuItem onSelect={handleLogout}>
          <IconLogout className="rtl:-scale-x-100" />
          {t('sidebar.logout', 'Sign out')}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

/**
 * The app's composed sidebar: it owns the DATA (nav items from
 * `/api/navigation`, branding, tenant memberships, theme/language controls)
 * and hands the CHROME to `AppSidebar` from the UI kit — the split that
 * component's own docblock describes. Collapse/expand, the mobile drawer,
 * group disclosure, the filter box and RTL mirroring all live there, so the
 * Tauri desktop client gets the same behaviour from the same code.
 */
export function Sidebar() {
  const { user, memberships } = useAuth();
  const branding = useBranding();
  const language = useLanguageCode();
  const homePath = useHomePath();
  const t = useTranslation('common');
  const { groups } = useShellNav();

  const [isCollapsed, setIsCollapsed] = useState(false);
  const [isMobileOpen, setIsMobileOpen] = useState(false);

  // The icon rail is a DESKTOP mode: the mobile drawer is full-width, so a
  // collapse chosen on a wide viewport must not follow the user into it and
  // leave them with unlabelled icons in a 16rem-wide sheet.
  // Between 768 and 1023px the sidebar is the rail whatever the toggle says
  // (register 4.5); the logo, switcher and footer follow the same state.
  const forcedRail = useForcedRail();
  // Calendar screens start as the 56px rail so the grid gets the room; a
  // person who opens the sidebar there keeps it open on their calendar (CV.1).
  const pathname = usePathname();
  const onCalendar = pathname === '/calendar' || (pathname?.startsWith('/calendar/') ?? false);
  const [calendarOpen, setCalendarOpen] = useCalendarSidebarOpen();
  const chosenRail = onCalendar ? !calendarOpen : isCollapsed;
  const collapsed = (chosenRail || forcedRail) && !isMobileOpen;
  const onCollapsedChange = useCallback(
    (next: boolean) => (onCalendar ? setCalendarOpen(!next) : setIsCollapsed(next)),
    [onCalendar, setCalendarOpen]
  );

  const brand = collapsed ? (
    branding.logoSquareUrl ? (
      <>
        <img
          src={branding.logoSquareUrl}
          alt={branding.siteName}
          data-sidebar-logo={branding.logoSquareDarkUrl ? 'light' : 'only'}
          className={cn('mx-auto h-8 w-8 object-contain', branding.logoSquareDarkUrl && 'dark:hidden')}
        />
        {/* WHIT-1553: the dark-mode logo, when the workspace has one. */}
        {branding.logoSquareDarkUrl && (
          <img src={branding.logoSquareDarkUrl} alt={branding.siteName} data-sidebar-logo="dark" className="mx-auto hidden h-8 w-8 object-contain dark:block" />
        )}
      </>
    ) : (
      branding.siteName === DEFAULT_SITE_NAME ? (
        <div className="flex justify-center">
          <Mark size={24} />
        </div>
      ) : (
        <div className="text-center text-xl font-semibold">
          {branding.siteName.charAt(0).toUpperCase()}
        </div>
      )
    )
  ) : (
    <>
      {branding.logoWideUrl ? (
        <>
          <img
            src={branding.logoWideUrl}
            alt={branding.siteName}
            data-sidebar-logo={branding.logoWideDarkUrl ? 'light' : 'only'}
            className={cn('h-8 w-auto max-w-[180px] object-contain', branding.logoWideDarkUrl && 'dark:hidden')}
          />
          {branding.logoWideDarkUrl && (
            <img src={branding.logoWideDarkUrl} alt={branding.siteName} data-sidebar-logo="dark" className="hidden h-8 w-auto max-w-[180px] object-contain dark:block" />
          )}
        </>
      ) : branding.siteName === DEFAULT_SITE_NAME ? (
        // The Whity lockup, as on every 3.3 card; a renamed installation keeps
        // its own name in text.
        // Not a heading: each page's own title is its one h1 (WHIT-1202).
        <p className="m-0" data-slot="sidebar-brand">
          <Lockup size={24} />
        </p>
      ) : (
        <p className="text-xl font-semibold" data-slot="sidebar-brand">
          {inLanguage(branding.skin?.brand.name, language) ?? branding.siteName}
        </p>
      )}
    </>
  );

  // #2386: the logo goes home (the instance's home page), and a product that
  // runs Whity beside its own app can add a way back to it.
  const back = branding.backToProduct ?? null;
  const backLabel = back ? back.label : '';
  const header = (
    <div className={`flex flex-col gap-2 ${collapsed ? 'items-center' : ''}`}>
      <RailTooltip label={branding.siteName} show={collapsed}>
      <Link
        href={homePath}
        className={`rounded-md focus-visible:outline-2 focus-visible:outline-ring ${collapsed ? 'flex size-10 items-center justify-center' : ''}`}
        aria-label={t('sidebar.homeLink', '{name}: home').replace('{name}', branding.siteName)}
        data-testid="sidebar-home-link"
        onClick={() => setIsMobileOpen(false)}
      >
        {brand}
      </Link>
      </RailTooltip>
      {back && (
        <RailTooltip label={backLabel} show={collapsed}>
        <a
          href={back.url}
          className={`inline-flex min-h-8 items-center gap-1 rounded-md text-sm text-muted-foreground hover:text-foreground focus-visible:outline-2 focus-visible:outline-ring ${collapsed ? 'justify-center' : ''}`}
          aria-label={collapsed ? backLabel : undefined}
          data-testid="sidebar-back-to-product"
        >
          <IconArrowLeft size={16} className="shrink-0 rtl:rotate-180" aria-hidden="true" />
          {!collapsed && <span className="truncate">{backLabel}</span>}
        </a>
        </RailTooltip>
      )}
    </div>
  );

  const footer = <AccountMenu collapsed={collapsed} onNavigate={() => setIsMobileOpen(false)} />;

  return (
    <AppSidebar
      groups={groups}
      header={header}
      tenantSwitcher={
        // Under the logo, as on the TenantSwitcher card (WC-f8164c87).
        <TenantSwitcher
          memberships={memberships}
          activeTenantId={user?.tenant_id}
          collapsed={collapsed}
        />
      }
      footer={footer}
      collapsed={collapsed}
      onCollapsedChange={onCollapsedChange}
      mobileOpen={isMobileOpen}
      onMobileOpenChange={setIsMobileOpen}
      linkComponent={Link}
      phoneTabBar
      pinnedGroupIds={PINNED_GROUP_IDS}
      collapsibleGroups
      // One search (WHIT-1082): the top bar's, Ctrl+K. The sidebar's own filter box went.
      navLabel={t('sidebar.navLabel', 'Main')}
      openNavLabel={t('sidebar.openNav', 'Open navigation')}
      closeNavLabel={t('sidebar.closeNav', 'Close navigation')}
      collapseLabel={t('sidebar.collapseShort', 'Collapse')}
      collapseAriaLabel={t('sidebar.collapse', 'Collapse sidebar')}
      expandAriaLabel={t('sidebar.expand', 'Expand sidebar')}
    />
  );
}
