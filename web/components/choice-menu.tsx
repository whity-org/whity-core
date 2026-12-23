'use client';

/**
 * One choice of a page's row of controls (WHIT-1822): a button that says what
 * is chosen, and opens the choices. A choice that leaves something out
 * stands on the tint, so nobody misses that the page is narrowed.
 */

import type { ReactNode } from 'react';
import { Icon } from '@whity/ui/icon';
import { DropdownMenu, DropdownMenuContent, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { cn } from '@/lib/utils';

/** The look of every button in the row; a phone's is 44px tall. */
export const CHOICE_BUTTON =
  'inline-flex h-10 min-w-0 max-w-full items-center gap-2 rounded-control border border-input bg-card px-3 text-sm font-medium outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11';

interface ChoiceMenuProps {
  /** What is being chosen: "Compare with". Read out, and written before the choice where there is room. */
  label: string;
  /** The choices say by themselves what they are ("All branches"): the label is only read out. */
  plain?: boolean;
  value: string;
  /** `alone`: the words on a phone's button, where the label isn't written. */
  options: { value: string; label: string; alone?: string }[];
  onChange: (value: string) => void;
  /** This choice leaves something out. */
  narrowed?: boolean;
  testId?: string;
}

export function ChoiceMenu({ label, plain = false, value, options, onChange, narrowed = false, testId }: ChoiceMenuProps): ReactNode {
  const option = options.find((one) => one.value === value);
  const chosen = option?.label ?? '';
  return (
    <DropdownMenu>
      <DropdownMenuTrigger className={cn(CHOICE_BUTTON, narrowed && 'border-transparent bg-primary-tint text-primary-tint-foreground')} aria-label={`${label}: ${chosen}`} data-testid={testId}>
        {!plain && <span className="shrink-0 font-normal text-muted-foreground max-sm:hidden">{label}</span>}
        <span className="truncate max-sm:hidden">{chosen}</span>
        <span className="truncate sm:hidden">{option?.alone ?? chosen}</span>
        <Icon name="chevron-down" size={16} />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="min-w-56">
        <DropdownMenuRadioGroup value={value} onValueChange={onChange}>
          {options.map((option) => (
            <DropdownMenuRadioItem key={option.value} value={option.value} className="min-h-10 max-sm:min-h-11">
              {option.label}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
