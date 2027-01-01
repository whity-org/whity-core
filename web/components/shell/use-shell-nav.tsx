'use client';

/**
 * The app's navigation as data, shared by the sidebar (desktop, drawer and
 * rail) and the phone's tab bar and More page (`PwNav`). Built once from
 * `GET /api/v1/navigation`, in the same groups and order everywhere, so the
 * phone's More lists exactly what the sidebar holds (PW.2).
 */

import { usePathname } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import { namedIcon } from '@/lib/named-icon';
import type { AppSidebarNavGroup, AppSidebarNavItem } from '@whity/ui/app-sidebar';
import { navGroupsFromServerItems } from '@whity/features/nav';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { IconDashboard, IconSettings } from '@tabler/icons-react';
import type { Icon } from '@tabler/icons-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { api, apiFetch } from '@/lib/api/client';
import { useNavItemLabels } from '@/lib/nav-item-labels';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import {
  PLATFORM_SETTINGS_TABS,
  SETTINGS_AREA_NAV_IDS,
  SETTINGS_AREA_PREFIXES,
  WORKSPACE_PAGE_NAV_IDS,
  WORKSPACE_PAGE_PREFIXES,
} from '@/components/settings/settings-area';
import { SETTINGS_HOME_HREF } from '@/lib/settings/my-settings';
import { useBranding } from '@/lib/branding-context';
import { inLanguage, menuForRoles } from '@/lib/skin';
import type { SkinMenu } from '@whity/plugin-sdk/skin';

const NEVER_HIDDEN = (): boolean => false;

/**
 * Resolve a navigation `icon` name to a Tabler icon component.
 *
 * Core nav items emit kebab-case names (e.g. `"building-community"`), but
 * plugins may supply any Tabler icon by its kebab/snake name or its full
 * PascalCase component name (e.g. `"IconUsers"`). {@link namedIcon} resolves
 * the curated set at once and loads any other Tabler icon on demand, falling
 * back to a safe default for unknown names so a plugin can never render a
 * missing-icon hole.
 */
export function resolveIcon(name: string | undefined): Icon {
  // Whity's own names first (decision 5.1, `handoff/icons/icons.json`): core
  // registers `comment`, `customer`, `list-todo` and `dashboard`, which are
  // curated names, not Tabler's. Any other Tabler name loads on demand
  // (WHIT-1245) instead of shipping the whole icon set to every page.
  return namedIcon(name, IconDashboard);
}

/**
 * The order the nav's groups appear in, and the only place that sequence is
 * decided. The server says which group each page belongs to (`group` on every
 * `navigation.register` item) and where it sits WITHIN that group (`order`);
 * it deliberately does not say which group comes first, because that is a
 * layout question and the answer differs per client — a Flutter nav rail may
 * want the same pages in a different sequence.
 *
 * A group id missing from this list still renders, after the declared ones —
 * a plugin inventing its own group appears rather than vanishing. `plugins` is
 * listed because `PluginNavigationBridge` defaults every plugin-contributed
 * feature to it, so it is a known-but-not-core group.
 */
const NAV_GROUP_ORDER = [
  'overview',
  // Register, section 27: Work follows the top items, then Operations.
  // WHIT-1082 folded Operations into Work while it held only Contacts; with
  // Inventory it holds two, as the register says (IV.23, WHIT-1233).
  'work',
  'operations',
  'people',
  'ai',
  'documents',
  'platform',
  'settings',
  'plugins',
] as const;

/**
 * The groups core used before the app map's (WHIT-805), still accepted from
 * plugins that name them: each lands in the group that now holds its pages,
 * so a plugin's item sits beside its neighbours instead of under an old
 * heading of its own.
 */
const LEGACY_NAV_GROUPS: Readonly<Record<string, string>> = {
  access: 'people',
  records: 'documents',
  extend: 'platform',
  system: 'platform',
};

