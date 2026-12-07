/**
 * WHIT-1535: with no bot check this Whity's booking page refuses every booking
 * (WHIT-1298), so Calendar settings say so plainly and say where it is set up.
 * When the check is ready nothing extra is shown.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  usePathname: () => '/calendar/settings',
  useSearchParams: () => new URLSearchParams(),
}));

jest.mock('@/components/admin/admin-header', () => ({ AdminHeader: () => null }));
jest.mock('@/components/calendar/calendar-nav', () => ({ CalendarNav: () => null }));
jest.mock('@/components/calendar/booking-link', () => ({ BookingLinkCard: () => null }));
jest.mock('@/components/calendar/branch-zones', () => ({ BranchZonesCard: () => null }));
jest.mock('@/components/calendar/use-calendar-basics', () => ({
  useCalendarAccess: () => ({ loading: false, canManage: true }),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

let settings: Record<string, unknown> = {};
jest.mock('@/hooks/useFetch', () => ({
  useFetch: () => ({ data: settings, error: null, forbidden: false, refetch: jest.fn() }),
}));

import CalendarSettingsPage from '@/app/(protected)/calendar/settings/page';

function settingsWith(botCheckReady: boolean): Record<string, unknown> {
  return {
    booking_page_url: 'https://app.example.com/book/example-bakery',
    time_zone: 'Asia/Amman',
    booking_page_enabled: true,
    min_notice_minutes: 60,
    max_advance_days: 30,
    slot_step_minutes: 30,
    reminder_hours_before: 24,
    reminders: [24, 2],
    payment_hold_minutes: 15,
    week_start: '6',
    weekend_days: ['5', '6'],
    currency: 'JOD',
    deposits_connected: false,
    refunds_connected: false,
    bot_check_ready: botCheckReady,
  };
}

describe('Calendar settings and the bot check (WHIT-1535)', () => {
  it('says the booking page is shut until a bot check is set up, and where', () => {
    settings = settingsWith(false);
    render(<CalendarSettingsPage />);

    const alert = screen.getByTestId('calendar-settings-no-bot-check');
    expect(alert).toHaveTextContent('Your booking page won’t take bookings yet');
    expect(alert).toHaveTextContent('Settings, Public forms');
    expect(screen.getByTestId('calendar-settings-bot-check-link')).toHaveAttribute('href', '/admin/settings/public-forms');
  });

  it('shows nothing extra when the bot check is ready', () => {
    settings = settingsWith(true);
    render(<CalendarSettingsPage />);

    expect(screen.queryByTestId('calendar-settings-no-bot-check')).toBeNull();
  });
});
