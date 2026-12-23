'use client';

/**
 * A list's one filter, beside the page's tabs (WHIT-1823, the Inbox's pattern):
 * a button that opens the choices, in place of a second row of tabs. A choice
 * takes the button's place as a chip with a cross. A phone has no room for that
 * beside the tabs: there the button is an icon, and the chip has a line of its
 * own. The parent is a grid of two columns, the tabs and this.
 */

import { Icon } from '@whity/ui/icon';
import { DropdownMenu, DropdownMenuContent, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { cn } from '@/lib/utils';

const ALL = 'all';

interface FilterButtonProps<T extends string> {
  /** What everything is called: "All orders". */
  all: string;
  /** Read out for the button: "State: Delivered". */
  name: (choice: string) => string;
  /** Read out for the cross: "Show all orders". */
  clear: string;
  options: { value: T; label: string }[];
  value: T | null;
  onChange: (value: T | null) => void;
  testId?: string;
}

export function FilterButton<T extends string>({ all, name, clear, options, value, onChange, testId }: FilterButtonProps<T>) {
  const chosen = options.find((option) => option.value === value) ?? null;
  const part = 'inline-flex h-10 items-center gap-2 rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11';
  return (
    <div
      className={cn(
        'inline-flex min-w-0 shrink-0 items-center rounded-control text-sm font-medium',
        chosen === null ? 'hover:bg-muted' : 'bg-primary-tint text-primary-tint-foreground max-sm:order-last max-sm:col-span-2 max-sm:mt-2 max-sm:justify-self-start'
      )}
    >
      <DropdownMenu>
        <DropdownMenuTrigger
          className={cn(part, 'min-w-0 ps-3', chosen === null ? 'pe-3 max-sm:w-11 max-sm:justify-center max-sm:px-0' : 'pe-1')}
          aria-label={name(chosen?.label ?? all)}
          data-testid={testId}
        >
          <Icon name="filter" size={16} />
          <span className={cn('truncate', chosen === null && 'max-sm:hidden')}>{chosen?.label ?? all}</span>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" className="min-w-56">
          <DropdownMenuRadioGroup value={chosen?.value ?? ALL} onValueChange={(next) => onChange(options.find((option) => option.value === next)?.value ?? null)}>
            {[{ value: ALL, label: all }, ...options].map((option) => (
              <DropdownMenuRadioItem key={option.value} value={option.value} className="min-h-10 max-sm:min-h-11">
                {option.label}
              </DropdownMenuRadioItem>
            ))}
          </DropdownMenuRadioGroup>
        </DropdownMenuContent>
      </DropdownMenu>
      {chosen !== null && (
        <button type="button" onClick={() => onChange(null)} aria-label={clear} className={cn(part, 'w-10 justify-center max-sm:w-11')}>
          <Icon name="close" size={16} />
        </button>
      )}
    </div>
  );
}
