import type { ReactNode } from 'react';
import { Icon } from '@whity/ui/icon';

/** Nothing here, in one kind line: no box, no picture (WHIT-1816). */
export function QuietLine({ children, action }: { children: ReactNode; action?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-center gap-3 px-4 py-6" data-testid="inbox-nothing">
      <span className="grid size-9 shrink-0 place-items-center rounded-full bg-success-tint text-success-text">
        <Icon name="check" size={16} />
      </span>
      <p className="min-w-0 text-base text-foreground">{children}</p>
      {action}
    </div>
  );
}
