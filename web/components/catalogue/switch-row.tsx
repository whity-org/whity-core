'use client';

import { Switch } from '@whity/ui/switch';

/** A switch with its words beside it, the whole row pressable. */
export function SwitchRow({
  label,
  hint,
  checked,
  disabled,
  onChange,
  testId,
}: {
  label: string;
  hint?: string;
  checked: boolean;
  disabled?: boolean;
  onChange: (on: boolean) => void;
  testId?: string;
}) {
  return (
    <label className="flex min-h-10 cursor-pointer items-center justify-between gap-3">
      <span className="min-w-0 text-sm">
        <span className="block font-medium text-foreground">{label}</span>
        {hint && <span className="block text-muted-foreground">{hint}</span>}
      </span>
      <Switch checked={checked} disabled={disabled} aria-label={label} onCheckedChange={onChange} data-testid={testId} />
    </label>
  );
}
