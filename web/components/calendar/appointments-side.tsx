'use client';

/**
 * The column beside the calendar (design 3.3, `TplAppointments`): the
 * customers' requests waiting for an OK, and today at a glance.
 *
 * REQUESTS. A request is a time a customer asked for that staff accept first
 * (the service needs approval, or instant booking is off). Accept is the
 * request's main action; Suggest another time opens the booking with the
 * time picker, and the customer takes the new time from their link. Neither
 * can be undone through the API, but neither loses anything: an accepted
 * booking can still be moved or cancelled.
 *
 * TODAY. Booked, checked in, open requests and the reminders sent today, for
 * the branch shown. Reminders are email in core; another channel (WhatsApp)
 * is a plugin's.
 */

import { useState } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { calendarApi, timeChanged, type CalendarBooking, type CalendarService, type CalendarSettings, type CalendarStaff } from '@/lib/calendar/api';
import { useCalendarWords } from './use-calendar-words';

export interface RequestsCardProps {
  requests: CalendarBooking[];
  services: CalendarService[];
  staff: CalendarStaff[];
  timeZone: string;
  canChange: boolean;
  onSuggest: (booking: CalendarBooking) => void;
  onChanged: () => void;
}

export function RequestsCard({ requests, services, staff, timeZone, canChange, onSuggest, onChanged }: RequestsCardProps) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const dates = useDateDisplay({ timeZone });
  const { addToast } = useToast();
  const [busy, setBusy] = useState<number | null>(null);

  const accept = async (booking: CalendarBooking) => {
    setBusy(booking.id);
    try {
      await calendarApi.acceptBooking(booking.id, booking.starts_at);
      addToast(t('request.accepted', 'Booked for {name}', { name: booking.customer.name ?? '' }), 'success');
      onChanged();
    } catch (error) {
      addToast(words.errorText(error, t('request.acceptError', 'The request could not be accepted. Try again.')), 'error');
      if (timeChanged(error)) onChanged();
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card data-testid="calendar-requests">
      <CardHeader>
        <CardTitle>{t('request.title', 'Requests')}</CardTitle>
        <CardDescription>{t('request.description', 'Customers asking for a time that needs your OK')}</CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {requests.length === 0 ? (
          <p className="text-sm text-muted-foreground" data-testid="calendar-requests-none">
            {t('request.none', 'No requests waiting.')}
          </p>
        ) : (
          requests.map((booking) => {
            const service = services.find((s) => s.id === booking.service_id);
            const person = staff.find((s) => s.profile_id === booking.profile_id);
            const name = booking.customer.name ?? t('booking.noName', 'No name given');
            return (
              <div key={booking.id} className="grid gap-2" data-testid={`calendar-request-${booking.id}`}>
                <div className="flex items-center gap-3">
                  <Avatar name={name} contactId={booking.contact_id} personId={booking.customer_profile_id} size={32} />
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-foreground">{name}</p>
                    <p className="text-sm text-muted-foreground">
                      {t('request.line', '{service} · {when} with {person}', {
                        service: words.serviceName(service),
                        when: dates.dateTime(booking.starts_at) ?? '—',
                        person: person?.display_name ?? '',
                      })}
                    </p>
                    {booking.suggested_at ? (
                      <p className="text-sm text-muted-foreground">{t('request.suggested', 'You suggested this time. Waiting for the customer.')}</p>
                    ) : null}
                  </div>
                </div>
                {canChange && (
                  <div className="flex flex-wrap gap-2">
                    <Button variant="outline" size="sm" onClick={() => onSuggest(booking)} data-testid={`calendar-request-suggest-${booking.id}`}>
                      {t('request.suggest', 'Suggest another time')}
                    </Button>
                    <Button
                      size="sm"
                      onClick={() => void accept(booking)}
                      loading={busy === booking.id}
                      data-testid={`calendar-request-accept-${booking.id}`}
                    >
                      {t('request.accept', 'Accept')}
                    </Button>
                  </div>
                )}
              </div>
            );
          })
        )}
      </CardContent>
    </Card>
  );
}

