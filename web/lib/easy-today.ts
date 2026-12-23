'use client';

/** One day's bookings, in the workspace's own day, for easy mode's Home and bookings page. */
import { useEffect, useState } from 'react';
import { useFetch } from '@/hooks/useFetch';
import { calendarApi, type CalendarBooking } from '@/lib/calendar/api';
import { safeTimeZone, toZonedIso, useDateDisplay, zonedDate, zonedInstant } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useCounted } from '@/lib/easy-words';

export interface EasyDay {
  /** By time, the earliest first. */
  bookings: CalendarBooking[];
  timeZone: string;
}

const LIVE = 'confirmed,requested,pending_payment';

/** `ahead` is how many days from today: 0 for today, 1 for tomorrow. */
export function useEasyDay(enabled: boolean, ahead = 0) {
  return useFetch<EasyDay | null>(async () => {
    if (!enabled) return null;
    const settings = await calendarApi.settings();
    const timeZone = safeTimeZone(settings.time_zone);
    const day = zonedDate(timeZone);
    const from = zonedInstant(day, ahead * 24 * 60, timeZone);
    const to = zonedInstant(day, (ahead + 1) * 24 * 60, timeZone);
    const all = await calendarApi.bookings({ from: toZonedIso(from, timeZone), to: toZonedIso(to, timeZone), status: LIVE });
    // One that began yesterday and runs into today is yesterday's.
    const bookings = all
      .filter((booking) => Date.parse(booking.starts_at) >= from.getTime())
      .sort((a, b) => Date.parse(a.starts_at) - Date.parse(b.starts_at));
    return { bookings, timeZone };
  }, [enabled, ahead]);
}

/**
 * Still to do today: not over yet, and nobody has said they came or didn't. A
 * request and an unpaid one count too, as they stand in the same list.
 */
export function isLeft(booking: CalendarBooking, now: number): boolean {
  return !booking.attendance && !booking.checked_in_at && !booking.finished_at && Date.parse(booking.ends_at) > now;
}

/**
 * What is left of today and which one is next, by one rule for Home and the
 * list, so their numbers always agree. `line` is null until the day is read.
 */
export function useDayLeft(day: EasyDay | null): { left: CalendarBooking[]; now: number; line: string | null } {
  const t = useTranslation('common');
  const counted = useCounted();
  const time = useDateDisplay({ timeZone: day?.timeZone });
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 60_000);
    return () => clearInterval(timer);
  }, []);
  const left = day?.bookings.filter((booking) => isLeft(booking, now)) ?? [];

  const line = (): string | null => {
    if (day === null) return null;
    if (day.bookings.length === 0) return t('easy.action.bookings.none', 'None today');
    if (left.length === 0) return t('easy.bookings.left.none', 'None left today');
    const n = left.length;
    const many = counted(n, {
      one: t('easy.bookings.left.one', '1 left today'),
      two: t('easy.bookings.left.two', '2 left today'),
      few: t('easy.bookings.left.few', '{n} left today', { n }),
      other: t('easy.bookings.left.other', '{n} left today', { n }),
    });
    const at = time.time(left[0].starts_at) ?? '';
    // One alone is not "the next" of anything.
    return n === 1
      ? t('easy.bookings.left.at', '{left}, at {time}', { left: many, time: at })
      : t('easy.bookings.left.next', '{left}, the next at {time}', { left: many, time: at });
  };
  return { left, now, line: line() };
}
