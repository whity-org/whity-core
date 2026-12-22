"use client"

import * as React from "react"
import { IconCheck, IconPlus, IconSearch, IconSelector, IconSettings } from "@tabler/icons-react"

import { Popover, PopoverContent, PopoverTrigger } from "./popover"
import { RoleSummary, type RoleSummaryLabels } from "./role-summary"
import { TenantLogo } from "./tenant-logo"
import { RailTooltip } from "./tooltip"
import { cn } from "./utils"

/**
 * The workspace switcher at the top of the sidebar (docs/design/components/
 * TenantSwitcher): the current workspace's logo and name, opening a list of
 * every workspace the person belongs to with their role there. A search box
 * appears above more than four; "Create workspace" sits at the foot when the
 * caller passes `onCreate`, and "Manage workspaces" last with `onManage`. The current one is on the tint and ticked (7.3).
 *
 * Presentational: switching (and reloading in the new tenant's brand) is the
 * caller's job. Every visible string is a prop with an English default.
 */

export interface TenantSwitcherWorkspace {
  id: string
  name: string
  /** The person's role in this workspace, shown under its name. */
  role?: string
  /**
   * Every role held here, the primary first. Takes the place of `role` and
   * shows as one line: the first role and "+N more" (WHIT-1175).
   */
  roles?: string[]
  /** Words before the roles on that line, such as "Owner". */
  roleBefore?: string
  logoUrl?: string | null
  /** The workspace's @handle, without the @, on the line under its name. */
  handle?: string | null
}

export interface TenantSwitcherLabels {
  /** Accessible name of the trigger; `{name}` is the current workspace. */
  trigger?: string
  find?: string
  noResults?: string
  create?: string
  manage?: string
  /** The "+N more" and list labels of each row's roles. */
  roles?: RoleSummaryLabels
}

export interface TenantSwitcherProps {
  workspaces: TenantSwitcherWorkspace[]
  currentId?: string
  onChange: (id: string) => void
  onCreate?: () => void
  /** Opens the page of all the person's workspaces; without it the item is absent. */
  onManage?: () => void
  /** The 56px rail: the logo alone, with the name as its label. */
  collapsed?: boolean
  disabled?: boolean
  labels?: TenantSwitcherLabels
  className?: string
}

const SEARCH_FROM = 5

const FOOT_ITEM =
  "flex w-full items-center gap-2 rounded-md px-2 py-2 text-start text-sm text-foreground outline-none hover:bg-muted focus-visible:bg-muted"