/**
 * Did they come? (WHIT-1427, design section 39 §4.1, AP.4): today's bookings
 * that started at least the grace minutes ago and nobody marked, each with
 * Came and Didn't come. A booking stays until someone answers. Both answers
 * can be changed on the booking, so neither asks first.
 */
export function DidTheyComeCard({
  unitId,
  reloadKey,
  timeZone,
  canChange,
  onChanged,
}: {
  unitId: number | null;
  reloadKey: number;
  timeZone: string;
  canChange: boolean;
  onChanged: () => void;
}) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const dates = useDateDisplay({ timeZone });
  const { addToast } = useToast();
  const [busy, setBusy] = useState<number | null>(null);
  const [answered, setAnswered] = useState<number[]>([]);
  const { data } = useFetch(() => calendarApi.unmarked({ unitId }), [unitId, reloadKey]);
  const waiting = (data ?? []).filter((b) => !answered.includes(b.id));
  if (waiting.length === 0) return null;

  const mark = async (booking: CalendarBooking, attendance: 'attended' | 'no_show') => {
    setBusy(booking.id);
    try {
      await calendarApi.markAttendance(booking.id, attendance);
      setAnswered((ids) => [...ids, booking.id]);
      addToast(
        attendance === 'attended'
          ? t('booking.cameToast', '{name} came', { name: booking.customer.name ?? '' })
          : t('booking.noShowToast', '{name} didn’t come', { name: booking.customer.name ?? '' }),
        'success'
      );
      onChanged();
    } catch (error) {
      addToast(words.errorText(error, t('booking.actError', 'That didn’t work. Try again.')), 'error');
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card data-testid="calendar-did-they-come">
      <CardHeader>
        <CardTitle>{t('attendance.title', 'Did they come?')}</CardTitle>
        <CardDescription>{t('attendance.description', 'Bookings that have started and nobody has marked yet')}</CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {waiting.map((booking) => {
          const name = booking.customer.name ?? t('booking.noName', 'No name given');
          return (
            <div key={booking.id} className="grid gap-2" data-testid={`calendar-unmarked-${booking.id}`}>
              <div className="flex items-center gap-3">
                <Avatar name={name} contactId={booking.contact_id} personId={booking.customer_profile_id} size={32} />
                <div className="min-w-0">
                  <p className="truncate text-sm font-semibold text-foreground">{name}</p>
                  <p className="text-sm text-muted-foreground">
                    <span dir="ltr" className="tabular-nums">{dates.time(booking.starts_at) ?? '—'}</span>
                    {booking.customer_flag
                      ? ` · ${t('flag.missed', 'Missed {misses} of the last {of}', { misses: booking.customer_flag.misses, of: booking.customer_flag.of })}`
                      : ''}
                  </p>
                </div>
              </div>
              {canChange && (
                <div className="flex flex-wrap gap-2">
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={() => void mark(booking, 'attended')}
                    loading={busy === booking.id}
                    data-testid={`calendar-unmarked-came-${booking.id}`}
                  >
                    {t('attendance.came', 'Came')}
                  </Button>
                  <Button
                    variant="outline"
                    size="sm"
                    onClick={() => void mark(booking, 'no_show')}
                    loading={busy === booking.id}
                    data-testid={`calendar-unmarked-no-show-${booking.id}`}
                  >
                    {t('booking.noShow', 'Didn’t come')}
                  </Button>
                </div>
              )}
            </div>
          );
        })}
      </CardContent>
    </Card>
  );
}

