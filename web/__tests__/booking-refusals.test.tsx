/** #3480: why a booking, a plan or an event was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useCalendarWords } from '@/components/calendar/use-calendar-words';
import { useBookingWords } from '@/components/booking/use-booking-words';
import { CalendarRequestError } from '@/lib/calendar/api';
import { PublicBookingError } from '@/lib/booking/public-api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const staff = (code: string | null, status = 422, details: Record<string, unknown> = {}) =>
  renderHook(() => useCalendarWords()).result.current.errorText(
    new CalendarRequestError('Not saved', status, 'The server’s sentence', null, code, { code, ...details }),
    'Not saved'
  );
const customer = (code: string | null, max: number | null = null) =>
  renderHook(() => useBookingWords()).result.current.errorText(new PublicBookingError('The server’s sentence', 422, null, code, max), 'Try again');

beforeEach(() => {
  language = 'ar';
});

it('words a refusal for the team', () => {
  expect(staff('too_soon')).toBe('«This time is too soon to book. Pick a later one.»');
  expect(staff('services_many', 422, { max: 5 })).toBe('«One booking holds up to 5 services.»');
  expect(staff('not_known_yet')).toBe('The server’s sentence');
});

it('says a clash that isn’t about the time', () => {
  expect(staff('step_booked', 409)).toBe('«This step is already booked.»');
  expect(staff('meeting', 409)).toBe('«This is a meeting. Change its date, place or guests on the meeting itself.»');
  expect(staff('private_event', 403)).toBe('«This comes from the person’s own calendar. Only they can change it.»');
  expect(staff('time_changed', 409)).toBe('«The time changed. Look at it again.»');
  expect(staff(null, 409)).toBe('«That time was just taken. Pick another time.»');
});

it('leaves an English reader the server’s sentence', () => {
  language = 'en';
  expect(staff('too_soon')).toBe('The server’s sentence');
});

it('tells a customer why, instead of to try again', () => {
  expect(customer('too_far')).toBe('«This time is too far ahead to book. Pick an earlier one.»');
  expect(customer('services_many', 5)).toBe('«One booking holds up to 5 services.»');
  expect(customer('not_known_yet')).toBe('Try again');
});

it('has words for every code the calendar refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/calendar/use-calendar-words.ts'), 'utf8');
  // Said by the screen that asks, which also offers what to do next.
  const elsewhere = ['refund_outside', 'refund_failed', 'time_changed'];
  const missing: string[] = [];
  let seen = 0;
  for (const file of ['src/Core/Calendar/BookingService.php', 'src/Core/Calendar/TreatmentPlans.php', 'src/Api/CalendarApiHandler.php']) {
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    for (const [, code] of source.matchAll(/new CalendarRejectedException\(.*'code' => '([a-z_]+)'/g)) {
      seen++;
      if (!elsewhere.includes(code) && !words.includes(` ${code}: t('refused.`)) missing.push(code);
    }
  }
  expect(seen).toBeGreaterThan(50);
  expect(missing).toEqual([]);
});
