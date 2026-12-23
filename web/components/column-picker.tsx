'use client';

/**
 * A board on a phone shows one column at a time (CR.26, TmBoards). This button
 * says which, with how many are in it, and opens the others: every column in one
 * list, instead of a strip to swipe (WHIT-1815).
 */

import { Icon } from '@whity/ui/icon';
import { DropdownMenu, DropdownMenuContent, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';

export interface ColumnChoice {
  value: string;
  label: string;
  count: number;
}

export function ColumnPicker({ label, columns, value, onChange, testId }: { label: string; columns: ColumnChoice[]; value: string; onChange: (value: string) => void; testId?: string }) {
  const current = columns.find((column) => column.value === value) ?? columns[0];
  if (current === undefined) return null;
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        aria-label={`${label}: ${current.label} (${current.count})`}
        data-testid={testId}
        className="flex min-h-12 w-full items-center gap-2 rounded-control border border-input bg-card px-4 text-start text-base font-medium outline-none focus-visible:ring-2 focus-visible:ring-ring sm:hidden"
      >
        <bdi className="min-w-0 break-words">{current.label}</bdi>
        <span className="font-mono text-sm text-muted-foreground tabular-nums">{current.count}</span>
        <Icon name="chevron-down" size={16} className="ms-auto shrink-0 text-muted-foreground" />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="w-(--radix-dropdown-menu-trigger-width)">
        <DropdownMenuRadioGroup value={current.value} onValueChange={onChange}>
          {columns.map((column) => (
            <DropdownMenuRadioItem key={column.value} value={column.value} className="min-h-11 text-base">
              <bdi className="min-w-0 break-words">{column.label}</bdi>
              <span className="font-mono text-sm text-muted-foreground tabular-nums">{column.count}</span>
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
