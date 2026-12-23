'use client';

/** One day's bookings, in the workspace's own day, for easy mode's Home and bookings page. */
import { useFetch } from '@/hooks/useFetch';
import { calendarApi, type CalendarBooking } from '@/lib/calendar/api';
import { safeTimeZone, toZonedIso, zonedDate, zonedInstant } from '@whity/features/datetime';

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

/** Still to come, and nobody has said they are here or not coming. */
export function isAhead(booking: CalendarBooking, now: number): boolean {
  return booking.status === 'confirmed' && !booking.attendance && !booking.checked_in_at && Date.parse(booking.ends_at) > now;
}
