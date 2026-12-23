"use client"

import * as React from "react"
import { createPortal } from "react-dom"

import { cn } from "./utils"

/**
 * One search field on every page (54-phone-search, WHIT-1813).
 *
 * A page with a list says what can be searched with `usePageSearch`, and the
 * app's own search field searches that list first. The page draws no second
 * field. `SearchField` and `DataTable` do this by themselves.
 *
 * The text is kept for each screen, for this visit, in this tab. It goes along
 * to a screen that has none of its own yet; from then on each screen has its own.
 */
export interface PageSearch {
  /** The page's name, translated: "Inbox". Left out, the menu's name or the page's heading. */
  name?: string
  /** What it looks through, translated: "Search by name or email". */
  hint?: string
  /** What the page is filtered by now. */
  words: string
  /** `now`: filter without waiting for a pause in typing. */
  onWords: (words: string, now?: boolean) => void
  /** How many match; null until the answer for these words is in. */
  found?: number | null
  /** For a search that runs on Enter. */
  onSearch?: (words: string) => void
  /** False for something that isn't a list, such as a menu: text is neither brought here nor taken along. */
  carries?: boolean
}

export type SearchPlace = "page" | "everywhere"

/** What the app's field sees. */
export interface PageSearchView extends PageSearch {
  /** The page's own heading, for a page that isn't in the menu. */
  heading: string | null
}

/* ── What is kept ─────────────────────────────────────────────────────────── */

interface Screen {
  words: string
  /** The address's own search and filters when this was kept. */
  address: string
}

interface Kept {
  /** The person and the workspace. Null: nobody, and nothing is kept. */
  owner: string | null
  /** The last list's text, which goes along to the next one. */
  along: string
  screens: Record<string, Screen>
  places: Record<string, SearchPlace>
}

const KEY = "whity.page-search"
const MOST_SCREENS = 60
const empty = (owner: string | null): Kept => ({ owner, along: "", screens: {}, places: {} })

let kept: Kept = empty(null)

function save() {
  if (kept.owner === null) return
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify(kept))
  } catch {
    // Storage is off or full: it is kept until the page is loaded again.
  }
}

/** Signing out forgets every screen's text. */
export function forgetPageSearch(): void {
  kept = empty(null)
  try {
    window.sessionStorage.removeItem(KEY)
  } catch {
    // Nothing was kept.
  }
}

function belongTo(owner: string) {
  if (kept.owner === owner) return
  let stored: Kept | null = null
  try {
    stored = JSON.parse(window.sessionStorage.getItem(KEY) ?? "null") as Kept | null
  } catch {
    stored = null
  }
  kept = stored?.owner === owner ? { ...empty(owner), ...stored } : empty(owner)
  save()
}

/* ── The store ────────────────────────────────────────────────────────────── */

type Listener = () => void

export interface PageSearchStore {
  subscribe: (listener: Listener) => () => void
  /** The list the app's field searches: the first one on the page. */
  view: () => PageSearchView | null
  first: () => string | null
  set: (id: string, search: PageSearch) => void
  remove: (id: string) => void
  /** An empty state is on the page, for a list that doesn't count what it found. */
  nothing: (on: boolean) => void
  place: () => SearchPlace
  setPlace: (place: SearchPlace) => void
  slot: () => HTMLElement | null
  setSlot: (slot: HTMLElement | null) => void
  /** Another person or workspace: nothing is kept, and the open list is no longer filtered. */
  belongTo: (owner: string) => void
}

const SHOWN = ["name", "hint", "words", "found", "carries", "onWords", "onSearch"] as const

