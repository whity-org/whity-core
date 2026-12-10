'use client';

/**
 * The shared calendars as an agenda (WHIT-1582, design section 49 §9): one
 * month at a time, every calendar or just one (the workspace's or a unit's),
 * listed day by day. A multi-day event is listed once, under its first day.
 * Closures say what they close: the whole workspace, or the unit and every
 * unit below it. Choosing an event opens it; people who may post change it
 * there, and everyone else sees it read-only. The month and week views are the
 * calendar itself, opened on the same month with the same calendar shown.
 */

import { useMemo, useState } from 'react';
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useDateDisplay, zonedDate } from '@whity/features/datetime';
import { FieldSelect } from '@/components/field-select';
import { useFetch } from '@/hooks/useFetch';
import { addDays, addMonths, dateKey, labelInstant, parseDateKey, type CalendarDate } from '@/lib/calendar/layout';
import {
  agendaDays,
  categoryColour,
  closureReach,
  eventsInLanguage,
  sharedApi,
  unitsInTreeOrder,
  type SharedCalendars,
  type SharedCategory,
  type SharedEvent,
} from '@/lib/calendar/shared';
import { SharedEventDialog, useSharedWhen } from './shared-event';
import { useCalendarWords } from './use-calendar-words';

/** `all`, `workspace`, or a unit's id as text. */
export type AgendaCalendar = string;

