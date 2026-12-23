"use client"

import { Icon } from "./icon"
import type { SearchPlace } from "./page-search"
import { cn } from "./utils"

/**
 * Where the search field looks: this page, or everywhere (54-phone-search). It
 * stands beside the field, so there is one field and one choice. The chosen one
 * has a tick and bold words, so it doesn't depend on colour.
 */
export interface SearchScopeLabels {
  /** Names the choice for a screen reader: "Search in". */
  label: string
  page: string
  everywhere: string
}

export function SearchScope({
  value,
  onValueChange,
  labels,
  className,
}: {
  value: SearchPlace
  onValueChange: (next: SearchPlace) => void
  labels: SearchScopeLabels
  className?: string
}) {
  return (
    <div role="group" aria-label={labels.label} data-slot="search-scope" className={cn("flex gap-1 rounded-control-lg bg-muted p-1", className)}>
      {(["page", "everywhere"] as const).map((place) => (
        <button
          key={place}
          type="button"
          aria-pressed={place === value}
          // The field keeps its focus, so the keyboard stays and nothing moves under the finger.
          onMouseDown={(event) => event.preventDefault()}
          onClick={() => place !== value && onValueChange(place)}
          className={cn(
            "flex min-h-11 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-control px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring sm:min-h-9",
            place === value ? "bg-card font-semibold text-foreground ring-1 ring-border" : "text-muted-foreground"
          )}
        >
          {place === value && <Icon name="check" size={16} className="shrink-0" />}
          <span className="truncate">{labels[place]}</span>
        </button>
      ))}
    </div>
  )
}
