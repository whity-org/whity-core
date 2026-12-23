'use client';

/** Today's bookings, in the workspace's own day, for easy mode's Home and bookings page. */
import { useFetch } from '@/hooks/useFetch';
import { calendarApi, type CalendarBooking } from '@/lib/calendar/api';
import { safeTimeZone, toZonedIso, zonedDate, zonedInstant } from '@whity/features/datetime';

export interface EasyToday {
  /** By time, the earliest first. */
  bookings: CalendarBooking[];
  timeZone: string;
}

const LIVE = 'confirmed,requested,pending_payment';

export function useEasyToday(enabled: boolean) {
  return useFetch<EasyToday | null>(async () => {
    if (!enabled) return null;
    const settings = await calendarApi.settings();
    const timeZone = safeTimeZone(settings.time_zone);
    const day = zonedDate(timeZone);
    const from = zonedInstant(day, 0, timeZone);
    const to = zonedInstant(day, 24 * 60, timeZone);
    const all = await calendarApi.bookings({ from: toZonedIso(from, timeZone), to: toZonedIso(to, timeZone), status: LIVE });
    // One that began yesterday and runs into today is yesterday's.
    const bookings = all
      .filter((booking) => Date.parse(booking.starts_at) >= from.getTime())
      .sort((a, b) => Date.parse(a.starts_at) - Date.parse(b.starts_at));
    return { bookings, timeZone };
  }, [enabled]);
}

/** Still to come, and nobody has said they are here or not coming. */
export function isAhead(booking: CalendarBooking, now: number): boolean {
  return booking.status === 'confirmed' && !booking.attendance && !booking.checked_in_at && Date.parse(booking.ends_at) > now;
}
