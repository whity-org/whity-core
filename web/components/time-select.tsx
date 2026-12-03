'use client';

/**
 * A time of day chosen from a list, as the calendar offers them: `HH:MM`, 24
 * hours, Western digits. Use this rather than `<Input type="time">`, whose
 * picker reports "03:30 PM", which no server here takes.
 */

import { useId } from 'react';
import { FieldSelect } from '@/components/field-select';
import { timeOptions } from '@/lib/calendar/times';

const TIMES = timeOptions(15).map((value) => ({ value, label: value }));

export function TimeSelect({ label, value, onChange }: { label: string; value: string; onChange: (time: string) => void }) {
  const id = useId();
  return (
    <div className="flex w-32 flex-col gap-1">
      <label htmlFor={id} className="text-xs font-semibold text-foreground">
        {label}
      </label>
      <FieldSelect id={id} value={value} options={TIMES} onChange={onChange} />
    </div>
  );
}
