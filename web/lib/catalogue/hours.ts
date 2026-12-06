/**
 * Opening hours between the API and the editor (WHIT-1520): the API closes at
 * midnight as 00:00 and the editor shows it as 24:00. A range that closes at
 * or before it opens runs into the next day.
 */

import type { HoursRange, HoursWeek } from '@/lib/calendar/hours';
import { timeToMinute } from '@/lib/calendar/times';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import type { Hours, HoursRequest } from './api';

type Time = { opens: string; closes: string };

export interface HoursDate {
  key: number;
  date: string;
  times: HoursRange[];
  note: Record<string, string>;
}

export interface HoursDraft {
  week: HoursWeek;
  dates: HoursDate[];
}

const toRange = (t: Time): HoursRange => ({ start: t.opens, end: t.closes === '00:00' ? '24:00' : t.closes });
const toTime = (r: HoursRange): Time => ({ opens: r.start, closes: r.end === '24:00' ? '00:00' : r.end });

export function draftOf(own: Hours['own']): HoursDraft {
  const week: HoursWeek = { 1: [], 2: [], 3: [], 4: [], 5: [], 6: [], 7: [] };
  for (const row of own.weekly) week[row.weekday].push(toRange(row));
  for (const ranges of Object.values(week)) ranges.sort((a, b) => a.start.localeCompare(b.start));
  // @date-display-ignore: the value of a date field in the form, not a timestamp shown
  return { week, dates: own.dates.map((d, i) => ({ key: i, date: d.date, times: d.times.map(toRange), note: { ...(d.note ?? {}) } })) };
}

export function requestOf(draft: HoursDraft): Required<HoursRequest> {
  return {
    weekly: Object.entries(draft.week).flatMap(([day, ranges]) => ranges.map((r) => ({ weekday: Number(day), ...toTime(r) }))),
    dates: draft.dates.map((d) => {
      const note = cleanLocalizedText(d.note);
      // @date-display-ignore: the form's date on its way back to the API
      return { date: d.date, times: d.times.map(toTime), note: Object.keys(note).length === 0 ? null : note };
    }),
  };
}

/** Whether a range closes the next day. */
export function pastMidnight(range: HoursRange): boolean {
  const start = timeToMinute(range.start) ?? 0;
  const end = timeToMinute(range.end) ?? 0;
  return end <= start;
}
