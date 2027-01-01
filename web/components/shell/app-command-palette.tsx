'use client';

/**
 * ⌘K (Ctrl K) everywhere in the app (WHIT-419; register 2.1c; the
 * CommandPalette card). One box finds a record, a page or an action, and its
 * last row is about agents.
 *
 * - Records come from `GET /api/search` (WHIT-783), which only returns what
 *   the caller may see, grouped by type with labels in both languages.
 * - Pages are the caller's own navigation, so a page they can't open is never
 *   offered.
 * - The agent row (owner decision D2, 1 Nov 2026): with no agent connected it
 *   reads "Connect an agent" and opens AI principals. Handing the words to a
 *   connected agent, whose answer arrives as a proposal in Approvals, waits
 *   for the whity-agent request channel (WHIT-814).
 * - Typing `/` switches to commands (WHIT-1069): `/new`, `/go`, `/invite`,
 *   `/switch`, `/theme`, `/lang`, `/help` ({@see buildCoreCommands}). Tab
 *   takes the highlighted command and moves on to its details; Enter runs.
 *   The slash KEY works on any layout, since the Arabic layout types "ظ"
 *   there. Words without the slash still find a command ("invite").
 *
 * The editor keeps its own palette (decision E.36); this one is mounted by the
 * standard shell only.
 */

import { api } from '@/lib/api/client';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useRouter } from 'next/navigation';
import { IconFile } from '@tabler/icons-react';
import { namedIcon } from '@/lib/named-icon';
import type { Icon as TablerIcon } from '@tabler/icons-react';
import { CommandPalette, type CommandPaletteItem } from '@whity/ui/command-palette';
import { Icon } from '@whity/ui/icon';
import { usePhoneWidth } from '@whity/ui/phone-tab-bar';
import { SearchScope } from '@whity/ui/search-scope';
import { usePageSearchStore, usePageSearchView, useSearchPlace } from '@whity/ui/page-search';
import { focusPageSearch, OPEN_COMMAND_PALETTE_EVENT, type SearchStart } from './open-search';
import { useSearchScopeLabels } from './page-search';
import { bestFirst, hasNarrowing, Marked, SearchNarrow, useWhyFound, WIDE, type Narrowed, type SearchAnswer } from './search-results';
import { useSwitchRefusalMessage } from '@/lib/workspace-switch';
import { useCurrentLanguage, useTranslation } from '@whity/features/i18n';
import { useNavigation } from '@/lib/navigation-context';
import { useNavItemLabels } from '@/lib/nav-item-labels';
import { useThemeMode } from '@/lib/theme-mode-context';
import { useAuth } from '@/lib/auth-context';
import { useToast } from '@/lib/toast-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import {
  APPROVE_NAMES,
  buildCoreCommands,
  useCommandTranslation,
  type CommandContext,
  type CommandOption,
  type PaletteCommand,
} from '@/lib/commands/core-commands';
import { readRecent, rememberCommand, rememberPlace, type Recent, type RecentPlace } from '@/lib/commands/recent';
import { usePaletteData } from '@/lib/commands/use-palette-data';
import { requestNew } from '@/lib/commands/new-intent';
import { fold, parseCommand, rank } from '@/lib/commands/parse';
import { localizedText } from '@whity/ui/localized-text';
import { isInSettingsArea, useSettingsGroups } from '@/components/settings/settings-area';
import { searchSettings, useSettingsIndex, type SettingEntry } from '@/components/settings/settings-index';
import { SETTINGS_HOME_HREF } from '@/lib/settings/my-settings';

const NEVER_HIDDEN = (): boolean => false;
import { recentFirst } from '@/lib/workspaces/recent';
import { useCanManageWorkspaces } from '@/lib/workspaces/my-workspaces';
import { useCanOfferWorkspaceCreate } from '@/lib/use-workspace-create';
import { useCurrentWorkspace } from '@/components/settings/scope';
import { useOptionalPluginFeatures } from '@/lib/plugin-features-context';
import {
  registeredWebExtensionActions,
  visibleWebExtensionActions,
  webExtensionActionHref,
} from '@/lib/plugin-web-extensions';
import { resolveText } from '@whity/plugin-sdk';


