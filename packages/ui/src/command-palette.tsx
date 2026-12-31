"use client"

import * as React from "react"

import { Icon } from "./icon"
import { cn } from "./utils"

/**
 * A searchable, keyboard-driven command list — the `/` or Ctrl-K surface.
 *
 * BUILT FROM PRIMITIVES RATHER THAN `cmdk`. The platform's stated selling
 * point is a lean, near-zero-dependency stack (ADR 0003), and what a palette
 * actually needs — filter a list, move a cursor, run a callback — is less code
 * than the wiring a dependency would take. Nothing here is novel; the value is
 * in not owing anyone an upgrade for it.
 *
 * PRESENTATIONAL AND CONTROLLED. It holds the query and the cursor, because
 * those die with the dialog; it holds no notion of what a command IS. The
 * caller supplies items and decides what running one means, which is what lets
 * the document designer feed it a flattened menu registry while another screen
 * feeds it something else entirely.
 *
 * COPY ARRIVES AS PROPS, with English defaults, for the reason every component
 * in this package does: `@whity/ui` is published standalone and may not
 * depend on the i18n feature (#758). Translating is the consumer's job.
 */

export interface CommandPaletteItem {
  id: string
  label: string
  /** Heading this item sits under. Items are shown in the order given, grouped by first appearance. */
  group?: string
  /** Rendered right-aligned, e.g. "Ctrl+S". Never used for matching. */
  shortcut?: string
  icon?: React.ReactNode
  /**
   * Extra words that should MATCH but need not be shown — a block's scope, an
   * element's other name ("picture" finding "image").
   */
  keywords?: string
  /**
   * Shown greyed and skipped by the cursor, never hidden.
   *
   * A command absent from the list reads as "this editor cannot do that"; a
   * command present and greyed reads as "not right now", which is the true
   * statement and the one that stops somebody hunting through menus for
   * something that was never going to be available.
   */
  disabled?: boolean
  /**
   * Secondary words after the label, never matched against ("$301.60 ·
   * overdue"): what tells two records with similar names apart.
   */
  hint?: string
  /** A record that search found, on lines of its own; `label` still names it. */
  record?: {
    /** What it is, above its name: "Best match · Invoices". */
    kind: string
    title: React.ReactNode
    line?: React.ReactNode
    /** Why it was found, when that isn't plain to see. */
    why?: string
  }
  /**
   * Shown whatever the query, and not filtered by it: the "Ask an agent" row,
   * which takes the words as they are (register 2.1c).
   */
  always?: boolean
  /** An agent row: dashed, because nothing has happened until a person approves. */
  agent?: boolean
  /**
   * Keep the palette open after `onSelect`: picking a command that still needs
   * its details (`/go` then a screen) only changes the query.
   */
  keepOpen?: boolean
  /**
   * What Tab does on this row: complete it into the query (`/ne` becomes
   * `/new `). Without it, Tab leaves the palette's own keys alone.
   */
  onComplete?: () => void
  onSelect: () => void
}

export interface CommandPaletteProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  items: CommandPaletteItem[]
  placeholder?: string
  emptyLabel?: string
  /** Said above the results, when they aren't all there is. An empty list says it as its `emptyLabel`. */
  note?: string
  /** Said when the words found nothing and only the agent row is left. */
  noneLabel?: string
  /** Buttons that narrow the results down, beside the field. */
  narrow?: React.ReactNode
  /** Accessible name for the dialog. */
  label?: string
  /**
   * Called as the query changes, so the caller can fetch results (records
   * from search) and pass them back in `items`. Items the caller supplies
   * this way are still filtered here, so return what the server matched.
   */
  onQueryChange?: (query: string) => void
  /** The keys row at the foot. Omit to hide it. */
  footer?: { move: string; open: string; close: string; complete?: string }
  /**
   * The query, when the caller owns it (commands rewrite it: Tab completes
   * `/ne` into `/new `). Omit to let the palette keep its own. A controlled
   * caller resets it on open itself.
   */
  query?: string
  /**
   * False when the caller has already chosen what matches (command mode
   * parses the query itself, so a substring test here would hide `/new
   * document` behind the words after it).
   */
  filter?: boolean
  /** A chip before the input naming the mode, e.g. "Commands". */
  mode?: string
  /**
   * Read out after the list changes ("6 results"), so a screen-reader user
   * hears that typing did something. Omit for silence.
   */
  countLabel?: (count: number) => string
  /**
   * Type a slash for the person when they press the slash KEY on an empty
   * box, whatever their layout: on the Arabic layout that key types "ظ", and
   * `/` is how commands start.
   */
  slashKey?: boolean
  /**
   * The phone's shape (54-phone-search): the field sits on top of the keyboard
   * and the results stand above it, the best one nearest to the field. A swipe
   * down closes it. `closeLabel` names the button beside the field.
   */
  phone?: boolean
  closeLabel?: string
  /** Beside the field: where to search. */
  scope?: React.ReactNode
  /** Names a "/" button at the end of the phone's field; that key is hard to reach on its keyboard. */
  slashLabel?: string
  /** The field that opened it, so on a computer it opens in that field's place. Omit to centre it. */
  anchor?: { top: number; left: number; width: number } | null
}

