import * as React from "react"

import { Badge } from "./badge"
import { cn } from "./utils"

/**
 * Says that a feature is paid, where the feature is shown and before anybody
 * clicks (decisions PD.1 to PD.7). The words are one of "Paid plan: {plan}",
 * "Paid add-on" and "Paid service", passed in translated; never "Paid" alone,
 * which on an invoice means the money has arrived, and never a price.
 */
export function PaidLabel({ className, ...props }: Omit<React.ComponentProps<typeof Badge>, "variant" | "icon" | "asChild">) {
  return (
    <Badge
      data-slot="paid-label"
      variant="outline"
      icon="paid"
      // The coins are never drawn under 14px (PD.3); a badge's icon is 12px.
      className={cn("border-foreground [&>svg]:size-3.5!", className)}
      {...props}
    />
  )
}
