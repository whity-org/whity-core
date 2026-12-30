"use client"

import * as React from "react"
import { cva, type VariantProps } from "class-variance-authority"
import { Tabs as TabsPrimitive } from "radix-ui"

import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "./dropdown-menu"
import { Icon } from "./icon"
import { cn } from "./utils"

/** The word on the menu that holds the tabs that don't fit. */
const TabsMoreLabelContext = React.createContext("More")

/** Translates "More" once for every tab strip below it (the web shell mounts it). */
function TabsMoreLabelProvider({ label, children }: { label: string; children: React.ReactNode }) {
  return <TabsMoreLabelContext.Provider value={label}>{children}</TabsMoreLabelContext.Provider>
}

function Tabs({
  className,
  orientation = "horizontal",
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Root>) {
  return (
    <TabsPrimitive.Root
      data-slot="tabs"
      orientation={orientation}
      className={cn(
        "group/tabs flex min-w-0 gap-2 data-[orientation=horizontal]:flex-col",
        className
      )}
      {...props}
    />
  )
}

// Never scrolls (WHIT-1815): tabs that don't fit move into the More menu.
// `pb-px` keeps the 1px each trigger's `-mb-px` overlaps the list's own border
// from being clipped.
const tabsListVariants = cva(
  "group/tabs-list inline-flex w-fit max-w-full items-center gap-0.5 overflow-hidden pb-px text-muted-foreground group-data-[orientation=horizontal]/tabs:border-b group-data-[orientation=horizontal]/tabs:border-border group-data-[orientation=vertical]/tabs:h-fit group-data-[orientation=vertical]/tabs:flex-col",
  {
    variants: {
      variant: {
        default: "bg-transparent",
        // One kind of a list at a time, as pills (Chat). The padding leaves room for the focus ring.
        chips: "-m-0.5 w-full gap-1.5 bg-transparent p-0.5 group-data-[orientation=horizontal]/tabs:border-b-0",
        // The views of a whole page: one line across it, a thick underline, room between the words.
        page: "w-full gap-x-6 bg-transparent max-sm:gap-x-4",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  }
)

const MORE_SLOT = "tabs-more"

/** The strip's tabs, in order, without the More menu's own button. */
function tabsOf(list: HTMLElement): HTMLElement[] {
  return Array.from(list.querySelectorAll<HTMLElement>('[role="tab"]')).filter((tab) => tab.dataset.slot !== MORE_SLOT)
}

function sameElements(a: HTMLElement[], b: HTMLElement[]): boolean {
  return a.length === b.length && a.every((element, index) => element === b[index])
}

/**
 * The tabs that don't fit the strip, kept up to date with its width, its words
 * and the open tab. They are measured in the page rather than counted, so any
 * tab a caller or a plugin renders works, whatever is inside it. The open tab
 * always stays in the strip.
 */
function useTabsThatDontFit(list: React.RefObject<HTMLDivElement | null>) {
  const [menu, setMenu] = React.useState(false)
  const [left, setLeft] = React.useState<HTMLElement[]>([])

  const measure = React.useCallback(() => {
    const strip = list.current
    if (!strip || strip.getAttribute("aria-orientation") === "vertical") return
    const tabs = tabsOf(strip)
    for (const tab of tabs) tab.hidden = false
    const more = strip.querySelector<HTMLElement>(`[data-slot="${MORE_SLOT}"]`)
    const tooWide = (without = 0) => strip.scrollWidth - without > strip.clientWidth + 1

    if (!tooWide(more?.offsetWidth ?? 0)) {
      setMenu(false)
      setLeft((before) => (before.length === 0 ? before : []))
      return
    }
    // The menu's button takes room too: show it first, then measure with it.
    if (!more) {
      setMenu(true)
      return
    }
    const moved: HTMLElement[] = []
    for (const tab of [...tabs].reverse()) {
      if (!tooWide()) break
      if (tab.dataset.state === "active") continue
      tab.hidden = true
      moved.unshift(tab)
    }
    setLeft((before) => (sameElements(before, moved) ? before : moved))
  }, [list])

  // `menu` too: the first pass only asks for the button, the second uses it.
  React.useLayoutEffect(measure, [measure, menu])

  React.useLayoutEffect(() => {
    const strip = list.current
    if (!strip || typeof ResizeObserver === "undefined") return
    // A strip is as wide as its tabs, so it can't tell that there is more room
    // now; the boxes around it can.
    const sizes = new ResizeObserver(() => measure())
    let box: HTMLElement | null = strip
    for (let level = 0; box !== null && level < 5; level++) {
      sizes.observe(box)
      box = box.parentElement
    }
    const changes = new MutationObserver((records) => {
      const inMenu = (node: Node) => (node instanceof Element ? node : node.parentElement)?.closest(`[data-slot="${MORE_SLOT}"]`)
      if (records.some((record) => !inMenu(record.target))) measure()
    })
    changes.observe(strip, { subtree: true, childList: true, characterData: true, attributeFilter: ["data-state"] })
    return () => {
      sizes.disconnect()
      changes.disconnect()
    }
  }, [list, measure])

  return { menu, left }
}

/** A tab's own content (its words, icon and count), shown again in the menu. */
function TabCopy({ tab }: { tab: HTMLElement }) {
  const copy = React.useCallback(
    (node: HTMLSpanElement | null) => {
      if (!node) return
      node.replaceChildren(...Array.from(tab.childNodes, (child) => child.cloneNode(true)))
      for (const inside of node.querySelectorAll("[id], [data-testid]")) {
        inside.removeAttribute("id")
        inside.removeAttribute("data-testid")
      }
    },
    [tab]
  )
  return <span ref={copy} className="flex min-w-0 flex-1 items-center gap-1.5" />
}

function TabsMore({ list, left }: { list: React.RefObject<HTMLDivElement | null>; left: HTMLElement[] }) {
  const label = React.useContext(TabsMoreLabelContext)
  const chosen = React.useRef(false)

  const choose = (tab: HTMLElement) => {
    chosen.current = true
    // What pressing the tab does: Radix opens it on mousedown; a tab that is a
    // link, or has a handler of its own, answers the click.
    tab.dispatchEvent(new MouseEvent("mousedown", { bubbles: true, cancelable: true, button: 0 }))
    tab.click()
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        data-slot={MORE_SLOT}
        // A tab list may only hold tabs, so its menu is one that opens a menu.
        role="tab"
        aria-selected={false}
        className={cn(tabsTriggerClass, "aria-expanded:text-foreground")}
      >
        {label}
        <Icon name="chevron-down" size={16} />
      </DropdownMenuTrigger>
      <DropdownMenuContent
        align="end"
        onCloseAutoFocus={(event) => {
          if (!chosen.current) return
          chosen.current = false
          event.preventDefault()
          list.current?.querySelector<HTMLElement>('[role="tab"][data-state="active"]')?.focus()
        }}
      >
        {left.map((tab, index) => (
          <DropdownMenuItem
            key={index}
            className="max-md:min-h-11"
            textValue={tab.textContent ?? ""}
            disabled={tab.hasAttribute("disabled") || tab.dataset.disabled !== undefined}
            onSelect={() => choose(tab)}
          >
            <TabCopy tab={tab} />
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

/**
 * The strip of tabs. It never scrolls sideways: tabs that don't fit go into a
 * "More" menu at its end, with their counts, and come back when there is room.
 */
function TabsList({
  className,
  variant = "default",
  ref,
  children,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.List> &
  VariantProps<typeof tabsListVariants>) {
  const list = React.useRef<HTMLDivElement>(null)
  React.useImperativeHandle(ref, () => list.current as HTMLDivElement)
  const { menu, left } = useTabsThatDontFit(list)

  return (
    <TabsPrimitive.List
      ref={list}
      data-slot="tabs-list"
      data-variant={variant}
      className={cn(tabsListVariants({ variant }), className)}
      {...props}
    >
      {children}
      {menu && <TabsMore list={list} left={left} />}
    </TabsPrimitive.List>
  )
}

const tabsTriggerClass =
  "relative -mb-px inline-flex shrink-0 items-center justify-center gap-1.5 border-b-2 border-transparent px-3 py-2 max-md:min-h-11 text-sm font-medium whitespace-nowrap text-muted-foreground outline-none transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring/30 in-data-[slot=tabs-card-row]:focus-visible:ring-inset disabled:pointer-events-none disabled:opacity-50 data-[state=active]:border-highlight data-[state=active]:text-primary group-data-[orientation=vertical]/tabs:w-full group-data-[orientation=vertical]/tabs:justify-start group-data-[variant=chips]/tabs-list:mb-0 group-data-[variant=chips]/tabs-list:h-8 group-data-[variant=chips]/tabs-list:rounded-full group-data-[variant=chips]/tabs-list:border group-data-[variant=chips]/tabs-list:border-border group-data-[variant=chips]/tabs-list:py-0 group-data-[variant=chips]/tabs-list:font-normal group-data-[variant=chips]/tabs-list:text-foreground group-data-[variant=chips]/tabs-list:hover:bg-muted group-data-[variant=chips]/tabs-list:data-[state=active]:border-primary-tint group-data-[variant=chips]/tabs-list:data-[state=active]:bg-primary-tint group-data-[variant=chips]/tabs-list:data-[state=active]:font-medium group-data-[variant=chips]/tabs-list:data-[state=active]:text-primary-tint-foreground group-data-[variant=page]/tabs-list:border-b-[3px] group-data-[variant=page]/tabs-list:px-0.5 group-data-[variant=page]/tabs-list:data-[state=active]:border-primary group-data-[variant=page]/tabs-list:data-[state=active]:text-foreground [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4"

function TabsTrigger({
  className,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Trigger>) {
  return (
    <TabsPrimitive.Trigger
      data-slot="tabs-trigger"
      className={cn(tabsTriggerClass, className)}
      {...props}
    />
  )
}

function TabsContent({
  className,
  ...props
}: React.ComponentProps<typeof TabsPrimitive.Content>) {
  return (
    <TabsPrimitive.Content
      data-slot="tabs-content"
      className={cn("flex-1 text-sm outline-none", className)}
      {...props}
    />
  )
}

/**
 * Tabs as the top row of one card (the Inbox's look): the line crosses the whole
 * card, what the open tab shows is inside it, and on a phone the card runs from
 * edge to edge. Use it for the tabs of a list or a page's sections:
 *
 *   <TabsCard value={tab} onValueChange={setTab}>
 *     <TabsCardList aria-label="Inbox" end={<Filter />}>…triggers…</TabsCardList>
 *     <TabsContent value="list">rows, from edge to edge</TabsContent>
 *     <TabsCardContent value="about">words and fields, with room around them</TabsCardContent>
 *   </TabsCard>
 *
 * Tables, loading rows and empty states drop their own frame inside it
 * (`in-data-[slot=tabs-card]`), so there is never a card in the card. It clips
 * with `clip`, not `hidden`, so a bar that sticks to the screen still does.
 */
function TabsCard({ className, ...props }: React.ComponentProps<typeof Tabs>) {
  return (
    <Tabs
      data-slot="tabs-card"
      className={cn(
        "gap-0 overflow-clip rounded-card border border-border bg-card max-sm:-mx-4 max-sm:mt-2 max-sm:rounded-none max-sm:border-x-0",
        className
      )}
      {...props}
    />
  )
}

/** The card's top row: the tabs, and at its end up to two choices about what is shown. */
function TabsCardList({ className, end, ...props }: React.ComponentProps<typeof TabsList> & { end?: React.ReactNode }) {
  return (
    <div
      data-slot="tabs-card-row"
      className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 border-b border-border px-4 pt-1 max-sm:grid-cols-[minmax(0,1fr)_auto_auto] max-sm:gap-x-0 max-sm:ps-3 max-sm:pe-1 max-sm:pt-0"
    >
      <TabsList className={cn("border-b-0!", className)} {...props} />
      {end}
    </div>
  )
}

/** What a tab shows, with room around it. Use `TabsContent` for rows that reach the card's edges. */
function TabsCardContent({ className, ...props }: React.ComponentProps<typeof TabsContent>) {
  return <TabsContent className={cn("p-4 sm:p-6", className)} {...props} />
}

export { Tabs, TabsCard, TabsCardContent, TabsCardList, TabsMoreLabelProvider, TabsList, TabsTrigger, TabsContent, tabsListVariants }