/** Marks the history entry that lets the phone's back close search. */
const BACK_ENTRY = 'whitySearch';

/**
 * On a phone, back closes search and stays on the page. Opening adds a history
 * entry for back to take; closing any other way takes it out again, and opening
 * a result waits for that, so back from the result is the page searched from.
 */
function useBackCloses(close: () => void) {
  const added = useRef(false);
  /** Our own way back is running; what was picked waits here for it. */
  const waiting = useRef<{ then?: () => void } | null>(null);

  useEffect(() => {
    const onPop = () => {
      if (added.current) {
        added.current = false;
        close();
      }
      const next = waiting.current?.then;
      waiting.current = null;
      next?.();
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, [close]);

  const add = useCallback(() => {
    if (added.current) return;
    added.current = true;
    window.history.pushState({ ...window.history.state, [BACK_ENTRY]: true }, '');
  }, []);
  const remove = useCallback((then?: () => void) => {
    if (added.current) {
      added.current = false;
      waiting.current = { then };
      window.history.back();
    } else if (then && waiting.current) {
      waiting.current.then = then;
    } else {
      then?.();
    }
  }, []);
  return { add, remove };
}

/** A nav item's icon by name; any non-curated Tabler icon loads on demand (WHIT-1245). */
function navIcon(name: string | undefined): TablerIcon {
  return namedIcon(name, IconFile);
}

/** Where the field stands on a computer, for search to open in its place. */
function fieldPlace(): { top: number; left: number; width: number } | null {
  for (const field of document.querySelectorAll('[data-search-anchor]')) {
    const at = field.getBoundingClientRect();
    if (at.width === 0) continue;
    const width = Math.min(Math.max(at.width, 576), window.innerWidth - 32);
    const left = document.documentElement.dir === 'rtl' ? at.right - width : at.left;
    return { top: at.top, left: Math.max(16, Math.min(left, window.innerWidth - width - 16)), width };
  }
  return null;
}

/** Search starts at two characters, and waits for a pause in typing. */
const MIN_QUERY = 2;
const DEBOUNCE_MS = 200;
/** Results of each kind; with one kind or time chosen there is room for more. */
const LIMIT = 5;
const NARROWED_LIMIT = 20;
/** Results of all kinds together. The rest is a press away, by its kind. */
const MOST = 8;
const NOTHING: SearchAnswer = { data: [], times: [] };

export function AppCommandPalette() {
  const t = useTranslation('common');
  const refusalMessage = useSwitchRefusalMessage();
  const commandT = useCommandTranslation();
  const router = useRouter();
  const { currentLanguage, availableLanguages, setLanguage } = useCurrentLanguage();
  const { items: navItems, refresh: refreshNav, isHidden = NEVER_HIDDEN } = useNavigation();
  // #2386: the operator may hide the Settings area itself (the `settings` id).
  const settingsHidden = isHidden(SETTINGS_HOME_HREF);
  const navLabels = useNavItemLabels();
  const {
    resolved: theme,
    preference: themePreference,
    setPreference: setThemePreference,
    toggle: toggleTheme,
  } = useThemeMode();
  const { user, memberships, switchTenant } = useAuth();
  const canCreateWorkspace = useCanOfferWorkspaceCreate();
  const canManageWorkspaces = useCanManageWorkspaces();
  const { has } = useCapabilities();
  const { addToast } = useToast();
  // Plugin web extensions' own actions ("New exam"), for the features this
  // person was given (the server's permission-filtered list).
  const pluginFeatures = useOptionalPluginFeatures()?.features;
  const pluginActions = useMemo(
    () =>
      visibleWebExtensionActions(
        registeredWebExtensionActions(),
        new Set((pluginFeatures ?? []).map((feature) => feature.id)),
        has
      ),
    [pluginFeatures, has]
  );
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');
  const phone = usePhoneWidth();
  const scopeLabels = useSearchScopeLabels();
  // The page's own list, which search looks through first (54-phone-search).
  const page = usePageSearchView();
  const place = useSearchPlace();
  const pageStore = usePageSearchStore();
  /** Open for a command typed in the page's field: without its slash, search is back there. */
  const [fromPage, setFromPage] = useState(false);
  const [anchor, setAnchor] = useState<{ top: number; left: number; width: number } | null>(null);
  // Every setting by name (WHIT-1084), asked for only while the palette is open.
  const ta = useTranslation('auth');
  const settingsGroups = useSettingsGroups({ enabled: open });
  const settingsIndex = useSettingsIndex(settingsGroups);
  const isSystemTenant = user?.tenant_id === 0;
  const settingsLabel = t('sidebar.item.settings', 'Settings');
  const { name: workspaceName } = useCurrentWorkspace();
  const [groups, setGroups] = useState<SearchAnswer['data']>([]);
  /** The answer to the words alone: what it can be narrowed down to. */
  const [wide, setWide] = useState<SearchAnswer>(NOTHING);
  const [only, setOnly] = useState<Narrowed>(WIDE);
  const whyFound = useWhyFound();
  // Until the server answers, "Nothing matches" would not be true.
  const [asking, setAsking] = useState(false);
  /** Why the records may not be all there are: search stopped before it was done, or gave no answer. */
  const [missing, setMissing] = useState<'some' | 'all' | null>(null);
  const request = useRef(0);

  // Recents are this person's in this workspace (WHIT-1070), read afresh at
  // each opening: they only change by running something, which closes it.
  const recentOwner = user ? `${user.id}:${user.tenant_id ?? ''}` : null;
  const recent = useMemo<Recent>(
    () => (open && recentOwner !== null ? readRecent(recentOwner) : { places: [], commands: [] }),
    [open, recentOwner],
  );
  const openPlace = useCallback(
    (place: RecentPlace) => {
      if (recentOwner !== null) rememberPlace(recentOwner, place);
      router.push(place.href);
    },
    [recentOwner, router],
  );

  const chatAvailable = navItems.some((item) => item.href === '/chat');
  const aiPage = navItems.find((item) => item.id === 'ai-principals');
  const approvalsPage = navItems.find((item) => item.href === '/admin/approvals');
  const parsedNow = parseCommand(query);
  const data = usePaletteData({
    open,
    wantWaiting: parsedNow !== null && parsedNow.named && APPROVE_NAMES.some((n) => fold(n) === fold(parsedNow.name)),
    chat: chatAvailable,
    words: parsedNow === null ? query.trim() : '',
    me: Number((user as { profile_id?: number } | null)?.profile_id ?? user?.id ?? 0) || null,
    documents: has('documents:read'),
    approvalsHref: approvalsPage?.href ?? null,
    arabic: currentLanguage === 'ar',
    unknownAgent: t('dashboard.agent.unknown', 'An agent'),
  });
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  /** The search on its way: typing on ends it, here and by this name on the server. */
  const asked = useRef<AbortController | null>(null);
  const [field] = useState(() => `field-${Math.random().toString(36).slice(2, 12).padEnd(8, '0')}`);

  const search = useCallback((text: string, by: Narrowed = WIDE) => {
    if (timer.current) clearTimeout(timer.current);
    asked.current?.abort();
    const q = text.trim();
    const id = ++request.current;
    // A command is not a record: `/new` asks nothing of the server.
    const asks = q.length >= MIN_QUERY && !q.startsWith('/');
    setAsking(asks);
    setMissing(null);
    setOnly(by);
    const narrowed = by.type !== null || by.time !== null;
    if (!asks) {
      setGroups([]);
      setWide(NOTHING);
      return;
    }
    timer.current = setTimeout(() => {
      const mine = new AbortController();
      asked.current = mine;
      void (async () => {
        try {
          const { data, response } = await api.GET('/api/v1/search', {
            params: { query: { q, limit: narrowed ? NARROWED_LIMIT : LIMIT, ...(by.type !== null ? { types: by.type } : {}), ...(by.time !== null ? { time: by.time } : {}) } },
            headers: { 'X-Search-Field': field },
            signal: mine.signal,
          });
          if (!response.ok) throw new Error('search');
          const body = (data ?? {}) as Partial<SearchAnswer>;
          // Only the latest query's answer lands; a slow earlier one is dropped.
          if (id !== request.current) return;
          setGroups(body.data ?? []);
          if (!narrowed) setWide({ data: body.data ?? [], times: body.times ?? [] });
          setMissing(body.incomplete === true ? 'some' : null);
        } catch {
          if (id !== request.current) return;
          setGroups([]);
          if (!narrowed) setWide(NOTHING);
          setMissing('all');
        } finally {
          if (id === request.current) setAsking(false);
        }
      })();
    }, narrowed ? 0 : DEBOUNCE_MS);
  }, [field]);

  useEffect(() => () => {
    if (timer.current) clearTimeout(timer.current);
    asked.current?.abort();
  }, []);

  const onQueryChange = useCallback(
    (text: string) => {
      setQuery(text);
      search(text);
    },
    [search],
  );

  const shut = useCallback(() => {
    setOpen(false);
    setQuery('');
    setGroups([]);
    setWide(NOTHING);
    setOnly(WIDE);
    setMissing(null);
    setFromPage(false);
  }, []);
  const { add: addBackEntry, remove: removeBackEntry } = useBackCloses(shut);

  const onOpenChange = useCallback(
    (next: boolean) => {
      if (next) return;
      shut();
      removeBackEntry();
    },
    [shut, removeBackEntry],
  );

  /** Back to the page's field, with these words in it. */
  const toPage = useCallback(
    (words: string) => {
      // Its field is on the page again before the cursor goes there, all within the tap.
      flushSync(() => {
        onOpenChange(false);
        pageStore?.setPlace('page');
        page?.onWords(words, true);
      });
      focusPageSearch();
    },
    [onOpenChange, page, pageStore],
  );

  // ⌘K / Ctrl K goes to this page's search, then everywhere, then closes; the search fields open it by event.
  useEffect(() => {
    const start = (from?: SearchStart) => {
      if (from === undefined && page !== null && place === 'page') {
        focusPageSearch();
        return;
      }
      if (phone) addBackEntry();
      setAnchor(fieldPlace());
      setOpen(true);
      setFromPage(from?.fromPage === true);
      onQueryChange(from?.words ?? page?.words ?? '');
    };
    const onKey = (event: KeyboardEvent) => {
      if ((event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        if (open) onOpenChange(false);
        else if (page !== null && document.activeElement?.closest('[data-page-search-field]')) {
          pageStore?.setPlace('everywhere');
          start({ words: page.words });
        } else start();
      }
    };
    // Drawn within the tap, or an iPhone would not open its keyboard for the field.
    const onOpen = (event: Event) => flushSync(() => start((event as CustomEvent<SearchStart | undefined>).detail ?? undefined));
    window.addEventListener('keydown', onKey);
    window.addEventListener(OPEN_COMMAND_PALETTE_EVENT, onOpen);
    return () => {
      window.removeEventListener('keydown', onKey);
      window.removeEventListener(OPEN_COMMAND_PALETTE_EVENT, onOpen);
    };
  }, [open, phone, page, place, pageStore, addBackEntry, onOpenChange, onQueryChange]);

  const commands = useMemo<PaletteCommand[]>(() => {
    const ctx: CommandContext = {
      can: has,
      // `/go` reaches every screen and every settings page (WHIT-1084): the
      // Settings area is one nav entry, its pages come from the settings index.
      pages: [
        ...navItems
          .filter((item) => item.href && !isInSettingsArea(item, isSystemTenant))
          .map((item) => ({ id: item.id, href: item.href, label: navLabels[item.id] ?? item.label })),
        ...(settingsHidden ? [] : [{ id: 'settings', href: SETTINGS_HOME_HREF, label: settingsLabel }]),
        ...settingsIndex
          .filter((entry) => !entry.id.includes('.'))
          .map((entry) => ({ id: `setting-${entry.id}`, href: entry.href, label: entry.label })),
      ],
      workspaces: recentFirst(memberships, user?.tenant_id).map((m) => ({
        id: m.tenant_id,
        name: localizedText(m.tenant_names, currentLanguage, m.tenant_name_language, m.tenant_name),
        names: [m.tenant_name, ...Object.values(m.tenant_names ?? {})],
      })),
      activeWorkspaceId: user?.tenant_id,
      switchWorkspace: (id) => {
        void (async () => {
          try {
            await switchTenant(id);
          } catch (err) {
            // Never silent (2026-11-22): the reason, in plain words.
            addToast(refusalMessage(err), 'error');
            return;
          }
          // The switch happened; a menu that fails to reload is not a refusal.
          await refreshNav().catch(() => undefined);
        })();
      },
      theme: themePreference,
      setTheme: setThemePreference,
      languages: availableLanguages.map((l) => ({ code: l.code, name: l.name })),
      language: currentLanguage ?? '',
      setLanguage: (code) => void setLanguage(code),
      go: (href) => router.push(href),
      newThing: (kind, text, href, target) => {
        requestNew({ kind, text, ...(target !== undefined ? { target } : {}) });
        router.push(href);
      },
      // A command only rewrites the query into another command, which never
      // searches, so the plain setter is enough.
      setQuery,
      waiting: data.waiting,
      waitingLoaded: data.waitingLoaded,
      agents: data.agents,
      connectAgentHref: aiPage?.href ?? null,
      canCreateWorkspace,
      canManageWorkspaces,
      isHidden,
    };
    return buildCoreCommands(commandT, ctx);
  }, [
    isHidden,
    settingsHidden,
    canCreateWorkspace,
    canManageWorkspaces,
    commandT,
    has,
    navItems,
    navLabels,
    isSystemTenant,
    settingsLabel,
    settingsIndex,
    memberships,
    currentLanguage,
    user?.tenant_id,
    switchTenant,
    refreshNav,
    addToast,
    refusalMessage,
    themePreference,
    setThemePreference,
    availableLanguages,
    setLanguage,
    router,
    data.waiting,
    data.waitingLoaded,
    data.agents,
    aiPage?.href,
  ]);

  /** A command as a row: picking it (or Tab) moves on to its details. */
  const commandRow = useCallback(
    (c: PaletteCommand, withKeywords: boolean): CommandPaletteItem => ({
      id: `command-${c.name}`,
      group: t('palette.group.commands', 'Commands'),
      label: `/${c.name}`,
      hint: c.description,
      keywords: withKeywords ? c.names.join(' ') : undefined,
      icon: <Icon name={c.icon} size={16} />,
      keepOpen: true,
      onComplete: () => setQuery(`/${c.name} `),
      onSelect: () => setQuery(`/${c.name} `),
    }),
    [t],
  );

  /** Command mode: the commands, or once one is named, its options. Null outside it. */
  const commandItems = useMemo<CommandPaletteItem[] | null>(() => {
    const parsed = parseCommand(query);
    if (parsed === null) return null;
    if (!parsed.named) return rank(parsed.name, commands, (c) => c.names).map((c) => commandRow(c, false));
    const typed = fold(parsed.name);
    const command = commands.find((c) => c.names.some((n) => fold(n) === typed));
    if (command === undefined) return [];
    // A command run is remembered by its name and the option picked, never by
    // the words typed after it (a title, an address stays out of storage).
    const remember = (o: CommandOption) => {
      if (o.keepOpen === true || recentOwner === null) return;
      if (o.place !== undefined) rememberPlace(recentOwner, o.place);
      else rememberCommand(recentOwner, o.complete?.trim() ?? `/${command.name}`);
    };
    return command.options(parsed.rest).map((o) => ({
      id: `option-${o.id}`,
      group: `/${command.name}`,
      label: o.label,
      hint: o.hint,
      icon: o.icon !== undefined ? <Icon name={o.icon} size={16} /> : undefined,
      keepOpen: o.keepOpen,
      disabled: o.disabled,
      agent: o.agent,
      onComplete: o.complete !== undefined ? () => setQuery(o.complete as string) : undefined,
      onSelect: () => {
        remember(o);
        o.run();
      },
    }));
  }, [query, commands, commandRow, recentOwner]);

  const items = useMemo<CommandPaletteItem[]>(() => {
    const ar = currentLanguage === 'ar';
    const records: CommandPaletteItem[] = [];
    const best = bestFirst(groups);
    for (const { hit, label } of only.type === null && only.time === null ? best.slice(0, MOST) : best) {
        const kind = ar ? label.ar : label.en;
        records.push({
          id: `record-${hit.type}-${hit.id}`,
          group: t('palette.group.records', 'Records'),
          label: hit.title,
          record: {
            kind: records.length === 0 ? t('palette.best', 'Best match · {kind}', { kind }) : kind,
            title: <Marked text={hit.title} words={hit.words} />,
            ...(hit.subtitle ? { line: <Marked text={hit.subtitle} words={hit.words} /> } : {}),
            why: whyFound(hit.why),
          },
          // A record type with no page is shown, greyed, rather than hidden.
          disabled: hit.url === null,
          // Search matched these; the palette must not filter them out again.
          always: true,
          onSelect: () => {
            if (hit.url) {
              openPlace({ id: `record-${hit.type}-${hit.id}`, label: hit.title, href: hit.url, hint: kind });
            }
          },
        });
    }

    const pages: CommandPaletteItem[] = navItems
      .filter((item) => item.href && !isInSettingsArea(item, isSystemTenant))
      .map((item) => {
        const NavIcon = navIcon(item.icon);
        return {
          id: `page-${item.id}`,
          group: t('palette.group.pages', 'Go to'),
          label: navLabels[item.id] ?? item.label,
          keywords: item.label,
          icon: <NavIcon size={16} />,
          onSelect: () => openPlace({ id: `page-${item.id}`, label: navLabels[item.id] ?? item.label, href: item.href }),
        };
      });
    // The Settings area is one place in Go to; its pages are in the Settings group below.
    if (!settingsHidden) pages.push({
      id: 'page-settings',
      group: t('palette.group.pages', 'Go to'),
      label: settingsLabel,
      keywords: 'settings preferences الإعدادات',
      icon: <Icon name="settings" size={16} />,
      onSelect: () => openPlace({ id: 'page-settings', label: settingsLabel, href: SETTINGS_HOME_HREF }),
    });
    // The public booking link, to give customers (WHIT-1117). Found by its
    // words in both languages whatever the screen's language.
    if (navItems.some((item) => item.id === 'calendar')) {
      const linkWords = 'booking bookings appointment appointments link url share customers book حجز الحجوزات موعد مواعيد رابط مشاركة شارك العملاء';
      pages.push(
        {
          id: 'page-booking-link',
          group: t('palette.group.pages', 'Go to'),
          label: t('palette.bookingLink', 'Booking link'),
          hint: t('palette.bookingLinkHint', 'The address customers book at'),
          keywords: linkWords,
          icon: <Icon name="link" size={16} />,
          onSelect: () => openPlace({ id: 'page-booking-link', label: t('palette.bookingLink', 'Booking link'), href: '/calendar#booking-link' }),
        },
        {
          id: 'action-share-booking-link',
          group: t('palette.group.pages', 'Go to'),
          label: t('palette.shareBookingLink', 'Share booking link'),
          hint: t('palette.shareBookingLinkHint', 'WhatsApp, email, copy or a QR code'),
          keywords: linkWords,
          icon: <Icon name="send" size={16} />,
          onSelect: () => openPlace({ id: 'action-share-booking-link', label: t('palette.shareBookingLink', 'Share booking link'), href: '/calendar?share=booking-link' }),
        }
      );
    }

    // Every setting by name, in both languages, whatever the screen's language
    // (WHIT-1084). Matched here with Arabic folding, so the palette must not
    // filter them again. WHIT-1078's notifications row is one of them now.
    const scopeText = (entry: SettingEntry) =>
      entry.scope === 'account'
        ? ta('settings.scope.account', 'All your workspaces')
        : entry.scope === 'device'
        ? ta('settings.scope.device', 'This device')
        : workspaceName || ta('settings.scope.thisWorkspace', 'This workspace');
    const settingRows: CommandPaletteItem[] = query.trim().startsWith('/')
      ? []
      : searchSettings(settingsIndex, query).map((entry) => ({
          id: `setting-${entry.id}`,
          group: t('palette.group.settings', 'Settings'),
          label: entry.label,
          // The place names the workspace already for You in [workspace]; no need twice.
          hint: entry.place.includes(scopeText(entry)) ? entry.place : `${entry.place} · ${scopeText(entry)}`,
          always: true,
          icon: <Icon name="settings" size={16} />,
          onSelect: () => openPlace({ id: `setting-${entry.id}`, label: entry.label, href: entry.href, hint: entry.place }),
        }));

    const actions: CommandPaletteItem[] = [
      {
        id: 'action-theme',
        group: t('palette.group.actions', 'Actions'),
        label:
          theme === 'dark'
            ? t('palette.action.lightMode', 'Switch to light mode')
            : t('palette.action.darkMode', 'Switch to dark mode'),
        icon: <Icon name={theme === 'dark' ? 'sun' : 'moon'} size={16} />,
        onSelect: toggleTheme,
      },
      {
        id: 'action-account',
        group: t('palette.group.actions', 'Actions'),
        label: t('palette.action.account', 'Open my settings'),
        icon: <Icon name="user" size={16} />,
        onSelect: () => router.push('/settings'),
      },
    ].filter((action) => action.id !== 'action-account' || !settingsHidden);

    // A plugin's actions sit with core's, in the reader's language, and answer
    // to both languages' words. Like core's, they only open a page.
    actions.push(
      ...pluginActions.map((action) => {
        const label = resolveText(action.label, currentLanguage ?? 'en') ?? '';
        const hint = resolveText(action.hint, currentLanguage ?? 'en') ?? undefined;
        const ActionIcon = navIcon(action.icon);
        const href = webExtensionActionHref(action);
        const id = `plugin-action-${action.plugin}-${action.id}`;
        return {
          id,
          group: t('palette.group.actions', 'Actions'),
          label,
          hint,
          keywords: [action.label.en, action.label.ar, ...(action.keywords ?? [])].filter(Boolean).join(' '),
          icon: <ActionIcon size={16} />,
          onSelect: () => openPlace({ id, label, href }),
        };
      }),
    );

    // Typing "invite" without the slash still finds the command; its names
    // in both languages are what it matches on. Hidden on an empty box, which
    // would otherwise list every command twice over.
    const commandRows: CommandPaletteItem[] =
      query.trim() === '' ? [] : commands.filter((c) => c.name !== 'help').map((c) => commandRow(c, true));

    // The empty box leads with what this person opened and ran lately: the
    // palette's own recents, then their recent documents from the server.
    const recentRows: CommandPaletteItem[] = [];
    if (query.trim() === '') {
      const group = t('palette.group.recent', 'Recent');
      const seen = new Set<string>();
      for (const place of [...recent.places, ...data.recentDocuments]) {
        if (seen.has(place.href)) continue;
        seen.add(place.href);
        recentRows.push({
          id: `recent-${place.id}`,
          group,
          label: place.label,
          hint: place.hint,
          icon: <Icon name="clock" size={16} />,
          onSelect: () => openPlace(place),
        });
      }
      for (const line of recent.commands) {
        recentRows.push({
          id: `recent-command-${line}`,
          group,
          label: line,
          icon: <Icon name="keyboard" size={16} />,
          keepOpen: true,
          onComplete: () => setQuery(`${line} `),
          onSelect: () => setQuery(`${line} `),
        });
      }
    }

    const chatRows: CommandPaletteItem[] = data.chats.map((c) => ({
      id: `chat-${c.kind}-${c.id}`,
      group: t('palette.group.chat', 'Chat'),
      label: c.name,
      hint: c.kind === 'person' ? t('palette.chat.person', 'Write to them') : c.topic || t('palette.chat.channel', 'Channel'),
      // The server matched it; a topic can hold the words when the name doesn't.
      keywords: query,
      icon: <Icon name={c.kind === 'person' ? 'user' : 'comment'} size={16} />,
      onSelect: () => router.push(c.kind === 'person' ? `/chat?with=${c.id}` : `/chat?c=${c.id}`),
    }));

    // 2.1c: the last row asks an agent. With an agent to ask, it carries the
    // words into `/ask`, where the person picks which; without one it offers
    // to connect one (D2), to people who may open AI principals.
    const askable = data.agents !== null && data.agents.length > 0;
    const words = query.trim();
    // On a phone, what the results were narrowed down to needs the room.
    const crowded = phone && records.length > 0 && (only.type !== null || only.time !== null);
    const agent: CommandPaletteItem[] = crowded
      ? []
      : askable
      ? [
          {
            id: 'agent-ask',
            group: t('palette.group.agent', 'Ask an agent'),
            label: words === '' ? t('palette.agent.ask', 'Ask an agent') : t('palette.agent.askWith', 'Ask an agent: {words}', { words }),
            hint: t('palette.agent.hint', 'It suggests; you approve'),
            agent: true,
            always: true,
            keepOpen: true,
            icon: <Icon name="robot" size={16} />,
            onComplete: () => setQuery(`/ask ${words}`),
            onSelect: () => setQuery(`/ask ${words}`),
          },
        ]
      : aiPage
      ? [
          {
            id: 'agent-connect',
            group: t('palette.group.agent', 'Ask an agent'),
            label: t('palette.agent.connect', 'Connect an agent'),
            hint: t('palette.agent.hint', 'It suggests; you approve'),
            agent: true,
            always: true,
            icon: <Icon name="robot" size={16} />,
            onSelect: () => router.push(aiPage.href),
          },
        ]
      : [];

    return [...recentRows, ...settingRows, ...records, ...chatRows, ...pages, ...actions, ...commandRows, ...agent];
  }, [groups, only, phone, whyFound, navItems, navLabels, settingsHidden, settingsLabel, settingsIndex, isSystemTenant, ta, workspaceName, currentLanguage, theme, toggleTheme, router, t, query, commands, commandRow, recent, data.recentDocuments, data.chats, data.agents, aiPage, openPlace, pluginActions]);

  const commandMode = commandItems !== null;
  const rows = commandItems ?? items;
  // What closes search and goes somewhere goes there once the back entry is gone.
  const shown = useMemo(
    () => (phone ? rows.map((row) => (row.keepOpen === true ? row : { ...row, onSelect: () => removeBackEntry(row.onSelect) })) : rows),
    [phone, rows, removeBackEntry],
  );

  const note =
    commandMode || asking || missing === null
      ? undefined
      : missing === 'some'
        ? t('palette.incomplete', 'The search stopped before it looked everywhere, so there may be more. Add a word to narrow it down.')
        : t('palette.failed', 'Search didn’t work just now. Try again in a moment.');

  const nothing = t('palette.empty', 'Nothing close enough. Try another word, a name or a month.');
  const searched = !commandMode && query.trim().length >= MIN_QUERY;

  return (
    <CommandPalette
      open={open}
      onOpenChange={onOpenChange}
      items={shown}
      query={query}
      onQueryChange={(text) => {
        if (fromPage && !text.startsWith('/')) toPage(text);
        else onQueryChange(text);
      }}
      anchor={anchor}
      slashLabel={t('palette.mode.commands', 'Commands')}
      filter={!commandMode}
      mode={commandMode ? t('palette.mode.commands', 'Commands') : undefined}
      slashKey
      phone={phone}
      closeLabel={t('common.close', 'Close')}
      scope={
        // Commands are the same wherever you are, so there is nothing to choose.
        page !== null && !commandMode ? (
          <SearchScope
            value={fromPage ? 'page' : 'everywhere'}
            labels={scopeLabels}
            onValueChange={(next) => {
              if (next === 'page') return toPage(query);
              pageStore?.setPlace(next);
              setFromPage(false);
            }}
          />
        ) : undefined
      }
      countLabel={(count) =>
        commandMode
          ? t('palette.count.commands', '{count} commands', { count })
          : t('palette.count.results', '{count} results', { count })
      }
      label={t('palette.label', 'Search and commands')}
      placeholder={t('palette.placeholder', 'Search, or type / for commands')}
      emptyLabel={
        commandMode
          ? t('palette.empty.command', 'No command matches. Type /help to see them all.')
          : asking
          ? t('palette.searching', 'Searching…')
          : (note ?? nothing)
      }
      note={note}
      noneLabel={searched ? (asking ? t('palette.searching', 'Searching…') : (note ?? nothing)) : undefined}
      narrow={
        searched && hasNarrowing(wide) ? (
          <SearchNarrow answer={wide} most={LIMIT} value={only} onValueChange={(next) => search(query, next)} arabic={currentLanguage === 'ar'} />
        ) : undefined
      }
      footer={{
        move: t('palette.footer.move', 'to move'),
        open: t('palette.footer.open', 'to open'),
        complete: commandMode ? t('palette.footer.complete', 'to pick') : undefined,
        close: t('palette.footer.close', 'to close'),
      }}
    />
  );
}