export function createPageSearchStore(owner: string): PageSearchStore {
  if (typeof window !== "undefined") belongTo(owner)
  const listeners = new Set<Listener>()
  const lists = new Map<string, PageSearch>()
  let nothings = 0
  let slot: HTMLElement | null = null
  let view: PageSearchView | null = null

  const tell = () => listeners.forEach((listener) => listener())
  const read = () => {
    const list = lists.values().next().value
    if (list === undefined) {
      view = null
    } else {
      const heading = document.querySelector("main h1")?.textContent?.trim() || null
      const found = list.found === undefined && nothings > 0 && list.words.trim() !== "" ? 0 : list.found
      view = { ...list, found, heading }
    }
    tell()
  }

  return {
    subscribe: (listener) => {
      listeners.add(listener)
      return () => listeners.delete(listener)
    },
    view: () => view,
    first: () => lists.keys().next().value ?? null,
    set: (id, search) => {
      const was = lists.get(id)
      if (was && SHOWN.every((key) => was[key] === search[key])) return
      lists.set(id, search)
      read()
    },
    remove: (id) => {
      if (lists.delete(id)) read()
    },
    nothing: (on) => {
      nothings += on ? 1 : -1
      read()
    },
    place: () => (typeof window === "undefined" ? "page" : (kept.places[window.location.pathname] ?? "page")),
    setPlace: (place) => {
      kept.places[window.location.pathname] = place
      save()
      tell()
    },
    slot: () => slot,
    setSlot: (next) => {
      slot = next
      tell()
    },
    belongTo: (next) => {
      if (kept.owner === next) return
      belongTo(next)
      view?.onWords("", true)
      tell()
    },
  }
}

/** The text a screen opens with, or null to leave it as the page has it. */
function textFor(path: string, search: PageSearch, opening: boolean): string | null {
  // A link that carries its own search wins.
  if (opening && search.words !== "") return null
  const own = kept.screens[path]
  const address = window.location.search
  if (own) return !opening || address === "" || address === own.address ? own.words : null
  // So does one that carries a filter: more words on top could hide what it points to.
  return search.carries !== false && address === "" && kept.along !== "" ? kept.along : null
}

function keep(path: string, search: PageSearch) {
  const own = kept.screens[path]
  const address = window.location.search
  const along = search.carries === false ? kept.along : search.words
  if (own?.words === search.words && own.address === address && along === kept.along) return
  kept.along = along
  // Never typed in is not the same as cleared: only a cleared screen stays empty.
  if (own || search.words !== "") {
    delete kept.screens[path]
    kept.screens[path] = { words: search.words, address }
    const paths = Object.keys(kept.screens)
    if (paths.length > MOST_SCREENS) delete kept.screens[paths[0]]
  }
  save()
}

/* ── The context ──────────────────────────────────────────────────────────── */

export interface PageSearchLabels {
  showing: (words: string) => string
  nothing: (words: string, view: PageSearchView) => string
  clear: string
  everywhere: string
}

export interface PageSearchHost {
  store: PageSearchStore
  labels: PageSearchLabels
  /** Opens the app's search everywhere, with these words. */
  onEverywhere: (words: string) => void
}

const PageSearchContext = React.createContext<PageSearchHost | null>(null)

/** Mounted by the app around its field and its pages. `null` where the app has no search field. */
export function PageSearchProvider({ value, children }: { value: PageSearchHost | null; children: React.ReactNode }) {
  return <PageSearchContext.Provider value={value}>{children}</PageSearchContext.Provider>
}

/** A dialog or a popover keeps its own field: it isn't the page. */
export function PageSearchOff({ children }: { children: React.ReactNode }) {
  return <PageSearchContext.Provider value={null}>{children}</PageSearchContext.Provider>
}

const never = () => () => {}
const none = () => null

export function usePageSearchView(): PageSearchView | null {
  const store = React.useContext(PageSearchContext)?.store
  return React.useSyncExternalStore(store?.subscribe ?? never, store?.view ?? none, none)
}

/** Where this screen's search looks, as last chosen on it. */
export function useSearchPlace(): SearchPlace {
  const store = React.useContext(PageSearchContext)?.store
  return React.useSyncExternalStore<SearchPlace>(store?.subscribe ?? never, store?.place ?? (() => "page"), () => "page")
}

export function usePageSearchStore(): PageSearchStore | null {
  return React.useContext(PageSearchContext)?.store ?? null
}

