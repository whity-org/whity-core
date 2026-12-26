"use client"

import { cn } from "./utils"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuTrigger,
} from "./dropdown-menu"
import { Icon } from "./icon"

export interface OrderOption<T extends string> {
  value: T
  label: string
}

/**
 * The order a list is in, as a small menu that says the order it has now
 * (WHIT-2151). `compact` leaves only the icon on a phone, for a row that has no
 * room for the words; the name is still read out.
 */
export function OrderMenu<T extends string>({
  value,
  options,
  label,
  onChange,
  compact = false,
  className,
}: {
  value: T
  options: ReadonlyArray<OrderOption<T>>
  /** What the button is called, with the order in it, such as "Order: Newest first". */
  label: string
  onChange: (value: T) => void
  compact?: boolean
  className?: string
}) {
  const now = options.find((option) => option.value === value)
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        className={cn(
          "inline-flex h-10 shrink-0 items-center gap-2 rounded-control px-3 text-sm font-medium text-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11",
          compact && "max-sm:w-11 max-sm:justify-center max-sm:px-0",
          className
        )}
        aria-label={label}
        data-testid="list-order"
      >
        <Icon name="sort" size={16} />
        <span className={cn(compact && "max-sm:hidden")}>{now?.label}</span>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="min-w-48">
        <DropdownMenuRadioGroup value={value} onValueChange={(next) => next !== value && onChange(next as T)}>
          {options.map((option) => (
            <DropdownMenuRadioItem key={option.value} value={option.value} className="min-h-10 max-sm:min-h-11">
              {option.label}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