/** The personal account page's nav item; the footer's user row opens it instead. */
export const ACCOUNT_SETTINGS_ITEM_ID = 'settings';


/** The system tenant: the only one that runs the platform itself. */
export const SYSTEM_TENANT_ID = 0;

/**
 * The group order with each plugin-declared group placed after the group it
 * names (#2887). A group placed after another plugin group follows it once
 * that one is placed; one naming a group that isn't there keeps today's place,
 * after the declared groups.
 */
export function groupOrderWithPluginGroups(
  base: readonly string[],
  items: readonly { group?: string; groupAfter?: string }[],
): string[] {
  const order = [...base];
  const pending = new Map<string, string>();
  for (const item of items) {
    if (item.group && item.groupAfter && !order.includes(item.group) && !pending.has(item.group)) {
      pending.set(item.group, item.groupAfter);
    }
  }
  // Groups placed after other plugin groups resolve over a few passes; the
  // pass count bounds a cycle (a after b, b after a), which then stays put.
  for (let pass = 0; pass <= pending.size && pending.size > 0; pass++) {
    for (const [group, after] of [...pending]) {
      const at = order.indexOf(after);
      if (at === -1) continue;
      // After `after` and any plugin groups already placed right behind it,
      // so two groups following `overview` keep their declaration order.
      let insertAt = at + 1;
      while (insertAt < order.length && !base.includes(order[insertAt])) insertAt++;
      order.splice(insertAt, 0, group);
      pending.delete(group);
    }
  }
  return order;
}

/** Fallback heading for a group the shell has no translated label for. */
function prettifyGroupId(groupId: string): string {
  return groupId
    .split(/[-_\s]+/)
    .filter(Boolean)
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ');
}


/**
 * The reads behind the waiting counts, shared by every mounted shell
 * (WHIT-1245). The sidebar and the phone tab bar are both mounted, one hidden
 * by CSS, and each used to make its own on every page change. A
 * read for the same page and the same nudge within a moment is answered from
 * the one already made. A nudge or a new page is a new key, so counts still
 * follow every change.
 */
let lastWaitingRead: { key: string; at: number; counts: Promise<Record<string, number>> } | null = null;
const WAITING_READ_SHARE_MS = 2000;

function sharedWaitingCounts(key: string, withReports: boolean): Promise<Record<string, number>> {
  const now = Date.now();
  if (lastWaitingRead !== null && lastWaitingRead.key === key && now - lastWaitingRead.at < WAITING_READ_SHARE_MS) {
    return lastWaitingRead.counts;
  }
  const counts = readWaitingCounts(withReports);
  lastWaitingRead = { key, at: now, counts };
  return counts;
}

async function readWaitingCounts(withReports: boolean): Promise<Record<string, number>> {
  // Read at once; a failed one shows no count rather than a wrong one.
  const [waiting, chats, reports] = await Promise.all([
    api.GET('/api/v1/me/waiting', { params: { query: { limit: 1 } } }).catch(() => null),
    api.GET('/api/v1/chat/inbox').catch(() => null),
    withReports ? api.GET('/api/v1/problem-reports/count').catch(() => null) : null,
  ]);
  const list = (result: { data?: unknown } | null): Record<string, unknown>[] => {
    const body = result?.data as { data?: unknown } | undefined;
    return Array.isArray(body?.data) ? (body.data as Record<string, unknown>[]) : [];
  };
  const sum = (rows: Record<string, unknown>[], key: string) =>
    rows.reduce((total, row) => total + (typeof row[key] === 'number' ? (row[key] as number) : 0), 0);
  // The Inbox holds agents' proposals too (owner, 16 Nov 2026), so its count
  // does; Approvals keeps its own count of them. Both are the counts the Inbox
  // itself shows, from the same place (WHIT-1816).
  const counts = (waiting?.data as { counts?: { total?: number; proposals?: number } } | undefined)?.counts;
  const inbox = counts?.total ?? 0;
  const approvals = counts?.proposals ?? 0;
  // Chat (CH.3, UC.1): unread messages over every chat the person is in,
  // customer conversations included for people who may read them.
  const chat = sum(list(chats), 'unread');
  // Problem reports nobody has looked at yet (WHIT-2180).
  return { inbox, approvals, chat, 'problem-reports': reports?.data?.data.new ?? 0 };
}