function TenantSwitcher({
  workspaces,
  currentId,
  onChange,
  onCreate,
  onManage,
  collapsed = false,
  disabled = false,
  labels = {},
  className,
}: TenantSwitcherProps) {
  const [open, setOpen] = React.useState(false)
  const [query, setQuery] = React.useState("")
  const current = workspaces.find((workspace) => workspace.id === currentId) ?? workspaces[0]
  const name = current?.name ?? ""
  const triggerLabel = (labels.trigger ?? "Switch workspace, current: {name}").replace("{name}", name)

  const normalized = query.trim().toLocaleLowerCase()
  const shown = normalized === ""
    ? workspaces
    : workspaces.filter((workspace) => workspace.name.toLocaleLowerCase().includes(normalized))

  const choose = (id: string) => {
    setOpen(false)
    setQuery("")
    if (id !== current?.id) onChange(id)
  }

  return (
    <Popover open={open} onOpenChange={(next) => { setOpen(next); if (!next) setQuery("") }}>
      {/* In the rail the chip is a 40px square on the icons' column, its
          logo the same 24px as an icon's box, named by a tooltip. */}
      <RailTooltip label={name} show={collapsed}>
      <PopoverTrigger asChild>
        <button
          type="button"
          data-slot="tenant-switcher"
          disabled={disabled}
          aria-label={triggerLabel}
          className={cn(
            "flex min-h-10 w-full items-center gap-2 rounded-control-lg border border-border bg-card px-2 py-1.5 text-start text-foreground outline-none transition-colors hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50",
            collapsed && "size-10 shrink-0 justify-center rounded-lg p-0",
            className
          )}
        >
          <TenantLogo name={name} src={current?.logoUrl} size={collapsed ? 24 : 22} showName={!collapsed} className={collapsed ? undefined : "flex-1"} />
          {!collapsed && <IconSelector aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />}
        </button>
      </PopoverTrigger>
      </RailTooltip>
      <PopoverContent
        align="start"
        side={collapsed ? (typeof document !== "undefined" && document.documentElement.dir === "rtl" ? "left" : "right") : "bottom"}
        className="w-72 gap-0 p-1"
      >
        {workspaces.length >= SEARCH_FROM && (
          <div className="-mx-1 -mt-1 mb-1 flex items-center gap-1.5 border-b border-divider px-3 py-1.5 text-muted-foreground">
            <IconSearch aria-hidden="true" className="size-4 shrink-0" />
            <input
              type="search"
              autoFocus
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder={labels.find ?? "Find a workspace"}
              aria-label={labels.find ?? "Find a workspace"}
              className="h-7 min-w-0 flex-1 border-0 bg-transparent text-sm text-foreground outline-none placeholder:text-muted-foreground [&::-webkit-search-cancel-button]:hidden"
            />
          </div>
        )}
        <ul role="listbox" aria-label={labels.find ?? "Find a workspace"} className="grid grid-cols-1 gap-px">
          {shown.map((workspace) => {
            const selected = workspace.id === current?.id
            return (
              <li key={workspace.id} role="option" aria-selected={selected} className="min-w-0">
                <button
                  type="button"
                  onClick={() => choose(workspace.id)}
                  className={cn(
                    "flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start outline-none hover:bg-muted focus-visible:bg-muted",
                    selected && "bg-primary-tint text-primary-tint-foreground hover:bg-primary-tint focus-visible:bg-primary-tint"
                  )}
                >
                  <TenantLogo name={workspace.name} src={workspace.logoUrl} size={24} showName={false} />
                  <span className="min-w-0 flex-1">
                    <span className={cn("block truncate text-sm", selected ? "text-primary-tint-foreground" : "text-foreground")}>
                      {workspace.name}
                    </span>
                    {workspace.handle && (
                      <bdi dir="ltr" className="block truncate text-xs text-muted-foreground rtl:text-end">
                        @{workspace.handle}
                      </bdi>
                    )}
                    {workspace.roles && workspace.roles.length > 0 ? (
                      <RoleSummary
                        roles={workspace.roles}
                        before={workspace.roleBefore}
                        labels={labels.roles}
                        className="text-xs text-muted-foreground"
                      />
                    ) : (
                      (workspace.roleBefore || workspace.role) && (
                        <span className="block truncate text-xs text-muted-foreground">
                          {[workspace.roleBefore, workspace.role].filter(Boolean).join(" · ")}
                        </span>
                      )
                    )}
                  </span>
                  {selected && <IconCheck aria-hidden="true" className="size-4 shrink-0" />}
                </button>
              </li>
            )
          })}
        </ul>
        {shown.length === 0 && (
          <p className="px-2 py-2 text-sm text-muted-foreground">{labels.noResults ?? "No workspace matches"}</p>
        )}
        {(onCreate || onManage) && (
          <div className="-mx-1 mt-1 border-t border-divider px-1 pt-1">
            {onCreate && (
              <button type="button" onClick={() => { setOpen(false); onCreate() }} className={FOOT_ITEM}>
                <IconPlus aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                {labels.create ?? "Create workspace"}
              </button>
            )}
            {onManage && (
              <button type="button" onClick={() => { setOpen(false); onManage() }} className={FOOT_ITEM}>
                <IconSettings aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
                {labels.manage ?? "Manage workspaces"}
              </button>
            )}
          </div>
        )}
      </PopoverContent>
    </Popover>
  )
}

export { TenantSwitcher }