/** How far a finger goes down before it closes the phone's search. */
const SWIPE_CLOSE = 60

interface FreeScreen {
  top: number
  height: number
  keyboard: boolean
}

/**
 * The part of the screen a phone's keyboard leaves free. Android makes the page
 * smaller, so this is the whole page; an iPhone lays its keyboard over the page
 * and may push the page up behind it, and only the visual viewport knows.
 */
export function useFreeScreen(active: boolean): FreeScreen | null {
  const [free, setFree] = React.useState<FreeScreen | null>(null)
  React.useLayoutEffect(() => {
    const vv = typeof window === "undefined" ? undefined : window.visualViewport
    if (!active || !vv) {
      setFree(null)
      return undefined
    }
    const read = () => {
      // Zoomed in, the visual viewport is what somebody is looking at, not what a keyboard leaves.
      if (vv.scale > 1.01) return
      setFree({ top: vv.offsetTop, height: vv.height, keyboard: window.innerHeight - vv.height > 80 })
    }
    read()
    vv.addEventListener("resize", read)
    vv.addEventListener("scroll", read)
    return () => {
      vv.removeEventListener("resize", read)
      vv.removeEventListener("scroll", read)
    }
  }, [active])
  return free
}

/** Case-insensitive subsequence-free substring match over label + keywords. */
function matches(item: CommandPaletteItem, query: string): boolean {
  if (query === "" || item.always === true) return true
  const q = query.toLowerCase()
  return (
    item.label.toLowerCase().includes(q) ||
    (item.group?.toLowerCase().includes(q) ?? false) ||
    (item.keywords?.toLowerCase().includes(q) ?? false)
  )
}