/**
 * How many things wait for the person, by nav item id: the Inbox's items and,
 * among them, the agent proposals waiting for their approval (both the counts
 * of `GET /api/me/waiting`, which the Inbox page shows too), and unread
 * chat messages (`GET /api/v1/chat/inbox`, the sidebar's and the phone tab bar's Chat count). Re-read on every page change, so acting
 * on an item and moving on updates the count. A failed read shows no count
 * rather than a wrong one. `withReports`: the person has Problem reports in
 * their menu, so its new ones are counted too.
 */
export function useWaitingCounts(pathname: string | null, withReports = false): Record<string, number> {
  const { user } = useAuth();
  // Read at fetch time, not a dependency: auth resolving is not a page change
  // and must not cost more reads.
  const reader = useRef('');
  const readerKey = `${user?.id ?? ''}@${user?.tenant_id ?? ''}`;
  useEffect(() => {
    reader.current = readerKey; // runs before the read below in the same commit
  }, [readerKey]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  // A page that just changed what waits (Approvals after a decision) says so
  // with WAITING_CHANGED_EVENT, so the count follows without a navigation.
  const [nudge, setNudge] = useState(0);
  useEffect(() => {
    const onChanged = () => setNudge((n) => n + 1);
    window.addEventListener(WAITING_CHANGED_EVENT, onChanged);
    return () => window.removeEventListener(WAITING_CHANGED_EVENT, onChanged);
  }, []);

  useEffect(() => {
    let cancelled = false;
    // Keyed by who is reading too, so a sign-out and back in as someone else
    // within the sharing window never shows the previous person's counts.
    void sharedWaitingCounts(`${reader.current}${pathname ?? ''}#${nudge}${withReports ? '+reports' : ''}`, withReports).then((next) => {
      if (!cancelled) setCounts((prev) => ({ ...prev, ...next }));
    });
    return () => {
      cancelled = true;
    };
  }, [pathname, nudge, withReports]);

  return counts;
}

interface PluginCount {
  count: number;
  urgent: boolean;
}

const lastPluginReads = new Map<string, { at: number; count: Promise<PluginCount | null> }>();

/** One read for the sidebar and the phone's menu together, as sharedWaitingCounts does. */
function sharedPluginCount(key: string, path: string): Promise<PluginCount | null> {
  const now = Date.now();
  for (const [known, read] of lastPluginReads) {
    if (now - read.at >= WAITING_READ_SHARE_MS) lastPluginReads.delete(known);
  }
  const shared = lastPluginReads.get(key);
  if (shared) return shared.count;
  const count = apiFetch(path)
    .then(async (response) => {
      if (!response.ok) return null;
      // `{"count": 3}` or `{"data": {"count": 3}}`, as a customer screen's count may answer.
      type Answer = { count?: unknown; urgent?: unknown };
      const body = (await response.json()) as (Answer & { data?: Answer | null }) | null;
      const data = body?.data ?? body;
      const number = data?.count;
      return typeof number === 'number' && Number.isInteger(number) && number >= 0 ? { count: number, urgent: data?.urgent === true } : null;
    })
    .catch(() => null);
  lastPluginReads.set(key, { at: now, count });
  return count;
}

/**
 * What plugins say waits behind their own menu entries (`count`, SDK 1.296),
 * by route, so entries that name the same route share one read. Asked again on
 * every page change, as the Inbox's count is; a route that fails shows nothing.
 */
function usePluginCounts(items: readonly { countPath?: string }[], pathname: string | null): Record<string, PluginCount> {
  const { user } = useAuth();
  const reader = `${user?.id ?? ''}@${user?.tenant_id ?? ''}`;
  const paths = [...new Set(items.flatMap((item) => (item.countPath ? [item.countPath] : [])))].sort().join('\n');
  const [counts, setCounts] = useState<Record<string, PluginCount>>({});
  const [nudge, setNudge] = useState(0);
  useEffect(() => {
    const onChanged = () => setNudge((n) => n + 1);
    window.addEventListener(WAITING_CHANGED_EVENT, onChanged);
    return () => window.removeEventListener(WAITING_CHANGED_EVENT, onChanged);
  }, []);
  useEffect(() => {
    if (paths === '') return;
    let cancelled = false;
    void Promise.all(
      paths.split('\n').map(async (path) => [path, await sharedPluginCount(`${reader} ${path} ${pathname ?? ''}#${nudge}`, path)] as const),
    ).then((read) => {
      if (!cancelled) setCounts(Object.fromEntries(read.flatMap(([path, count]) => (count ? [[path, count]] : []))));
    });
    return () => {
      cancelled = true;
    };
  }, [paths, pathname, nudge, reader]);
  return counts;
}

/**
 * A skin's menu (WHIT-1722): its entries first, in its order and words, then
 * the rest. `rest: 'more'` folds the rest into one group. An entry the person
 * has no permission for was never in `groups`, so a menu can't reveal one.
 *
 * Entries of a plugin's own group that the menu keeps together keep that
 * group's heading (WHIT-2318). `settingsPages` are pages that open inside
 * Settings: one the menu names gets a place of its own, the rest stay there.
 */
export function applySkinMenu(
  groups: AppSidebarNavGroup[],
  menu: SkinMenu | null,
  language: string | null,
  more: string,
  settingsPages: AppSidebarNavItem[] = [],
): AppSidebarNavGroup[] {
  if (menu === null) return groups;
  const all = new Map(settingsPages.map((item) => [item.id, { item, group: undefined as AppSidebarNavGroup | undefined }] as const));
  for (const group of groups) for (const item of group.items) all.set(item.id, { item, group });
  const first: AppSidebarNavGroup[] = [];
  const taken = new Set<string>();
  for (const { id, label } of menu.items) {
    const found = all.get(id);
    if (!found || taken.has(id)) continue;
    taken.add(id);
    const heading = found.group?.label !== undefined && !(NAV_GROUP_ORDER as readonly string[]).includes(found.group.id) ? found.group : undefined;
    const last = first.at(-1);
    const item = { ...found.item, label: inLanguage(label, language) ?? found.item.label };
    if (last && last.label === heading?.label) last.items.push(item);
    else first.push({ id: first.length === 0 ? 'skin' : `skin-${first.length}`, label: heading?.label, items: [item] });
  }
  const rest = groups
    .map((group) => ({ ...group, items: group.items.filter((item) => !taken.has(item.id)) }))
    .filter((group) => group.items.length > 0);
  // Settings stays at the foot whatever the menu does with the rest.
  // One of its pages that has its own place lights up there, not here too.
  const ownPlaceOpen = settingsPages.some((item) => item.active && taken.has(item.id));
  const foot = rest
    .filter((group) => group.id === 'settings')
    .map((group) => (ownPlaceOpen ? { ...group, items: group.items.map((item) => ({ ...item, active: false })) } : group));
  const others = rest.filter((group) => group.id !== 'settings');
  const folded = menu.rest === 'more' && others.length > 0 ? [{ id: 'more', label: more, items: others.flatMap((group) => group.items) }] : others;
  return [...first, ...folded, ...foot];
}

export interface ShellNav {
  groups: AppSidebarNavGroup[];
  /** Waiting counts by nav item id (`inbox`, `approvals`, `chat`). */
  counts: Record<string, number>;
  /** Server nav items by id, for the tab bar's fixed places. */
  hrefOf: (id: string) => string | undefined;
  /** What the skin's menu calls an item, for the tab bar; undefined where it says nothing. */
  skinLabelOf: (id: string) => string | undefined;
}

/** The nav groups and counts the shell renders, from the server's items. */
export function useShellNav(): ShellNav {
  const pathname = usePathname();
  const { user, memberships } = useAuth();
  const { skin } = useBranding();
  const language = useLanguageCode();
  const { items: navItems, isHidden = NEVER_HIDDEN } = useNavigation();
  // #2386: the operator may hide the Settings area itself (the `settings` id).
  const settingsHidden = isHidden(SETTINGS_HOME_HREF);
  const t = useTranslation('common');

  // Literal `t()` calls, not a computed key — `i18n:extract` rebuilds the
  // catalogue by scanning the source for them, so a dynamic
  // `t('sidebar.group.' + id)` would never make it into the translations
  // table and every heading would render as a raw key.
<<<<<<< HEAD
  const counts = useWaitingCounts(pathname, navItems.some((item) => item.id === 'problem-reports'));
=======
  const counts = useWaitingCounts(pathname);
  const pluginCounts = usePluginCounts(navItems, pathname);
>>>>>>> origin/develop
  const isSystemTenant = user?.tenant_id === SYSTEM_TENANT_ID;

  // The top group (Dashboard, Inbox) has no heading, as on the app map. The
  // admin group is the Platform on the system tenant, which runs the whole
  // deployment, and the Workspace everywhere else.
  const groupLabels = useMemo<Record<string, string | undefined>>(
    () => ({
      overview: undefined,
      work: t('sidebar.group.work', 'Work'),
      operations: t('sidebar.group.operations', 'Operations'),
      people: t('sidebar.group.people', 'People'),
      ai: t('sidebar.group.ai', 'AI'),
      documents: t('sidebar.group.documents', 'Documents'),
      platform: isSystemTenant
        ? t('sidebar.group.platform', 'Platform')
        : t('sidebar.group.workspace', 'Workspace'),
      settings: t('sidebar.group.settings', 'Settings'),
      plugins: t('sidebar.group.plugins', 'Plugins'),
    }),
    [t, isSystemTenant],
  );

  // The same literal-`t()` discipline as the group headings above, for the
  // same reason and one more: an item's `label` arrives from
  // `GET /api/v1/navigation`, where it is a hardcoded English string in the
  // registry rather than a `t()` call. Nothing scans that registry, so none of
  // these names has ever reached the catalogue — which is why an Arabic sidebar
  // used to read its GROUP headings in Arabic and every PAGE name under them in
  // English.
  //
  // Keyed by the server's stable item `id`, never by its English text, so
  // rewording a label upstream is a translation edit and not a key rename. An
  // id this map does not know keeps the server's label: that is the case for
  // every plugin-contributed entry, whose name is a plugin's to give.
  const itemLabels = useNavItemLabels();

  const { built, settingsPages } = useMemo(() => {
    // The Settings area (WHIT-806, owner decision D1): every settings page,
    // the data pages it holds and the server's `settings` group become ONE
    // entry at the foot, opening the area's own sub-nav. Since WHIT-1081 your
    // own settings are in the same area, so the entry is there for everyone,
    // members who can change nothing of the workspace's included.
    // Billing, Plugins, Audit log and Notification log join it too for a
    // workspace (WHIT-1082); the system tenant keeps them in Platform.
    const inSettingsArea = (item: { id: string; group?: string }) =>
      item.group === 'settings' ||
      (SETTINGS_AREA_NAV_IDS as readonly string[]).includes(item.id) ||
      (!isSystemTenant && item.id in WORKSPACE_PAGE_NAV_IDS);
    const settingsPrefixes: readonly string[] = isSystemTenant
      ? SETTINGS_AREA_PREFIXES
      : [...SETTINGS_AREA_PREFIXES, ...WORKSPACE_PAGE_PREFIXES];
    const regrouped = navItems
      .filter((item) => !inSettingsArea(item) && item.id !== ACCOUNT_SETTINGS_ITEM_ID)
      .map((item) =>
        item.group && LEGACY_NAV_GROUPS[item.group]
          ? { ...item, group: LEGACY_NAV_GROUPS[item.group] }
          : item,
      );
    // #2887: a plugin's own groups carry their heading (already in the
    // reader's language) and where they sit, on each of their items.
    const pluginGroupLabels = new Map<string, string>();
    for (const item of regrouped) {
      if (item.group && item.groupLabel && !pluginGroupLabels.has(item.group)) {
        pluginGroupLabels.set(item.group, item.groupLabel);
      }
    }
    const look = {
      currentPath: pathname,
      groupOrder: groupOrderWithPluginGroups(NAV_GROUP_ORDER, regrouped),
      groupLabel: (groupId) =>
        groupId in groupLabels
          ? groupLabels[groupId]
          : (pluginGroupLabels.get(groupId) ?? prettifyGroupId(groupId)),
      itemLabel: (itemId) => itemLabels[itemId],
      renderIcon: (icon) => {
        const IconComponent = resolveIcon(icon);
        return <IconComponent size={20} />;
      },
    } satisfies Parameters<typeof navGroupsFromServerItems>[1];
    const built = navGroupsFromServerItems(regrouped, look);
    // What the server lists for this person inside Settings, for a skin's menu to name.
    const settingsPages = settingsHidden
      ? []
      : navGroupsFromServerItems(navItems.filter(inSettingsArea), look).flatMap((group) => group.items);
    const countLabel = (count: number) =>
      t('sidebar.count.waiting', '{count} waiting').replace('{count}', String(count));
    const urgentLabel = (count: number) =>
      t('sidebar.count.urgent', '{count} waiting, some urgent').replace('{count}', String(count));
    const countPaths = new Map(navItems.map((item) => [item.id, item.countPath]));
    const withCounts = built.map((group) => ({
      ...group,
      items: group.items.map((item) => {
        if (counts[item.id]) return { ...item, count: counts[item.id], countLabel: countLabel(counts[item.id]) };
        const own = pluginCounts[countPaths.get(item.id) ?? ''];
        return own?.count
          ? { ...item, count: own.count, countUrgent: own.urgent, countLabel: (own.urgent ? urgentLabel : countLabel)(own.count) }
          : item;
      }),
    }));
    if (settingsHidden) return { built: withCounts, settingsPages };
    const groups = [
      ...withCounts,
      {
        id: 'settings',
        items: [
          {
            id: 'settings-area',
            label: t('sidebar.item.settings', 'Settings'),
            href: SETTINGS_HOME_HREF,
            icon: <IconSettings size={20} />,
            active:
              !Object.values(PLATFORM_SETTINGS_TABS).includes(pathname ?? '') &&
              settingsPrefixes.some(
                (prefix) => pathname === prefix || (pathname ?? '').startsWith(`${prefix}/`),
              ),
          },
        ],
      },
    ];
    return { built: groups, settingsPages };
  }, [navItems, pathname, groupLabels, itemLabels, counts, pluginCounts, t, isSystemTenant, settingsHidden]);

  const menu = useMemo(() => {
    const roles = memberships?.find((membership) => membership.tenant_id === user?.tenant_id)?.roles ?? [];
    return menuForRoles(skin, [...roles.map(String), user?.role ?? '']);
  }, [skin, memberships, user]);
  const groups = useMemo(() => applySkinMenu(built, menu, language, t('sidebar.group.more', 'More'), settingsPages), [built, settingsPages, menu, language, t]);
  const skinLabelOf = (id: string) => inLanguage(menu?.items.find((item) => item.id === id)?.label, language) ?? undefined;

  const hrefOf = useMemo(() => {
    const byId = new Map(navItems.map((item) => [item.id, item.href]));
    return (id: string) => byId.get(id);
  }, [navItems]);

  return { groups, counts, hrefOf, skinLabelOf };
}