export function SharedAgenda({
  calendars,
  categories,
  timeZone,
  onChanged,
}: {
  calendars: SharedCalendars;
  categories: SharedCategory[];
  timeZone: string;
  /** After an event was added, changed or deleted, so the closures list can follow. */
  onChanged: (message: string) => void;
}) {
  const t = useTranslation('calendar');
  const language = useLanguageCode();
  const words = useCalendarWords();
  const dates = useDateDisplay({ timeZone });
  const when = useSharedWhen(timeZone);
  const today = useMemo(() => zonedDate(timeZone), [timeZone]);
  const [month, setMonth] = useState<CalendarDate>({ year: today.year, month: today.month, day: 1 });
  const [calendar, setCalendar] = useState<AgendaCalendar>('all');
  const [reloadKey, setReloadKey] = useState(0);
  const [open, setOpen] = useState<SharedEvent | 'new' | null>(null);

  const from = dateKey(month);
  const to = dateKey(addDays(addMonths(month, 1), -1));
  const events = useFetch(
    async () => sharedApi.events(from, to, calendar === 'all' ? undefined : calendar),
    [from, to, calendar, reloadKey]
  );
  const days = useMemo(() => agendaDays(eventsInLanguage(events.data ?? [], language), from), [events.data, language, from]);

  const ordered = useMemo(() => unitsInTreeOrder(calendars.units), [calendars.units]);
  const options = [
    { value: 'all', label: t('agenda.all', 'All calendars') },
    { value: 'workspace', label: t('shared.workspace', 'Workspace calendar') },
    // Indented under their parent, so a faculty's departments read as its own.
    ...ordered.map(({ unit, depth }) => ({ value: String(unit.id), label: `${' '.repeat(depth)}${unit.name}` })),
  ];
  const mayPost = calendars.may_post && categories.length > 0;
  const monthTitle = dates.calendarLabel(labelInstant(month, timeZone), 'monthYear') ?? from;
  // The calendar opened on this month (or this week), showing the chosen calendar.
  const openIn = (view: 'month' | 'week') => {
    const day = month.year === today.year && month.month === today.month ? dateKey(today) : from;
    const shown = calendar === 'all' ? '' : `&calendar=${calendar === 'workspace' ? '0' : calendar}`;
    return `/calendar?date=${day}&view=${view}${shown}`;
  };

  return (
    <Card data-testid="shared-agenda">
      <CardHeader className="gap-3">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <CardTitle>{t('agenda.title', 'Agenda')}</CardTitle>
            <CardDescription>{t('agenda.hint', 'Everything on the shared calendars, day by day. Choose one calendar to see only its events.')}</CardDescription>
          </div>
          {mayPost && (
            <Button variant="outline" onClick={() => setOpen('new')} data-testid="shared-agenda-new">
              <Icon name="plus" />
              {t('panel.newShared', 'Add a shared event')}
            </Button>
          )}
        </div>
        <div className="flex flex-wrap items-end gap-3">
          <div className="w-full space-y-1 sm:w-72">
            <label htmlFor="shared-agenda-calendar" className="text-sm font-medium text-foreground">
              {t('shared.field.calendar', 'Calendar')}
            </label>
            <FieldSelect id="shared-agenda-calendar" value={calendar} onChange={setCalendar} options={options} />
          </div>
          <div className="flex items-center gap-1">
            <Button variant="outline" size="icon" aria-label={t('agenda.previous', 'Previous month')} title={t('agenda.previous', 'Previous month')} onClick={() => setMonth(addMonths(month, -1))}>
              <Icon name="chevron-left" />
            </Button>
            <Button variant="outline" onClick={() => setMonth({ year: today.year, month: today.month, day: 1 })}>
              {t('agenda.thisMonth', 'This month')}
            </Button>
            <Button variant="outline" size="icon" aria-label={t('agenda.next', 'Next month')} title={t('agenda.next', 'Next month')} onClick={() => setMonth(addMonths(month, 1))}>
              <Icon name="chevron-right" />
            </Button>
          </div>
          <h3 className="m-0 min-h-10 flex-1 content-center text-base font-semibold" aria-live="polite" data-testid="shared-agenda-month">
            {monthTitle}
          </h3>
          <div className="flex items-center gap-3 text-sm">
            <Link href={openIn('month')} className="text-primary underline-offset-4 hover:underline" data-testid="shared-agenda-month-view">
              {t('agenda.openMonth', 'Month view')}
            </Link>
            <Link href={openIn('week')} className="text-primary underline-offset-4 hover:underline" data-testid="shared-agenda-week-view">
              {t('agenda.openWeek', 'Week view')}
            </Link>
          </div>
        </div>
      </CardHeader>
      <CardContent className="p-0">
        {events.error ? (
          <p className="m-0 px-6 pb-4 text-sm text-muted-foreground">{t('agenda.error', 'The events could not be loaded.')}</p>
        ) : events.data === null ? (
          <Skeleton className="mx-6 mb-4 h-32" role="status" aria-busy="true" aria-label={t('agenda.loading', 'Loading the events')} />
        ) : days.length === 0 ? (
          <div className="px-6 pb-4">
            <EmptyFirstTime icon="calendar" title={t('agenda.empty', 'Nothing on this month')} description={t('agenda.emptyHint', 'Events added to the shared calendars appear here.')} />
          </div>
        ) : (
          <ol className="m-0 list-none p-0" data-testid="shared-agenda-days">
            {days.map(({ day, events: list }) => {
              const date = parseDateKey(day);
              return (
                <li key={day} className="border-t border-divider px-6 py-3" data-testid="shared-agenda-day">
                  <h4 className="m-0 mb-2 text-sm font-semibold text-muted-foreground">
                    {date === null ? day : (dates.calendarLabel(labelInstant(date, timeZone), 'fullDate') ?? day)}
                  </h4>
                  <ul className="m-0 grid list-none gap-1 p-0">
                    {list.map((event) => (
                      <li key={event.id}>
                        <button
                          type="button"
                          onClick={() => setOpen(event)}
                          className="flex w-full items-start gap-3 rounded-control px-2 py-2 text-start outline-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                          style={{ borderInlineStart: `4px solid ${categoryColour(event.category.colour)}` }}
                          data-testid="shared-agenda-event"
                        >
                          <span className="min-w-0 flex-1">
                            <span className="block font-medium">{words.label(event.titles as Record<string, string>)}</span>
                            <small className="block text-xs text-muted-foreground">
                              {when(event)} · {words.label(event.category.names as Record<string, string>)} · {event.ou?.name ?? t('shared.workspace', 'Workspace calendar')}
                            </small>
                            {event.is_closure && <ClosureLine event={event} />}
                          </span>
                          {!event.may_edit && <Icon name="lock" className="mt-1 text-muted-foreground" aria-hidden="true" />}
                        </button>
                      </li>
                    ))}
                  </ul>
                </li>
              );
            })}
          </ol>
        )}
      </CardContent>
      <SharedEventDialog
        open={open !== null}
        onOpenChange={(next) => !next && setOpen(null)}
        event={open === 'new' || open === null ? null : open}
        initial={open === 'new' ? { date: month.year === today.year && month.month === today.month ? dateKey(today) : from } : null}
        initialCalendar={open === 'new' && calendar !== 'all' ? calendar : undefined}
        calendars={calendars}
        categories={categories}
        onSaved={(message) => {
          setReloadKey((k) => k + 1);
          onChanged(message);
        }}
      />
    </Card>
  );
}

/** "Closed · also closes every unit below", or "Closed · closes the whole workspace". */
export function ClosureLine({ event }: { event: Pick<SharedEvent, 'ou'> }) {
  const t = useTranslation('calendar');
  return (
    <small className="mt-0.5 flex items-center gap-1 text-xs font-medium text-foreground" data-testid="shared-closure-reach">
      <Icon name="lock" className="size-3" aria-hidden="true" />
      {closureReach(event) === 'workspace'
        ? t('shared.closesWorkspaceShort', 'Closed · closes the whole workspace, every unit included')
        : t('shared.closesBelowShort', 'Closed · also closes every unit below this one')}
    </small>
  );
}
