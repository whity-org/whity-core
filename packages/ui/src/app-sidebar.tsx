import * as React from "react"
import {
  IconChevronDown,
  IconChevronLeft,
  IconChevronRight,
  IconMenu2,
  IconSearch,
  IconX,
} from "@tabler/icons-react"

import { RailTooltip } from "./tooltip"
import { cn } from "./utils"

/**
 * PRESENTATIONAL app-shell sidebar only — a controlled, data-driven nav
 * chrome. Fetching nav items (RBAC/tenant-filtered), branding, tenant/team
 * switching, and theme/direction toggles belong to the app-specific
 * composed wrapper (e.g. web/components/sidebar.tsx's `Sidebar`), which
 * renders this component and passes it `groups` + slot content — the same
 * split Breadcrumb already draws between itself and route-derived crumbs.
 *
 * Multi-tenant + multi-team: `tenantSwitcher` and `teamSwitcher` are
 * independent optional slots (see each prop's doc below) built from the
 * shared `Switcher` primitive — a user might have many tenants and no
 * teams, one tenant and many teams, both, or neither; which nav `groups`
 * to pass is entirely the composed caller's decision (e.g. re-fetch/swap
 * `groups` when the active team changes), this component has no concept
 * of "tenant" or "team" itself.
 *
 * PLATFORM NOTE: `groups`/`items` are plain data (label + href + optional
 * icon) — the same shape a Flutter or Tauri-native nav rail would consume;
 * this component owns only the desktop-web collapse/expand + mobile
 * slide-over chrome around that data.
 *
 * I18N: every user-visible string is a prop with an English default, and
 * nothing here imports a translator — the composed wrapper passes already
 * translated text, so the same component serves a client with no i18n layer
 * and one with a full catalogue.
 */

export interface AppSidebarNavItem {
  id: string
  label: string
  href: string
  icon?: React.ReactNode
  /** Marks the item as the current page (styling only — routing is the caller's job). */
  active?: boolean
  /**
   * Things waiting for the person (Inbox, Approvals). A pill beside the label;
   * in the rail, a dot on the icon (AppShellCollapsed). Zero or absent shows nothing.
   */
  count?: number
  /** Accessible text for the count, e.g. "3 waiting". Defaults to the number. */
  countLabel?: string
  /** Something among them is late or going wrong: the count turns red. Say it in `countLabel` too. */
  countUrgent?: boolean
}

export interface AppSidebarNavGroup {
  id: string
  /**
   * Optional group heading, hidden entirely when the sidebar is collapsed.
   * A group WITHOUT a label is never collapsible — there is no header to
   * click — so its items always render. Use that for a short trailing set
   * that must stay reachable regardless of collapse state.
   */
  label?: string
  /** Open from the start, and not folded when another group opens. The person can still close it. */
  startsOpen?: boolean
  items: AppSidebarNavItem[]
}

