"use client"

import * as React from "react"

import { cn } from "./utils"

/**
 * Where a phone's search field looks: in the list on the screen, or everywhere
 * (54-phone-search). It stands directly above the field, so there is one field
 * and one choice, never two fields.
 */
export type SearchPlace = "list" | "everywhere"

export interface SearchScopeLabels {
  /** Names the choice for a screen reader: "Search in". */
  label: string
  list: string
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
      {(["list", "everywhere"] as const).map((place) => (
        <button
          key={place}
          type="button"
          aria-pressed={place === value}
          // The field keeps its focus, so the keyboard stays and nothing moves under the finger.
          onMouseDown={(event) => event.preventDefault()}
          onClick={() => place !== value && onValueChange(place)}
          className={cn(
            "min-h-11 min-w-0 flex-1 truncate rounded-control px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring",
            place === value ? "bg-card font-semibold text-foreground ring-1 ring-border" : "text-muted-foreground"
          )}
        >
          {labels[place]}
        </button>
      ))}
    </div>
  )
}