export function TodayCard({ unitId, reloadKey, settings }: { unitId: number | null; reloadKey: number; settings: CalendarSettings }) {
  const t = useTranslation('calendar');
  const { data, error } = useFetch(() => calendarApi.today({ unitId }), [unitId, reloadKey]);
  // WHIT-1417: every reminder, such as "24, 2".
  const hours = (settings.reminders ?? (settings.reminder_hours_before > 0 ? [settings.reminder_hours_before] : [])).join(', ');

  const rows: { label: string; value: string; testId: string }[] = data
    ? [
        { label: t('today.booked', 'Booked'), value: String(data.booked), testId: 'today-booked' },
        { label: t('today.checkedIn', 'Checked in'), value: String(data.checked_in), testId: 'today-checked-in' },
        { label: t('today.requests', 'Requests'), value: String(data.requests), testId: 'today-requests' },
        {
          label: t('today.reminders', 'Reminders'),
          value:
            hours !== ''
              ? t('today.remindersSent', '{n} sent · {hours} h before', { n: data.reminders_sent, hours })
              : t('today.remindersOff', 'Off'),
          testId: 'today-reminders',
        },
      ]
    : [];

  return (
    <Card data-testid="calendar-today-card">
      <CardHeader>
        <CardTitle>{t('today.title', 'Today')}</CardTitle>
      </CardHeader>
      <CardContent>
        {error ? (
          <p className="text-sm text-muted-foreground">{t('today.error', 'Today’s numbers could not be loaded.')}</p>
        ) : data === null ? (
          <Skeleton className="h-32 w-full rounded-control" />
        ) : (
          <dl className="divide-y divide-divider">
            {rows.map((row) => (
              <div key={row.testId} className="flex items-baseline justify-between gap-4 py-2" data-testid={row.testId}>
                <dt className="text-sm text-muted-foreground">{row.label}</dt>
                <dd className="text-end text-sm font-medium text-foreground tabular-nums">{row.value}</dd>
              </div>
            ))}
          </dl>
        )}
      </CardContent>
    </Card>
  );
}

/** How recent a failed check must be to be shown. */
const CHECKS_SHOWN_HOURS = 6;

/**
 * Calendars that could not be checked (WHIT-1440, design section 39 §5.4,
 * AP.17): when a person's Google or Microsoft calendar can't be read, booking
 * stays open, and the desk (everyone's) and the person (their own) see
 * "Couldn't check Amro Saleh's calendar in Google Calendar at 09:14". Shown by
 * name, never by id; gone once it has been read again for a few hours.
 */
export function CalendarChecksCard({ timeZone, reloadKey, className }: { timeZone: string; reloadKey: number; className?: string }) {
  const t = useTranslation('calendar');
  const dates = useDateDisplay({ timeZone });
  const { data } = useFetch(() => calendarApi.busyChecks(), [reloadKey]);
  const [since] = useState(() => Date.now() - CHECKS_SHOWN_HOURS * 3600 * 1000);
  const recent = (data ?? []).filter((check) => new Date(check.failed_at).getTime() >= since);
  if (recent.length === 0) return null;

  return (
    <Card className={className} data-testid="calendar-checks" role="status">
      <CardHeader>
        <CardTitle>{t('checks.title', 'Some calendars weren’t checked')}</CardTitle>
        <CardDescription>
          {t('checks.description', 'Booking stays open, so free times may include time these people are busy elsewhere.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-3">
        {recent.map((check) => (
          <div key={`${check.profile_id}-${check.source}`} className="flex items-center gap-3" data-testid={`calendar-check-${check.profile_id}`}>
            <Avatar name={check.name} personId={check.profile_id} size={32} />
            <p className="m-0 min-w-0 text-sm text-foreground">
              {check.source === 'external'
                ? t('checks.lineOutside', 'Couldn’t check {name}’s outside calendar at {time}', { name: check.name, time: dates.time(check.failed_at) ?? '—' })
                : t('checks.line', 'Couldn’t check {name}’s calendar in {source} at {time}', {
                    name: check.name,
                    source: check.source,
                    time: dates.time(check.failed_at) ?? '—',
                  })}
            </p>
          </div>
        ))}
      </CardContent>
    </Card>
  );
}