export function CommandPalette({
  open,
  onOpenChange,
  items,
  placeholder = "Type a command…",
  emptyLabel = "No matching command",
  note,
  noneLabel,
  narrow,
  label = "Command palette",
  onQueryChange,
  footer,
  query: controlledQuery,
  filter = true,
  mode,
  countLabel,
  slashKey = false,
  phone = false,
  closeLabel = "Close",
  scope,
  slashLabel,
  anchor,
}: CommandPaletteProps) {
  const free = useFreeScreen(open && phone)
  const swipe = React.useRef<{ x: number; y: number } | null>(null)
  const [ownQuery, setOwnQuery] = React.useState("")
  const query = controlledQuery ?? ownQuery
  const setQuery = (next: string) => {
    if (controlledQuery === undefined) setOwnQuery(next)
    onQueryChange?.(next)
  }
  const [cursor, setCursor] = React.useState(0)
  const inputRef = React.useRef<HTMLInputElement>(null)
  const listRef = React.useRef<HTMLDivElement>(null)

  const shown = React.useMemo(
    () => (filter ? items.filter((i) => matches(i, query)) : items),
    [items, query, filter]
  )

  // The indices the cursor may land on. A disabled item is displayed but never
  // selected, so navigation skips it rather than stopping on something Enter
  // would silently ignore.
  const selectable = React.useMemo(
    () => shown.map((item, index) => (item.disabled === true ? -1 : index)).filter((i) => i >= 0),
    [shown]
  )

  // Reset on open, and whenever the query changes the previous cursor is
  // meaningless — it pointed into a different list.
  React.useEffect(() => {
    if (open) {
      setOwnQuery("")
      setCursor(0)
      // Focus after paint; the input does not exist until this renders.
      const id = requestAnimationFrame(() => inputRef.current?.focus())
      return () => cancelAnimationFrame(id)
    }
    return undefined
  }, [open])

  // An iPhone opens its keyboard only for a field focused inside the tap itself,
  // so on a phone this doesn't wait for a frame. The button that opened search
  // has the focus again afterwards; a text field doesn't, or its keyboard would open.
  React.useLayoutEffect(() => {
    if (!open || !phone) return undefined
    const opener = document.activeElement
    inputRef.current?.focus({ preventScroll: true })
    return () => {
      if (opener instanceof HTMLButtonElement && opener.isConnected) opener.focus({ preventScroll: true })
    }
  }, [open, phone])

  React.useEffect(() => {
    setCursor(selectable[0] ?? 0)
  }, [query, selectable])

  // Escape at the DOCUMENT level, not only on the dialog.
  //
  // Focus arrives a frame late (the input does not exist until this renders),
  // so an Escape pressed in that gap would reach whatever had focus before —
  // in the document designer, a window handler that deselects the canvas — and
  // the palette would stay open having eaten the keystroke. Rare, and exactly
  // the kind of race that shows up as a flaky test rather than a bug report.
  React.useEffect(() => {
    if (!open) return undefined;
    const onEscape = (e: KeyboardEvent) => {
      if (e.key !== 'Escape') return
      e.preventDefault()
      e.stopPropagation()
      onOpenChange(false)
    }
    // Capture phase: ahead of any window listener the host already has.
    document.addEventListener('keydown', onEscape, true)
    return () => document.removeEventListener('keydown', onEscape, true)
  }, [open, onOpenChange])

  // Keep the highlighted row in view when arrowing past the fold.
  React.useEffect(() => {
    if (!open) return
    const el = listRef.current?.querySelector<HTMLElement>(`[data-index="${cursor}"]`)
    el?.scrollIntoView({ block: "nearest" })
  }, [cursor, open])

  if (!open) return null

  const step = (delta: number) => {
    if (selectable.length === 0) return
    const at = selectable.indexOf(cursor)
    const next = at === -1 ? 0 : (at + delta + selectable.length) % selectable.length
    setCursor(selectable[next])
  }

  const run = (item: CommandPaletteItem | undefined) => {
    if (!item || item.disabled === true) return
    // Close FIRST. A command that opens a dialog of its own would otherwise
    // find this one still mounted and fighting it for focus.
    if (item.keepOpen !== true) onOpenChange(false)
    item.onSelect()
    if (item.keepOpen === true) inputRef.current?.focus()
  }

  const onKeyDown = (e: React.KeyboardEvent) => {
    // The phone's list grows upwards, so up is the next one.
    if (e.key === "ArrowDown") {
      e.preventDefault()
      step(phone ? -1 : 1)
      return
    }
    if (e.key === "ArrowUp") {
      e.preventDefault()
      step(phone ? 1 : -1)
      return
    }
    if (e.key === "Enter") {
      // On a button beside the field, Enter presses that button.
      if (e.target instanceof HTMLButtonElement) return
      e.preventDefault()
      run(shown[cursor])
      return
    }
    if (e.key === "Tab" && !e.shiftKey) {
      const item = shown[cursor]
      if (item?.onComplete !== undefined && item.disabled !== true) {
        e.preventDefault()
        item.onComplete()
        inputRef.current?.focus()
      }
      return
    }
    if (e.key === "Home" || e.key === "End") {
      if (selectable.length === 0 || query !== "") return
      e.preventDefault()
      setCursor(e.key === "Home" ? selectable[0] : selectable[selectable.length - 1])
      return
    }
    if (
      slashKey &&
      query === "" &&
      e.code === "Slash" &&
      e.key !== "/" &&
      !e.ctrlKey &&
      !e.metaKey &&
      !e.altKey
    ) {
      e.preventDefault()
      setQuery("/")
      return
    }
    if (e.key === "Escape") {
      e.preventDefault()
      onOpenChange(false)
    }
    // Everything else falls through to the input, including "/" — a palette
    // you cannot type a slash into would be unable to search for anything
    // named with one.
  }

  const field = (
    <>
      {mode !== undefined && (
        <span
          className="shrink-0 rounded-md bg-primary-tint px-2 py-0.5 text-xs font-medium text-primary-tint-foreground"
          data-testid="command-palette-mode"
        >
          {mode}
        </span>
      )}
      <input
        ref={inputRef}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        placeholder={placeholder}
        aria-label={label}
        role="combobox"
        aria-expanded
        aria-controls="command-palette-list"
        aria-activedescendant={shown[cursor] ? `command-item-${shown[cursor].id}` : undefined}
        enterKeyHint={phone ? "go" : undefined}
        autoComplete={phone ? "off" : undefined}
        className={cn("min-w-0 flex-1 bg-transparent text-base outline-none placeholder:text-muted-foreground", phone ? "h-full" : "py-3.5")}
        data-testid="command-palette-input"
      />
    </>
  )

  const count = countLabel !== undefined && (
    <span className="sr-only" aria-live="polite" data-testid="command-palette-count">
      {countLabel(selectable.length)}
    </span>
  )

  const said = shown.every((item) => item.agent === true) ? (noneLabel ?? note) : note
  const remark = said !== undefined && shown.length > 0 && (
    <p role="status" className="shrink-0 px-4 pt-2 text-sm text-muted-foreground" data-testid="command-palette-note">
      {said}
    </p>
  )
  const narrowing = narrow != null && <div className="shrink-0 px-3 pt-2">{narrow}</div>

  const list = (
    <div
      ref={listRef}
      id="command-palette-list"
      role="listbox"
      aria-label={label}
      // Reversed, the list starts at its bottom end, beside the field, and is still read from the best result on.
      className={cn("overflow-y-auto p-1", phone ? "flex min-h-0 flex-col-reverse overscroll-contain px-2" : shown.some((item) => item.record) ? "max-h-[min(30rem,60vh)]" : "max-h-80")}
    >
      {shown.length === 0 && (
        <p className="px-3 py-6 text-center text-sm text-muted-foreground" data-testid="command-palette-empty">
          {emptyLabel}
        </p>
      )}

      {shown.map((item, index) => {
        // A group's name stands above it: before its first row, or in the phone's reversed list after its last.
        const beside = shown[phone ? index + 1 : index - 1]
        const header = item.group !== undefined && item.group !== beside?.group && (
          <div className={cn("px-3 pt-3 pb-1 font-medium text-muted-foreground", phone ? "text-sm" : "text-[0.8125rem]")}>{item.group}</div>
        )

        return (
          <React.Fragment key={item.id}>
            {!phone && header}
            <div
              id={`command-item-${item.id}`}
              role="option"
              aria-selected={index === cursor}
              aria-disabled={item.disabled === true}
              data-index={index}
              data-testid={`command-item-${item.id}`}
              onMouseEnter={() => item.disabled !== true && setCursor(index)}
              onClick={() => run(item)}
              className={cn(
                "flex cursor-pointer items-center rounded-md px-3 py-2",
                phone ? "min-h-12 shrink-0 gap-3 text-base" : "gap-2 text-sm",
                // The selected row is the tint with text in the main colour (7.3).
                index === cursor && item.disabled !== true && "bg-primary-tint text-primary-tint-foreground",
                item.agent === true && "border border-dashed border-input",
                item.disabled === true && "cursor-not-allowed opacity-45"
              )}
            >
              {item.icon !== undefined && <span className="shrink-0 text-muted-foreground">{item.icon}</span>}
              {item.record ? (
                <span className="grid min-w-0 flex-1 gap-0.5 text-start text-foreground">
                  <span className="truncate text-sm text-muted-foreground">{item.record.kind}</span>
                  {/* On the side of the page's language, whatever language the name starts in. */}
                  <span className="line-clamp-2 font-semibold break-words"><bdi>{item.record.title}</bdi></span>
                  {item.record.line !== undefined && <span className="line-clamp-2 text-sm break-words"><bdi>{item.record.line}</bdi></span>}
                  {item.record.why !== undefined && <span className="text-sm text-primary">{item.record.why}</span>}
                </span>
              ) : (
              <span className="min-w-0 flex-1 truncate">
                {/* A command is written with its slash first in Arabic too. */}
                {typeof item.label === "string" && item.label.startsWith("/") ? <bdi dir="ltr">{item.label}</bdi> : item.label}
                {item.hint !== undefined && (
                  <span className={cn("text-muted-foreground", phone ? "block truncate text-sm" : "ms-2 text-[0.8125rem]")}>{item.hint}</span>
                )}
              </span>
              )}
              {item.shortcut !== undefined && (
                <span className="shrink-0 text-xs text-muted-foreground">{item.shortcut}</span>
              )}
            </div>
            {phone && header}
          </React.Fragment>
        )
      })}
    </div>
  )

  if (phone) {
    const close = () => onOpenChange(false)
    return (
      <div className="fixed inset-0 z-50 bg-overlay" onClick={close} data-testid="command-palette-backdrop">
        <div
          className="absolute inset-x-0 flex flex-col justify-end pt-[calc(env(safe-area-inset-top)+0.5rem)]"
          style={free ? { top: free.top, height: free.height } : { top: 0, bottom: 0 }}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-label={label}
            data-slot="command-palette"
            data-phone=""
            className={cn(
              "flex min-h-0 flex-col-reverse rounded-t-2xl border-t border-border bg-popover ps-[env(safe-area-inset-left)] pe-[env(safe-area-inset-right)] text-popover-foreground shadow-float",
              // Over a keyboard there is no home gesture area to stay clear of.
              !free?.keyboard && "pb-[env(safe-area-inset-bottom)]"
            )}
            onClick={(e) => e.stopPropagation()}
            onKeyDown={onKeyDown}
            onTouchStart={(e) => {
              const rows = listRef.current
              // With more results further up, a finger going down brings them, and doesn't close.
              const more =
                rows !== null &&
                rows.contains(e.target as Node) &&
                rows.scrollHeight - rows.clientHeight - Math.abs(rows.scrollTop) > 1
              swipe.current = more || e.touches.length > 1 ? null : { x: e.touches[0].clientX, y: e.touches[0].clientY }
            }}
            onTouchEnd={(e) => {
              const from = swipe.current
              const to = e.changedTouches[0]
              swipe.current = null
              if (from && to.clientY - from.y > SWIPE_CLOSE && to.clientY - from.y > 2 * Math.abs(to.clientX - from.x)) close()
            }}
            data-testid="command-palette"
          >
            <div className="flex shrink-0 items-center gap-2 px-3 py-1.5">
              <div className="flex h-11 min-w-0 flex-1 items-center gap-2 rounded-control border border-ring bg-card px-3 ring-2 ring-ring/30">
                <Icon name="search" size={20} className="shrink-0 text-muted-foreground" />
                {field}
                {slashLabel !== undefined && mode === undefined && (
                  <button
                    type="button"
                    aria-label={slashLabel}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => {
                      setQuery("/")
                      inputRef.current?.focus()
                    }}
                    className="-me-3 grid size-11 shrink-0 place-items-center rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  >
                    <kbd className="grid size-7 place-items-center rounded-md border border-input bg-muted font-mono text-base text-foreground">/</kbd>
                  </button>
                )}
              </div>
              <button
                type="button"
                onClick={close}
                aria-label={closeLabel}
                className="grid size-11 shrink-0 place-items-center rounded-control text-muted-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring"
              >
                <Icon name="close" size={24} />
              </button>
            </div>
            {scope !== undefined && <div className="shrink-0 px-3 pt-1.5">{scope}</div>}
            {narrowing}
            {count}
            {remark}
            {list}
            <div aria-hidden className="mx-auto my-2 h-1 w-10 shrink-0 rounded-full bg-border" />
          </div>
        </div>
      </div>
    )
  }

  return (
    <div
      className={cn("fixed inset-0 z-50 bg-foreground/30", !anchor && "flex items-start justify-center px-4 pt-[12vh]")}
      // A backdrop click closes, matching every other dismissible surface. The
      // dialog itself stops propagation below.
      onMouseDown={() => onOpenChange(false)}
      data-testid="command-palette-backdrop"
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-label={label}
        data-slot="command-palette"
        className={cn("overflow-hidden border border-border bg-popover text-popover-foreground shadow-float", anchor ? "absolute rounded-xl" : "w-full max-w-xl rounded-2xl")}
        style={anchor ?? undefined}
        onMouseDown={(e) => e.stopPropagation()}
        onKeyDown={onKeyDown}
        data-testid="command-palette"
      >
        <div className="flex items-center gap-2 border-b border-border px-4">{field}</div>
        {scope !== undefined && <div className="px-3 pt-2">{scope}</div>}
        {narrowing}
        {count}
        {remark}
        {list}
        {footer !== undefined && (
          <div className="flex gap-4 border-t border-border px-4 py-2 text-[0.8125rem] text-muted-foreground">
            <span><kbd className="me-1 rounded border border-border px-1 font-mono text-xs">↑↓</kbd>{footer.move}</span>
            <span><kbd className="me-1 rounded border border-border px-1 font-mono text-xs">Enter</kbd>{footer.open}</span>
            {footer.complete !== undefined && (
              <span><kbd className="me-1 rounded border border-border px-1 font-mono text-xs">Tab</kbd>{footer.complete}</span>
            )}
            <span><kbd className="me-1 rounded border border-border px-1 font-mono text-xs">Esc</kbd>{footer.close}</span>
          </div>
        )}
      </div>
    </div>
  )
}
