'use client';

import type { ReactNode } from 'react';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { cn } from '@whity/ui/utils';

/**
 * A label, its control and one line under it: the hint, or what is wrong. A
 * `group` has a button in it, which keeps its own words as its name.
 */
export function Field({
  id,
  label,
  hint,
  error,
  group = false,
  children,
}: {
  id: string;
  label: string;
  hint: string;
  error?: string;
  group?: boolean;
  children: ReactNode;
}) {
  const named = group ? { role: 'group', 'aria-labelledby': `${id}-label` } : {};
  return (
    <div className="grid content-start gap-1.5" {...named}>
      {group ? (
        <span id={`${id}-label`} className="text-sm font-medium">
          {label}
        </span>
      ) : (
        <label htmlFor={id} className="text-sm font-medium">
          {label}
        </label>
      )}
      {children}
      <p id={`${id}-hint`} className={cn('text-xs', error ? 'text-error-text' : 'text-muted-foreground')}>
        {error ?? hint}
      </p>
    </div>
  );
}

/** One of a few, in a select. */
export function Choice<T extends string>({
  id,
  label,
  value,
  options,
  disabled,
  placeholder,
  error,
  onChange,
}: {
  id: string;
  label: string;
  /** Null while nothing is chosen. */
  value: T | null;
  options: readonly (readonly [T, string])[];
  disabled: boolean;
  placeholder?: string;
  error?: string;
  onChange: (value: T) => void;
}) {
  return (
    <div className="grid content-start gap-1.5">
      <label htmlFor={id} className="text-sm font-medium">
        {label}
      </label>
      <Select value={value ?? ''} onValueChange={(next) => onChange(next as T)} disabled={disabled}>
        <SelectTrigger id={id} className="w-full" aria-invalid={error !== undefined} aria-describedby={error === undefined ? undefined : `${id}-error`}>
          <SelectValue placeholder={placeholder} />
        </SelectTrigger>
        <SelectContent>
          {options.map(([option, text]) => (
            <SelectItem key={option} value={option}>
              {text}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
      {error !== undefined && (
        <p id={`${id}-error`} className="text-xs text-error-text">
          {error}
        </p>
      )}
    </div>
  );
}
