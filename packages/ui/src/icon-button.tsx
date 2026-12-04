import * as React from "react"

import { Button } from "./button"
import { Icon, type IconName } from "./icon"
import { cn } from "./utils"

/**
 * A button that is only an icon. Its `label` is both the accessible name and
 * the tooltip, so the tooltip bubble is hidden from assistive technology and
 * the name is not read twice. The bubble appears after 500 ms on hover and at
 * once on keyboard focus, and can carry a shortcut (docs/design/components/
 * Tooltip, `.wy-tip`). Tooltips name things; they never hold information
 * needed to finish a task.
 */
function IconButton({
  icon,
  label,
  variant = "ghost",
  size = "default",
  tooltip = true,
  shortcut,
  pressed,
  className,
  ...props
}: Omit<React.ComponentProps<"button">, "children"> & {
  icon: IconName
  label: string
  variant?: "ghost" | "outline" | "secondary"
  /** `sm` is 28px for tables and toolbars; `default` is 36px. */
  size?: "sm" | "default" | "lg"
  /**
   * Show the label as a tooltip above (`true`), below (`"bottom"`), or not at
   * all. `"bottom-end"` is below and ends where the button ends: for a button
   * at the end of a card that clips, where a centred label is cut off.
   */
  tooltip?: boolean | "bottom" | "bottom-end"
  /** A keyboard shortcut shown in the tooltip, e.g. "⌘B". */
  shortcut?: string
  /** For toggle buttons: pressed is the tint (7.3) and reports `aria-pressed`. */
  pressed?: boolean
}) {
  const button = (
    <Button
      variant={variant}
      size={size === "sm" ? "icon-sm" : size === "lg" ? "icon-lg" : "icon"}
      aria-label={label}
      active={pressed}
      aria-pressed={pressed === undefined ? undefined : pressed}
      aria-keyshortcuts={shortcut ? toAriaShortcut(shortcut) : undefined}
      className={cn(!tooltip && className)}
      {...props}
    >
      <Icon name={icon} />
    </Button>
  )
  if (!tooltip) return button

  return (
    <span data-slot="icon-button" className={cn("group/tip relative inline-flex", className)}>
      {button}
      <span
        aria-hidden="true"
        className={cn(
          "pointer-events-none absolute z-40 inline-flex items-center gap-1.5 rounded-md bg-foreground px-2 py-[5px] text-xs leading-tight font-medium whitespace-nowrap text-background opacity-0 transition-opacity duration-(--dur-fast) ease-out-whity",
          "group-hover/tip:opacity-100 group-hover/tip:delay-500 group-focus-within/tip:opacity-100 group-focus-within/tip:delay-0",
          tooltip === "bottom-end" ? "end-0" : "start-1/2 -translate-x-1/2 rtl:translate-x-1/2",
          tooltip === true ? "bottom-[calc(100%+6px)]" : "top-[calc(100%+6px)]"
        )}
      >
        {label}
        {shortcut && <kbd className="font-mono text-2xs opacity-75">{shortcut}</kbd>}
      </span>
    </span>
  )
}

/** "⌘⇧K" → "Meta+Shift+K", for `aria-keyshortcuts`. */
function toAriaShortcut(shortcut: string): string {
  const names: Record<string, string> = { "⌘": "Meta", "⌃": "Control", "⌥": "Alt", "⇧": "Shift" }
  const keys: string[] = []
  let rest = ""
  for (const ch of shortcut) {
    if (names[ch]) keys.push(names[ch])
    else rest += ch
  }
  const key = rest.replace(/^\+/, "").trim()
  return [...keys, ...(key ? [key] : [])].join("+")
}

export { IconButton }
