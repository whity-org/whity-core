'use client';

/**
 * More (`PwNav`, PW.2; the phone app's `TmMore`, M.41): on a phone the
 * sidebar becomes this page.
 *
 * Since WHIT-1083 (navigation proposal, owner-approved 15 Nov 2026) your own
 * settings come first and every one is labelled, so each is two taps from
 * anywhere: More, then the row. Before, they hid behind an unlabelled name
 * card and a Preferences tab. The workspace switcher is in the bar above
 * (WHIT-1801). Then every group the
 * sidebar has (in the same order), Workspace settings for people who can
 * change any, and Sign out. The quick Dark mode and language rows stay
 * (owner decision).
 *
 * Reachable at any width; only the phone's tab bar links to it. Search is the
 * top bar's field above every phone page (Ctrl+K on a computer).
 */

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Avatar } from '@whity/ui/avatar';
import { Icon, type IconName } from '@whity/ui/icon';
import { useCurrentLanguage, useI18nEnabled, useTranslation } from '@whity/features/i18n';
import { useSignOut } from '@/components/use-sign-out';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import { useEasyMode } from '@/lib/easy-mode';
import { useThemeMode } from '@/lib/theme-mode-context';
import { useLookSwitch } from '@/lib/look';
import { useShellNav } from '@/components/shell/use-shell-nav';
import { SkinBrand } from '@/components/skin/skin-brand';
import { InstallOffer } from '@/components/pwa/install-offer';
import { useMembershipRoles, useRoleWords } from '@/hooks/useRoleWords';
import { RoleSummary } from '@whity/ui/role-summary';
import { useRoleSummaryLabels } from '@/hooks/useRoleSummaryLabels';
import { SETTINGS_AREA_NAV_IDS, WORKSPACE_PAGE_NAV_IDS } from '@/components/settings/settings-area';
import { MY_SETTINGS_HREF, WORKSPACE_SETTINGS_MENU_HREF } from '@/lib/settings/my-settings';
import { NOTIFICATIONS_HREF } from '@/lib/pwa/push';
import { MY_WORKSPACES_HREF, useCanManageWorkspaces } from '@/lib/workspaces/my-workspaces';
import { localizedText } from '@whity/ui/localized-text';
import { PageTitle } from '@whity/ui/page-title';
import { useBranding } from '@/lib/branding-context';

/** Nav items the tab bar already holds, and the Settings entry, which More splits in two. */
const NEVER_HIDDEN = (): boolean => false;

const HIDDEN_ITEM_IDS = ['dashboard', 'inbox', 'chat', 'settings-area'];
/** The easy bar holds only Home, so Inbox and Chat are listed here (WHIT-1800). */
const HIDDEN_IN_EASY_MODE = ['dashboard', 'settings-area'];

const ROW =
  'flex min-h-12 w-full items-center gap-3 px-4 py-2 text-start text-base text-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring';
const LIST = 'divide-y divide-border overflow-hidden rounded-xl border border-border bg-card';
const HEADING = 'mb-1.5 flex flex-wrap items-center gap-2 px-1 text-sm font-medium text-muted-foreground';

function RowLink({
  href,
  icon,
  label,
  hint,
  testId,
}: {
  href: string;
  icon: IconName;
  label: string;
  /** For a setting that belongs to one workspace: which one. */
  hint?: string;
  testId: string;
}) {
  // #2386: a page the operator hid has no row.
  const { isHidden = NEVER_HIDDEN } = useNavigation();
  if (isHidden(href)) return null;
  return (
    <li>
      <Link href={href} className={ROW} data-testid={testId}>
        <Icon name={icon} size={20} className="text-muted-foreground" />
        <span className="min-w-0 flex-1">
          <span className="block truncate">{label}</span>
          {hint && <span className="block truncate text-sm text-muted-foreground">{hint}</span>}
        </span>
        <Icon name="chevron-right" size={18} className="text-muted-foreground" />
      </Link>
    </li>
  );
}

