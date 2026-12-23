'use client';

/** /calendar — the team's bookings and events (WHIT-944). The screen is `CalendarScreen`. In easy mode, today's bookings as a list. */

import { CalendarScreen } from '@/components/calendar/calendar-screen';
import { EasyBookings } from '@/components/easy/easy-bookings';
import { EasyOr } from '@/components/easy/easy-parts';

export default function CalendarPage() {
  return (
    <EasyOr easy={<EasyBookings />} unless={['date', 'share']}>
      <CalendarScreen />
    </EasyOr>
  );
}