/**
 * Hands a list's search to the app's field. False: the app has no field here, or
 * it searches another list on this page, so the caller shows its own.
 */
export function usePageSearch(search: PageSearch | null): boolean {
  const store = usePageSearchStore()
  const id = React.useId()
  const first = React.useSyncExternalStore(store?.subscribe ?? never, store?.first ?? none, none)
  const latest = React.useRef(search)
  const [handlers] = React.useState(() => ({
    onWords: (words: string, now?: boolean) => latest.current?.onWords(words, now),
    onSearch: (words: string) => latest.current?.onSearch?.(words),
  }))
  const on = store !== null && search !== null

  React.useLayoutEffect(() => {
    latest.current = search
    if (store && search) {
      store.set(id, { ...search, onWords: handlers.onWords, onSearch: search.onSearch && handlers.onSearch })
    }
  })
  React.useLayoutEffect(() => {
    if (!store || !on) return undefined
    return () => store.remove(id)
  }, [store, on, id])

  /** The screen whose text this list has; the text it was given and hasn't shown yet. */
  const at = React.useRef<string | null>(null)
  const given = React.useRef<{ from: string; to: string } | null>(null)
  const linked = React.useRef(false)
  React.useLayoutEffect(() => {
    if (!store || !search || store.first() !== id) {
      at.current = null
      return
    }
    const path = window.location.pathname
    if (at.current !== path) {
      const text = textFor(path, search, at.current === null)
      at.current = path
      linked.current = text === null && search.words === "" && window.location.search !== ""
      if (text !== null && text !== search.words) {
        given.current = { from: search.words, to: text }
        search.onWords(text, true)
        return
      }
    }
    if (given.current) {
      if (search.words === given.current.from) return
      given.current = null
    }
    // Opened by a link with a filter: the screen's own text waits until somebody types here.
    if (linked.current && search.words === "") return
    linked.current = false
    keep(path, search)
  })

  return on && (first === null || first === id)
}

/**
 * For an empty state after a search, so the app's field can say that nothing
 * matches. True: the line above the list says it, so the empty state needn't.
 */
export function useNothingFound(): boolean {
  const store = usePageSearchStore()
  React.useLayoutEffect(() => {
    if (!store) return undefined
    store.nothing(true)
    return () => store.nothing(false)
  }, [store])
  return (usePageSearchView()?.words.trim() ?? "") !== ""
}

const NOTE_BUTTON =
  "inline-flex min-h-11 items-center rounded-control font-medium text-primary underline-offset-4 outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring sm:min-h-8"

/**
 * Directly above a list: which words it is filtered by, with Clear. A list can
 * open already searched, and nobody should think their records are gone.
 */
export function PageSearchNote({ className }: { className?: string }) {
  const host = React.useContext(PageSearchContext)
  const view = usePageSearchView()
  if (!host || !view || view.words.trim() === "") return null
  const nothing = view.found === 0
  return (
    <div data-slot="page-search-note" className={cn("flex min-w-0 scroll-mt-[calc(var(--shell-top,0px)+0.5rem)] flex-wrap items-center gap-x-4 text-sm", className)}>
      <span className="min-w-0 break-words">{nothing ? host.labels.nothing(view.words, view) : host.labels.showing(view.words)}</span>
      <button type="button" className={NOTE_BUTTON} onClick={() => view.onWords("", true)}>
        {host.labels.clear}
      </button>
      {nothing && (
        <button type="button" className={NOTE_BUTTON} onClick={() => host.onEverywhere(view.words)}>
          {host.labels.everywhere}
        </button>
      )}
    </div>
  )
}

/** A list's Filter and + on a phone, beside the app's field at the bottom. */
export function PageSearchActions({ children }: { children: React.ReactNode }) {
  const store = usePageSearchStore()
  const slot = React.useSyncExternalStore(store?.subscribe ?? never, store?.slot ?? none, none)
  return slot ? createPortal(children, slot) : null
}
