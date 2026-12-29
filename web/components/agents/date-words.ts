'use client';

import { useCallback } from 'react';
import { useDateDisplay } from '@whity/features/datetime';

/** A date an agent sent, as this workspace writes dates; null for anything else. */
export type DateWords = (value: string) => string | null;

const DAY = /^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)(Z|[+-]\d{2}:?\d{2})?)?$/;

/** Kept on one line. */
const whole = (text: string): string => text.replace(/ /g, '\u00a0');

/**
 * Only a value that is a date and nothing else, so a number like INV-2026-01-02
 * stays. A time without a zone keeps the hour that was sent: no one says whose
 * it is, and what is approved must not read as another time. Where the
 * workspace hides dates the value shows as sent, as it is what will be saved.
 */
export function useDateWords(): DateWords {
  const { date, dateTime } = useDateDisplay();
  return useCallback(
    (value: string) => {
      const [, day, time, zone] = DAY.exec(value.trim()) ?? [];
      if (day === undefined) return null;
      const real = new Date(`${day}T00:00:00Z`);
      if (Number.isNaN(real.getTime()) || real.toISOString().slice(0, 10) !== day) return null;
      const said = zone !== undefined ? dateTime(value.trim()) : date(day);
      return said === null ? null : whole(time !== undefined && zone === undefined ? `${said} ${time}` : said);
    },
    [date, dateTime],
  );
}