export interface AppSidebarProps {
  /** Branding/logo slot, rendered above the switchers/nav. */
  header?: React.ReactNode
  /**
   * Optional tenant-switcher slot (e.g. built from the shared `Switcher`
   * primitive). A multi-tenant client renders one here; a single-tenant
   * client omits it entirely — this component has no opinion on tenants.
   * If provided, keep it in sync with `collapsed` (pass this same prop's
   * value to the `Switcher`/custom control you render here) so it matches
   * the sidebar's icon-only state.
   */
  tenantSwitcher?: React.ReactNode
  /**
   * Optional team-switcher slot, independent of `tenantSwitcher` — a user
   * may have many teams and one tenant (show only this), many tenants and
   * no teams (show only that), both, or neither. Whether to render either
   * slot at all is entirely the composed caller's call; this component
   * just reserves the layout position and stacks whatever it's given.
   */
  teamSwitcher?: React.ReactNode
  groups: AppSidebarNavGroup[]
  /** User menu / theme toggle slot, rendered below the nav. */
  footer?: React.ReactNode
  /** Controlled collapsed (icon-only) state. Uncontrolled if omitted. */
  collapsed?: boolean
  /** Called when the user clicks the collapse toggle. */
  onCollapsedChange?: (collapsed: boolean) => void
  /** Controlled mobile open state. Uncontrolled if omitted. */
  mobileOpen?: boolean
  /**
   * Under 640px the host shows the phone tab bar (`PwNav`, `PhoneTabBar`)
   * instead: the drawer and its open button leave the phone layout, and More
   * lists the same groups. 640–767px keeps the drawer, 768–1023px the rail.
   */
  phoneTabBar?: boolean
  /**
   * Groups pinned at the foot, above `footer`, outside the scrolling list
   * (`PwShortSidebar`, PW.10): on a short window Settings stays put with the
   * account row while only the links between them scroll.
   */
  pinnedGroupIds?: readonly string[]
  onMobileOpenChange?: (open: boolean) => void
  /** Custom link component (e.g. Next.js <Link>) — defaults to a plain <a>. */
  linkComponent?: React.ElementType
  /**
   * Turn group headings into disclosure buttons. Groups the user has not
   * opened render their items HIDDEN rather than unmounted — see the
   * `hidden` attribute in the group body below for why that distinction is
   * load-bearing.
   */
  collapsibleGroups?: boolean
  /**
   * Controlled set of open group ids. Uncontrolled if omitted, in which
   * case exactly one group starts open: the one holding the active item
   * (falling back to the first group when nothing is active). Navigating to
   * another group's page opens that group, without closing anything the
   * user opened by hand.
   */
  expandedGroupIds?: readonly string[]
  onExpandedGroupsChange?: (expanded: readonly string[]) => void
  /** Render a filter box above the nav that narrows items by label. */
  searchable?: boolean
  /** Controlled search query. Uncontrolled if omitted. */
  searchValue?: string
  onSearchChange?: (value: string) => void
  /** Placeholder AND accessible name for the filter box. Defaults to "Search". */
  searchPlaceholder?: string
  /** Accessible name for the button that empties the filter box. */
  clearSearchLabel?: string
  /** Shown in place of the nav when a query matches no item. */
  searchNoResultsLabel?: string
  /** Accessible name for the navigation landmark. Defaults to "Main". */
  navLabel?: string
  /** Accessible name for the button that opens the mobile drawer. */
  openNavLabel?: string
  /** Accessible name for the button that closes the mobile drawer. */
  closeNavLabel?: string
  /** Text of the collapse toggle. Defaults to "Collapse". */
  collapseLabel?: string
  /**
   * Accessible names for the collapse toggle in each direction. Separate
   * from `collapseLabel`, which is the visible text beside the icon.
   */
  collapseAriaLabel?: string
  expandAriaLabel?: string
  className?: string
}

/**
 * True between 768 and 1023px, where the sidebar is the 56px rail whatever the
 * collapse toggle says (register 4.5). Below 768 it is the drawer; from 1024
 * the person's own choice applies. Exported so the composed wrapper can size
 * its own slot content (logo, switcher, footer) to the same state.
 */
export function useForcedRail(): boolean {
  const [forced, setForced] = React.useState(false)
  React.useEffect(() => {
    if (typeof window === "undefined" || typeof window.matchMedia !== "function") return
    const query = window.matchMedia("(min-width: 768px) and (max-width: 1023.98px)")
    const update = () => setForced(query.matches)
    update()
    query.addEventListener?.("change", update)
    return () => query.removeEventListener?.("change", update)
  }, [])
  return forced
}

/** Case-insensitive substring match, tolerant of surrounding whitespace. */
/**
 * True below 768px, where the sidebar is an off-canvas drawer. A closed
 * drawer is only moved off the screen, so it must also be made inert or its
 * links stay in the tab order and in a screen reader's reading order.
 */
function usePhoneDrawer(): boolean {
  const [phone, setPhone] = React.useState(false)
  React.useEffect(() => {
    if (typeof window === "undefined" || typeof window.matchMedia !== "function") return
    const query = window.matchMedia("(max-width: 767.98px)")
    const update = () => setPhone(query.matches)
    update()
    query.addEventListener?.("change", update)
    return () => query.removeEventListener?.("change", update)
  }, [])
  return phone
}

function matches(label: string, normalizedQuery: string): boolean {
  return label.toLocaleLowerCase().includes(normalizedQuery)
}