export default function MorePage() {
  const t = useTranslation('common');
  const ta = useTranslation('auth');
  const router = useRouter();
  const { backToProduct, skin } = useBranding();
  const back = backToProduct ?? null;
  const { user, memberships } = useAuth();
  const { signOut, signingOut, problem: signOutProblem } = useSignOut(() => router.push('/login'));
  const { items: navItems, isHidden = NEVER_HIDDEN } = useNavigation();
  const { groups: allGroups } = useShellNav();
  const easy = useEasyMode();
  const hiddenIds = easy ? HIDDEN_IN_EASY_MODE : HIDDEN_ITEM_IDS;
  // Home, Inbox and Chat are tabs already; More lists everything else.
  const groups = allGroups
    .map((group) => ({ ...group, items: group.items.filter((item) => !hiddenIds.includes(item.id)) }))
    .filter((group) => group.items.length > 0);
  const { resolved, toggle } = useThemeMode();
  const look = useLookSwitch();
  const isI18nEnabled = useI18nEnabled();
  const { currentLanguage, availableLanguages, setLanguage } = useCurrentLanguage();

  const roleWords = useRoleWords();
  const membershipRoles = useMembershipRoles();

  const displayName = user?.display_name || user?.email || '';
  const membership = memberships.find((m) => m.tenant_id === user?.tenant_id);
  const workspace = membership
    ? localizedText(membership.tenant_names, currentLanguage ?? 'en', membership.tenant_name_language, membership.tenant_name)
    : '';
  // Every role held here (WHIT-1079), already in words; the row shows the first
  // and "+N more" so a long list never wraps it (WHIT-1175).
  const roles = membership ? membershipRoles(membership) : [];
  if (roles.length === 0 && user?.role) roles.push(roleWords(user.role));
  const roleSummaryLabels = useRoleSummaryLabels();
  const canManageWorkspaces = useCanManageWorkspaces();

  // Workspace settings only for someone the server shows at least one of them to.
  const workspaceIds = [...SETTINGS_AREA_NAV_IDS, ...Object.keys(WORKSPACE_PAGE_NAV_IDS)] as string[];
  const canChangeWorkspace = navItems.some((item) => item.group === 'settings' || workspaceIds.includes(item.id));

  return (
    <div className="mx-auto flex max-w-xl flex-col gap-5 pb-4">
      {/* The whole logo: the easy bar has no room for it. The usual bar above shows it already. */}
      {skin && easy && memberships.length > 1 && <SkinBrand className="block self-start text-2xl md:hidden" />}
      <h1 className="text-2xl font-semibold"><PageTitle>{easy ? t('easy.all', 'All of {product}') : t('phoneNav.more', 'More')}</PageTitle></h1>

      {/* #2386: the way back to the product Whity runs beside, as in the sidebar. */}
      {back && (
        <a href={back.url} className={`${LIST} ${ROW}`} data-testid="more-back-to-product">
          <Icon name="chevron-left" size={20} mirror className="text-muted-foreground" />
          <span className="min-w-0 flex-1 truncate">{back.label}</span>
        </a>
      )}

      <section aria-labelledby="more-mine" data-testid="more-my-settings">
        {/* No scope chip on the heading: Notifications and sessions belong to one
            workspace, so those rows name it instead. */}
        <h2 id="more-mine" className={HEADING}>
          {ta('settings.title', 'My settings')}
        </h2>
        <ul className={LIST}>
          {!isHidden(MY_SETTINGS_HREF.profile) && (
          <li>
            <Link href={MY_SETTINGS_HREF.profile} className={`${ROW} min-h-16`} data-testid="more-account">
              <Avatar name={displayName} personId={user?.id} size={40} />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-base font-medium">{displayName}</span>
                {/* The card used to carry no label at all (the owner's failure path). */}
                <RoleSummary
                  roles={roles}
                  before={ta('settings.profile.title', 'Profile')}
                  after={workspace}
                  labels={roleSummaryLabels}
                  className="text-sm text-muted-foreground"
                />
              </span>
              <Icon name="chevron-right" size={18} className="text-muted-foreground" />
            </Link>
          </li>
          )}
          {canManageWorkspaces && (
            <RowLink
              href={MY_WORKSPACES_HREF}
              icon="tenant"
              label={t('myWorkspaces.title', 'My workspaces')}
              testId="more-workspaces"
            />
          )}
          {/* WHIT-1078: push on this phone and which kinds, one tap away. */}
          <RowLink
            href={NOTIFICATIONS_HREF}
            icon="notification"
            label={t('phoneNav.notifications', 'Notifications')}
            hint={workspace}
            testId="more-notifications"
          />
          <RowLink
            href={MY_SETTINGS_HREF.display}
            icon="text-size"
            label={ta('settings.tab.preferences', 'Language and display')}
            testId="more-display"
          />
          <RowLink
            href={MY_SETTINGS_HREF.password}
            icon="two-step"
            label={ta('settings.tab.security', 'Password and two-step')}
            testId="more-password"
          />
          <RowLink
            href={MY_SETTINGS_HREF['signed-in']}
            icon="desktop"
            label={ta('settings.tab.sessions', 'Where you’re signed in')}
            hint={workspace}
            testId="more-signed-in"
          />
          {/* Quick switches, kept by the owner: one tap, no page. */}
          <li>
            <button type="button" onClick={toggle} className={ROW} data-testid="more-theme">
              <Icon name={resolved === 'dark' ? 'sun' : 'moon'} size={20} className="text-muted-foreground" />
              <span className="flex-1">
                {resolved === 'dark' ? t('sidebar.theme.light', 'Light mode') : t('sidebar.theme.dark', 'Dark mode')}
              </span>
            </button>
          </li>
          {/* WHIT-1819: only while the operator compares two looks. */}
          {look && (
            <li>
              <button type="button" disabled={look.busy} onClick={() => void look.change()} className={ROW} data-testid="more-look">
                <Icon name="shuffle" size={20} className="text-muted-foreground" />
                <span className="flex-1">{look.label}</span>
              </button>
            </li>
          )}
          {isI18nEnabled &&
            availableLanguages.length > 1 &&
            availableLanguages
              .filter((language) => language.code !== (currentLanguage || 'en'))
              .map((language) => (
                <li key={language.code}>
                  <button
                    type="button"
                    onClick={() => void setLanguage(language.code)}
                    className={ROW}
                    lang={language.code}
                  >
                    <Icon name="language" size={20} className="text-muted-foreground" />
                    <span className="flex-1">{language.name}</span>
                  </button>
                </li>
              ))}
        </ul>
      </section>

      <InstallOffer />

      {groups.map((group) => (
        <section key={group.id} aria-labelledby={group.label ? `more-${group.id}` : undefined}>
          {group.label && (
            <h2 id={`more-${group.id}`} className={HEADING}>
              {group.label}
            </h2>
          )}
          <ul className={LIST}>
            {group.items.map((item) => (
              <li key={item.id}>
                <Link href={item.href} className={ROW} aria-current={item.active ? 'page' : undefined}>
                  <span className="text-muted-foreground [&_svg]:size-5">{item.icon}</span>
                  <span className="min-w-0 flex-1 truncate">{item.label}</span>
                  {item.count ? (
                    <b
                      className="grid h-6 min-w-6 place-items-center rounded-full bg-destructive px-1.5 text-xs font-semibold text-destructive-foreground"
                      aria-label={item.countLabel}
                    >
                      <span aria-hidden={item.countLabel ? true : undefined}>{item.count > 99 ? '99+' : item.count}</span>
                    </b>
                  ) : null}
                  <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                </Link>
              </li>
            ))}
          </ul>
        </section>
      ))}

      <ul className={LIST}>
        {canChangeWorkspace && !isHidden(WORKSPACE_SETTINGS_MENU_HREF) && (
          <li>
            <Link href={WORKSPACE_SETTINGS_MENU_HREF} className={ROW} data-testid="more-workspace-settings">
              <Icon name="settings" size={20} className="text-muted-foreground" />
              <span className="min-w-0 flex-1">
                <span className="block truncate">{t('sidebar.item.websiteSettings', 'Workspace settings')}</span>
                {workspace && <span className="block truncate text-sm text-muted-foreground">{workspace}</span>}
              </span>
              <Icon name="chevron-right" size={18} className="text-muted-foreground" />
            </Link>
          </li>
        )}
        <li>
          <button
            type="button"
            onClick={signOut}
            disabled={signingOut}
            className={`${ROW} text-destructive`}
            data-testid="more-sign-out"
          >
            <Icon name="logout" size={20} />
            <span className="flex-1">{t('sidebar.logout', 'Sign out')}</span>
          </button>
        </li>
      </ul>
      {signOutProblem}
    </div>
  );
}
