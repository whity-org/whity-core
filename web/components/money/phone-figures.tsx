/**
 * A money table on a phone (WHIT-1842): under 640px a row stands as a block,
 * its name first and every figure under it on a line of its own with its
 * label, so no amount leaves the screen. Wider, it is the table it always was.
 *
 * The parts go on a table's own elements: `phoneTable` on the table, `phoneHead`
 * on its head (the labels say the same), `phoneBody` on tbody and tfoot,
 * `phoneRow` on a row, `phoneTotal` on a row with one figure and `phoneName` on the cell that names it.
 */

import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export const phoneTable = 'max-sm:block';
export const phoneHead = 'max-sm:hidden';
export const phoneBody = 'max-sm:block';
export const phoneRow = 'max-sm:flex max-sm:h-auto max-sm:flex-col max-sm:gap-1 max-sm:px-4 max-sm:py-3';
/** A row of one name and one figure, such as a total: the two ends of a line. */
export const phoneTotal = 'max-sm:[&>td:empty]:hidden max-sm:[&>.text-end]:ms-auto max-sm:flex max-sm:h-auto max-sm:flex-wrap max-sm:items-baseline max-sm:justify-between max-sm:py-1';
export const phoneName = 'max-sm:rtl:[&_bdi]:[text-align:right] max-sm:ltr:[&_bdi]:[text-align:left] max-sm:px-0 max-sm:pb-1 max-sm:font-medium max-sm:break-words';

/**
 * A row of a name and an amount: the amount beside the name, or under it when
 * the two don't fit. Both stay whole. The figure's cell takes `max-sm:ms-auto`.
 */
export const phonePair = 'max-sm:flex max-sm:h-auto max-sm:flex-wrap max-sm:items-center';
export const phonePairName = 'max-sm:min-w-[45%] max-sm:flex-1 max-sm:break-words';

interface FigureCellProps {
  /** The column's name, written beside the figure on a phone. */
  label: string;
  /** Nothing to show: the line is left out on a phone. */
  empty?: boolean;
  className?: string;
  /** `table-cell` in a table drawn with the kit's own parts, so a skin's table choice reaches it. */
  'data-slot'?: string;
  children?: ReactNode;
}

/** One figure. An amount too long for the line goes under its label, whole. */
export function FigureCell({ label, empty = false, className, 'data-slot': slot, children }: FigureCellProps) {
  return (
    <td
      data-slot={slot}
      className={cn(
        'px-4 text-end max-sm:flex max-sm:flex-wrap max-sm:items-baseline max-sm:justify-between max-sm:gap-x-3 max-sm:px-0',
        empty && 'max-sm:hidden',
        className
      )}
    >
      <span className="font-normal text-muted-foreground sm:hidden">{label}</span>
      <span className="max-sm:ms-auto">{children}</span>
    </td>
  );
}
