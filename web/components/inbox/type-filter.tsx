'use client';

/**
 * The Inbox's one filter (WHIT-1816): "All types" opens a list of only the
 * kinds the list has, each with its count. A chosen kind takes the button's
 * place as a chip with a cross. A phone has no room for that beside the tabs:
 * there the button is an icon, and the chip stands on a line of its own.
 */

import { Icon } from '@whity/ui/icon';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import { kindIcon, useKindName, type InboxType } from './inbox-kinds';

const ALL = 'all';

export function TypeFilter({ types, value, onChange, className }: { types: InboxType[]; value: string | null; onChange: (key: string | null) => void; className?: string }) {
  const t = useTranslation('documents');
  const kindName = useKindName();
  const chosen = value === null ? null : (types.find((type) => type.key === value) ?? { key: value, label: '', count: 0 });
  // One kind is no choice.
  if (chosen === null && types.length < 2) return null;

  // The biggest first, then by name as the person reads it.
  const ordered = [...types].sort((one, other) => other.count - one.count || kindName(one).localeCompare(kindName(other)));
  const total = types.reduce((sum, type) => sum + type.count, 0);
  const all = t('inbox.types.all', 'All types');
  const part = 'inline-flex h-10 items-center gap-2 outline-none focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11';

  return (
    <div
      className={cn(
        'inline-flex min-w-0 shrink-0 items-center rounded-control border text-sm font-medium',
        chosen === null ? 'border-transparent text-foreground hover:bg-muted' : 'border-transparent bg-primary-tint text-primary-tint-foreground',
        chosen === null ? '' : 'max-sm:order-last max-sm:col-span-3 max-sm:mx-2 max-sm:my-2 max-sm:justify-self-start',
        className
      )}
    >
      <DropdownMenu>
        <DropdownMenuTrigger
          className={cn(part, 'min-w-0 rounded-control ps-3', chosen === null ? 'pe-3 max-sm:w-11 max-sm:justify-center max-sm:px-0' : 'pe-1')}
          aria-label={t('inbox.types.label', 'Type: {name}', { name: chosen === null ? all : kindName(chosen) })}
          data-testid="inbox-types"
        >
          <Icon name={chosen === null ? 'filter' : kindIcon(chosen.key)} size={16} />
          <span className={cn('truncate', chosen === null && 'max-sm:hidden')}>{chosen === null ? all : kindName(chosen)}</span>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" className="min-w-64">
          <DropdownMenuRadioGroup value={value ?? ALL} onValueChange={(key) => onChange(key === ALL ? null : key)}>
            {/* A chosen kind's counts are still the whole list's, so this stays its total. */}
            {[{ key: ALL, label: all, count: total }, ...ordered].map((type) => (
              <DropdownMenuRadioItem key={type.key} value={type.key} className="min-h-10 max-sm:min-h-11">
                <Icon name={type.key === ALL ? 'inbox' : kindIcon(type.key)} size={16} />
                <span className="flex-1">{type.key === ALL ? all : kindName(type)}</span>
                <span className="text-muted-foreground tabular-nums">{type.count}</span>
              </DropdownMenuRadioItem>
            ))}
          </DropdownMenuRadioGroup>
        </DropdownMenuContent>
      </DropdownMenu>
      {chosen !== null && (
        <button
          type="button"
          onClick={() => onChange(null)}
          aria-label={t('inbox.types.clear', 'Show all types')}
          className={cn(part, 'w-10 justify-center rounded-control max-sm:w-11')}
          data-testid="inbox-types-clear"
        >
          <Icon name="close" size={16} />
        </button>
      )}
    </div>
  );
}