export function AppSidebar({
  header,
  tenantSwitcher,
  teamSwitcher,
  groups,
  footer,
  collapsed: collapsedProp,
  onCollapsedChange,
  mobileOpen: mobileOpenProp,
  phoneTabBar = false,
  pinnedGroupIds,
  onMobileOpenChange,
  linkComponent,
  collapsibleGroups = false,
  expandedGroupIds,
  onExpandedGroupsChange,
  searchable = false,
  searchValue,
  onSearchChange,
  searchPlaceholder = "Search",
  clearSearchLabel = "Clear search",
  searchNoResultsLabel = "No matching pages",
  navLabel = "Main",
  openNavLabel = "Open navigation",
  closeNavLabel = "Close navigation",
  collapseLabel = "Collapse",
  collapseAriaLabel = "Collapse sidebar",
  expandAriaLabel = "Expand sidebar",
  className,
}: AppSidebarProps) {
  const [collapsedState, setCollapsedState] = React.useState(false)
  const forcedRail = useForcedRail()
  const collapsed = (forcedRail && !(mobileOpenProp ?? false)) || (collapsedProp ?? collapsedState)
  const setCollapsed = (next: boolean) => {
    setCollapsedState(next)
    onCollapsedChange?.(next)
  }

  const [mobileOpenState, setMobileOpenState] = React.useState(false)
  const mobileOpen = mobileOpenProp ?? mobileOpenState
  const phoneDrawer = usePhoneDrawer()
  const setMobileOpen = (next: boolean) => {
    setMobileOpenState(next)
    onMobileOpenChange?.(next)
  }

  // The drawer is modal on a phone (a scrim covers the page), so Escape
  // closes it like every other modal layer.
  React.useEffect(() => {
    if (!mobileOpen) return
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setMobileOpen(false)
    }
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [mobileOpen])

  const [queryState, setQueryState] = React.useState("")
  const query = searchValue ?? queryState
  const setQuery = (next: string) => {
    if (searchValue === undefined) setQueryState(next)
    onSearchChange?.(next)
  }
  const normalizedQuery = query.trim().toLocaleLowerCase()
  const searching = normalizedQuery !== ""

  // The group holding the current page, which is what starts open. Falls back
  // to the first group so an unmatched route (a detail page no nav item owns)
  // still shows something rather than a stack of closed headers.
  const openByDefaultGroupId = React.useMemo(() => {
    const active = groups.find((group) => group.items.some((item) => item.active))
    return active?.id ?? groups[0]?.id ?? null
  }, [groups])

  const startsOpen = groups.filter((group) => group.startsOpen).map((group) => group.id).join("\n")
  const staysOpen = (id: string) => startsOpen.split("\n").includes(id)

  const [expandedState, setExpandedState] = React.useState<readonly string[]>([])
  const expanded = expandedGroupIds ?? expandedState

  // `groups` typically arrives empty on first render and fills in after the
  // nav fetch resolves, so the default cannot be computed in useState's
  // initializer — it has to react to the id appearing. Keyed on the id alone:
  // a group the user opened by hand survives navigation within it, and only a
  // move to a DIFFERENT group re-narrows the sidebar to that one.
  React.useEffect(() => {
    if (expandedGroupIds !== undefined) return
    if (openByDefaultGroupId === null) return
    // Only the current group stays open (section 21): moving to another group
    // folds the rest.
    setExpandedState((open) => [openByDefaultGroupId, ...open.filter((id) => id !== openByDefaultGroupId && startsOpen.split("\n").includes(id))])
  }, [openByDefaultGroupId, expandedGroupIds, startsOpen])

  // Groups that start open: once, when the menu arrives, so one the person
  // closes stays closed as they move around.
  React.useEffect(() => {
    if (expandedGroupIds !== undefined || startsOpen === "") return
    setExpandedState((open) => [...new Set([...open, ...startsOpen.split("\n")])])
  }, [expandedGroupIds, startsOpen])

  const toggleGroup = (id: string) => {
    // Opening a group folds the others; only the current group stays open.
    const next = expanded.includes(id) ? expanded.filter((groupId) => groupId !== id) : [id, ...expanded.filter(staysOpen)]
    if (expandedGroupIds === undefined) setExpandedState(next)
    onExpandedGroupsChange?.(next)
  }

  const Link = linkComponent ?? "a"

  // While a query is active the disclosure state is bypassed entirely: the
  // point of the box is to reach an item without knowing which group holds
  // it. Groups with no match drop out so the result list stays short.
  const pinned = React.useMemo(
    () => (searching ? [] : groups.filter((group) => pinnedGroupIds?.includes(group.id))),
    [groups, pinnedGroupIds, searching]
  )
  const rendered = React.useMemo(() => {
    if (!searching) {
      return groups
        .filter((group) => !pinnedGroupIds?.includes(group.id))
        .map((group) => ({ group, items: group.items }))
    }
    return groups
      .map((group) => ({
        group,
        items: group.items.filter((item) => matches(item.label, normalizedQuery)),
      }))
      .filter((entry) => entry.items.length > 0)
  }, [groups, searching, normalizedQuery, pinnedGroupIds])

  // A group is open when it cannot be closed (no header to click, or the
  // feature is off), when the icon rail hides the headers anyway, while a
  // query is bypassing disclosure, or when the user/default opened it.
  const isGroupOpen = (group: AppSidebarNavGroup): boolean =>
    !collapsibleGroups ||
    !group.label ||
    collapsed ||
    searching ||
    expanded.includes(group.id)

  const renderItem = (item: AppSidebarNavItem) => {
    const count = item.count && item.count > 0 ? item.count : 0
    const countText = item.countLabel ?? String(count)
    // In the rail (AppShellCollapsed) each link is a 40px square on one
    // centred column, named by its tooltip and, for screen readers, by the
    // label it keeps off screen.
    return (
      <RailTooltip key={item.id} label={item.label} show={collapsed}>
      <Link
        href={item.href}
        aria-current={item.active ? "page" : undefined}
        data-slot="app-sidebar-link"
        className={cn(
          "relative flex items-center gap-2.5 rounded-md px-2 py-[7px] text-sm font-medium transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring max-md:min-h-11",
          item.active
            ? // WHIT-1553: the open page's marker, only when the theme sets a highlight.
              "bg-sidebar-primary text-sidebar-primary-foreground before:absolute before:inset-y-1.5 before:start-0 before:w-0.5 before:rounded-full before:bg-(--highlight)"
            : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
          collapsed && "mx-auto size-10 shrink-0 justify-center rounded-lg p-0 max-md:min-h-10"
        )}
      >
        {item.icon && <span data-slot="nav-icon" className="shrink-0 [&_svg]:size-5" aria-hidden={collapsed || undefined}>{item.icon}</span>}
        {collapsed ? (
          <span className="sr-only">{count > 0 ? `${item.label}, ${countText}` : item.label}</span>
        ) : (
          <span className="min-w-0 flex-1 truncate">{item.label}</span>
        )}
        {count > 0 && !collapsed && (
          <span
            data-slot="app-sidebar-count"
            data-urgent={item.countUrgent || undefined}
            className={cn(
              "rounded-full px-1.5 py-px text-xs leading-4 font-semibold tabular-nums",
              item.countUrgent ? "bg-destructive text-destructive-foreground" : "bg-primary text-primary-foreground"
            )}
          >
            <span aria-hidden="true">{count}</span>
            <span className="sr-only">{countText}</span>
          </span>
        )}
        {count > 0 && collapsed && (
          <span
            data-slot="app-sidebar-count-dot"
            data-urgent={item.countUrgent || undefined}
            aria-hidden="true"
            className={cn("absolute end-1.5 top-1.5 size-2 rounded-full ring-2 ring-sidebar", item.countUrgent ? "bg-destructive" : "bg-primary")}
          />
        )}
      </Link>
      </RailTooltip>
    )
  }

  // Only the links scroll (PwShortSidebar, PW.10, WHIT-827): the logo and
  // switchers at the top and the pinned groups and footer at the bottom stay
  // put on any window height. A soft fade at either end says there is more;
  // once scrolled, a line appears under the top. The current page is scrolled
  // into view when the page opens.
  const navRef = React.useRef<HTMLElement>(null)
  const [edges, setEdges] = React.useState({ top: true, bottom: true })
  const measure = React.useCallback(() => {
    const el = navRef.current
    if (!el) return
    const top = el.scrollTop <= 1
    const bottom = el.scrollTop + el.clientHeight >= el.scrollHeight - 1
    setEdges((prev) => (prev.top === top && prev.bottom === bottom ? prev : { top, bottom }))
  }, [])
  const activeId = React.useMemo(
    () => groups.flatMap((group) => group.items).find((item) => item.active)?.id,
    [groups]
  )
  React.useEffect(() => {
    const el = navRef.current
    if (!el) return
    el.querySelector<HTMLElement>('[aria-current="page"]')?.scrollIntoView?.({ block: "nearest" })
    measure()
    if (typeof ResizeObserver === "undefined") return
    const observer = new ResizeObserver(measure)
    observer.observe(el)
    return () => observer.disconnect()
  }, [activeId, measure, expanded, collapsed])

  const nav = (
    <div className={cn("relative flex min-h-0 flex-1 flex-col", !edges.top && "border-t border-sidebar-border")}>
    <nav
      ref={navRef}
      onScroll={measure}
      data-slot="app-sidebar-nav"
      aria-label={navLabel}
      className={cn(
        "min-h-0 flex-1 space-y-3 overflow-x-hidden overflow-y-auto overscroll-contain px-3 py-3 [scrollbar-width:thin]",
        // A link brought into view clears the 24px fades, not only the edge.
        "scroll-py-8",
        // The rail is 56px: a native scrollbar would take a third of it and
        // push the icons off-centre. It still scrolls by wheel, touch and
        // keyboard (focus moves the link into view), and the fades at either
        // end say there is more.
        collapsed && "space-y-2 px-2 py-2 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      )}
    >
      {rendered.map(({ group, items }, index) => {
        const open = isGroupOpen(group)
        const showHeading = Boolean(group.label) && !collapsed
        const isDisclosure = showHeading && collapsibleGroups && !searching
        const bodyId = `app-sidebar-group-${group.id}`

        return (
          <div
            key={group.id}
            data-slot="app-sidebar-group"
            className={cn("grid gap-px", collapsed && "justify-items-center gap-1", collapsed && index > 0 && "border-t border-sidebar-border pt-2")}
          >
            {showHeading && isDisclosure && (
              <button
                type="button"
                data-slot="app-sidebar-group-toggle"
                data-group-id={group.id}
                aria-expanded={open}
                aria-controls={bodyId}
                onClick={() => toggleGroup(group.id)}
                className="flex min-h-8 w-full items-center gap-1 rounded-md px-2 py-1 max-md:min-h-11 text-xs font-medium text-muted-foreground outline-none hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 focus-visible:ring-ring"
              >
                {open ? (
                  <IconChevronDown className="size-3 shrink-0" />
                ) : (
                  <IconChevronRight className="size-3 shrink-0 rtl:rotate-180" />
                )}
                <span className="truncate">{group.label}</span>
              </button>
            )}
            {showHeading && !isDisclosure && (
              <div className="px-2 py-1 text-xs font-medium text-muted-foreground">
                {group.label}
              </div>
            )}
            {/*
              A closed group's items are HIDDEN, not unmounted.

              `hidden` is the correct disclosure semantic — collapsed content
              must leave the accessibility tree, or a screen reader announces
              links the sighted user cannot see. It follows that a role/name
              query cannot find an item in a closed group, in Playwright as
              much as in Testing Library.

              Keeping them mounted is still deliberate: a DOM/CSS query can
              tell "this group is closed" (present, hidden) from "RBAC removed
              this link for this role" (absent). Unmounting would collapse
              both into "absent", and any suite asserting absence as proof of
              permission filtering would keep passing after that filtering
              broke. Either query by CSS or open the group first.
            */}
            <div id={bodyId} hidden={!open} className={cn("grid gap-px", collapsed && "justify-items-center gap-1")}>
              {items.map(renderItem)}
            </div>
          </div>
        )
      })}
      {searching && rendered.length === 0 && (
        <p data-slot="app-sidebar-no-results" className="px-2 py-1 text-xs/relaxed text-muted-foreground">
          {searchNoResultsLabel}
        </p>
      )}
    </nav>
      {!edges.top && (
        <div aria-hidden="true" data-slot="app-sidebar-fade-top" className="pointer-events-none absolute inset-x-0 top-0 h-6 bg-gradient-to-b from-sidebar to-transparent" />
      )}
      {!edges.bottom && (
        <div aria-hidden="true" data-slot="app-sidebar-fade-bottom" className="pointer-events-none absolute inset-x-0 bottom-0 h-6 bg-gradient-to-t from-sidebar to-transparent" />
      )}
    </div>
  )

  const pinnedSection = pinned.length > 0 && (
    <div data-slot="app-sidebar-pinned" className={cn("grid shrink-0 gap-px border-t border-sidebar-border px-3 py-2", collapsed && "justify-items-center gap-1 px-2")}>
      {pinned.flatMap((group) => group.items).map(renderItem)}
    </div>
  )

  // Hidden in the icon rail: a 4rem-wide column has nowhere to put a text
  // field, and the collapse toggle is right there to widen it again.
  const search = searchable && !collapsed && (
    <div className="shrink-0 px-2.5 pt-2.5">
      <div className="relative flex items-center">
        <IconSearch className="pointer-events-none absolute start-2 size-3.5 text-muted-foreground" />
        <input
          type="search"
          data-slot="app-sidebar-search"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === "Escape") setQuery("")
          }}
          placeholder={searchPlaceholder}
          aria-label={searchPlaceholder}
          className="h-8 w-full rounded-md border border-sidebar-border bg-background/50 ps-7 pe-7 max-md:h-11 max-md:text-sm text-xs/relaxed text-sidebar-foreground outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30 [&::-webkit-search-cancel-button]:hidden"
        />
        {query !== "" && (
          <button
            type="button"
            aria-label={clearSearchLabel}
            onClick={() => setQuery("")}
            className="absolute end-1 flex size-6 items-center justify-center rounded-md text-sidebar-foreground/70 outline-none hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-ring/30"
          >
            <IconX className="size-3.5" />
          </button>
        )}
      </div>
    </div>
  )

  return (
    <>
      {/* Mobile trigger — shown only below the md breakpoint; the sidebar
          itself is fixed off-canvas until toggled open. */}
      <button
        type="button"
        aria-label={openNavLabel}
        onClick={() => setMobileOpen(true)}
        className={cn(
          "fixed start-3 top-[calc(0.75rem+env(safe-area-inset-top))] z-40 flex size-11 items-center justify-center rounded-control-lg border border-border bg-card outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30 md:hidden",
          phoneTabBar && "max-sm:hidden"
        )}
      >
        <IconMenu2 className="size-5" />
      </button>

      {mobileOpen && (
        <div
          aria-hidden="true"
          onClick={() => setMobileOpen(false)}
          className="fixed inset-0 z-40 bg-overlay md:hidden"
        />
      )}

      <aside
        data-slot="app-sidebar"
        data-collapsed={collapsed || undefined}
        inert={phoneDrawer && !mobileOpen ? true : undefined}
        className={cn(
          "fixed inset-y-0 start-0 z-50 flex h-dvh overflow-hidden w-[min(85vw,20rem)] -translate-x-full flex-col border-e border-sidebar-border bg-sidebar pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] text-sidebar-foreground transition-all duration-200 rtl:translate-x-full md:w-60 md:pt-0 md:pb-0",
          mobileOpen && "translate-x-0 rtl:translate-x-0",
          "md:sticky md:top-0 md:z-auto md:h-auto md:self-stretch md:shrink-0 md:translate-x-0 rtl:md:translate-x-0",
          collapsed && "md:w-14",
          phoneTabBar && "max-sm:hidden",
          className
        )}
      >
        <button
          type="button"
          aria-label={closeNavLabel}
          onClick={() => setMobileOpen(false)}
          className="absolute end-2 top-[calc(0.5rem+env(safe-area-inset-top))] z-20 flex size-11 items-center justify-center rounded-control-lg text-sidebar-foreground/70 outline-none hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-ring/30 md:hidden"
        >
          <IconX className="size-5" />
        </button>

        {(header || tenantSwitcher || teamSwitcher) && (
          <div className={cn("flex shrink-0 flex-col gap-3 px-3 pt-4 pe-14 md:pe-3", collapsed && "items-center md:px-2 md:pe-2 md:pt-3 md:pb-2")}>
            {header && <div className={cn("px-1.5 pt-0.5 pb-1.5", collapsed && "flex w-10 justify-center px-0 pb-0")}>{header}</div>}
            {(tenantSwitcher || teamSwitcher) && (
              <div className="flex flex-col gap-1.5">
                {tenantSwitcher}
                {teamSwitcher}
              </div>
            )}
          </div>
        )}

        {search}

        {nav}

        {pinnedSection}

        <button
          type="button"
          aria-label={collapsed ? expandAriaLabel : collapseAriaLabel}
          data-slot="app-sidebar-collapse"
          onClick={() => setCollapsed(!collapsed)}
          className={cn(
            "hidden min-h-10 shrink-0 items-center justify-center gap-1.5 border-t border-sidebar-border px-3 py-2 text-xs text-muted-foreground outline-none hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-ring",
            !forcedRail && "md:flex"
          )}
        >
          {collapsed ? (
            <IconChevronRight className="size-3.5 rtl:rotate-180" />
          ) : (
            <>
              <IconChevronLeft className="size-3.5 rtl:rotate-180" />
              <span>{collapseLabel}</span>
            </>
          )}
        </button>

        {footer && (
          <div
            data-slot="app-sidebar-footer"
            className={cn("shrink-0 border-t border-sidebar-border px-3 py-3", collapsed && "flex justify-center px-2 py-2")}
          >
            {footer}
          </div>
        )}
      </aside>
    </>
  )
}
