'use client';

/**
 * When the shop, one branch or one item is open (design section 45 §6.5): an
 * ordinary week, then the days that differ, such as a holiday. With nothing
 * set the shop is always open, and a branch or an item keeps the shop's hours.
 */

import { useState } from 'react';
import Link from 'next/link';
import { WeeklyHoursFields } from '@/components/calendar/weekly-hours-fields';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { weekOrder } from '@/lib/calendar/hours';
import { isoWeekdayOf, labelInstant, parseDateKey } from '@/lib/calendar/layout';
import { timeOptions } from '@/lib/calendar/times';
import { catalogueApi, type Hours } from '@/lib/catalogue/api';
import { draftOf, pastMidnight, requestOf, type HoursDate } from '@/lib/catalogue/hours';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { SaveBar } from '@whity/ui/save-bar';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Field } from './bits';
import { WordsInput } from './fields';
import { SwitchRow } from './switch-row';
import { useCatalogueErrorText } from './use-catalogue-refusal';

type Subject = 'workspace' | 'ou' | 'listing';

export function HoursEditor({ type, id, weekStart, canWrite }: { type: Subject; id: number; weekStart: string; canWrite: boolean }) {
  const t = useTranslation('admin');
  const hours = useFetch(() => catalogueApi.hours(type, id), [type, id]);
  if (hours.error) {
    return <LoadProblem forbidden={hours.forbidden} message={t('catalogue.hours.loadError', 'The opening hours could not be loaded.')} onRetry={hours.refetch} area={t('catalogue.hours.area', 'opening hours')} />;
  }
  if (hours.data === null || hours.data.subject_id !== id || hours.data.subject_type !== type) return <Skeleton className="h-96 w-full" />;
  return <Form key={`${type}-${id}`} loaded={hours.data} type={type} id={id} weekStart={weekStart} canWrite={canWrite} />;
}

function Form({ loaded, type, id, weekStart, canWrite }: { loaded: Hours; type: Subject; id: number; weekStart: string; canWrite: boolean }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const { addToast } = useToast();
  const [hours, setHours] = useState(loaded);
  const [draft, setDraft] = useState(() => draftOf(loaded.own));
  const [nextKey, setNextKey] = useState(-1);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const dirty = JSON.stringify(requestOf(draft)) !== JSON.stringify(requestOf(draftOf(hours.own)));
  const nothing = Object.values(draft.week).every((ranges) => ranges.length === 0);
  const late = [...Object.values(draft.week).flat(), ...draft.dates.flatMap((d) => d.times)].some(pastMidnight);

  const save = async () => {
    if (draft.dates.some((d) => d.date === '')) return setProblem(t('catalogue.hours.needsDay', 'Choose the day of every date that differs, or remove it.'));
    setSaving(true);
    setProblem(null);
    try {
      const next = await catalogueApi.saveHours(type, id, requestOf(draft));
      setHours(next);
      setDraft(draftOf(next.own));
      addToast(t('catalogue.hours.saved', 'Opening hours saved'), 'success');
    } catch (e) {
      setProblem(catalogueErrorText(e));
    } finally {
      setSaving(false);
    }
  };

  const changeDate = (key: number, patch: Partial<HoursDate>) => setDraft((d) => ({ ...d, dates: d.dates.map((x) => (x.key === key ? { ...x, ...patch } : x)) }));

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader>
          <CardTitle>{t('catalogue.hours.week', 'An ordinary week')}</CardTitle>
          {hours.in_force.is_set && (
            <CardDescription>
              <OpenNow hours={hours} />
            </CardDescription>
          )}
        </CardHeader>
        <CardContent className="space-y-3">
          {nothing && draft.dates.length === 0 ? (
            // Seven closed days would say the opposite of what no hours means.
            <>
              <p className="m-0 text-sm text-muted-foreground" data-testid="hours-none">
                {type === 'workspace' ? t('catalogue.hours.always', 'With no hours set, you are always open.') : t('catalogue.hours.shops', 'With no hours of its own, it keeps the shop’s.')}
              </p>
              {canWrite && (
                <Button variant="outline" data-testid="hours-set" onClick={() => setDraft((d) => ({ ...d, week: Object.fromEntries([1, 2, 3, 4, 5, 6, 7].map((day) => [day, [{ start: '09:00', end: '17:00' }]])) }))}>
                  <Icon name="clock" />
                  {t('catalogue.hours.set', 'Set the hours')}
                </Button>
              )}
            </>
          ) : (
            <WeeklyHoursFields idPrefix="menu-hours" week={draft.week} order={weekOrder(isoWeekdayOf(weekStart))} disabled={!canWrite} onChange={(week) => setDraft((d) => ({ ...d, week }))} withDayToggles />
          )}
          {late && <p className="m-0 text-sm text-muted-foreground">{t('catalogue.hours.late', 'A closing time before the opening time is the next morning.')}</p>}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('catalogue.hours.dates', 'Days that differ')}</CardTitle>
          <CardDescription>{t('catalogue.hours.datesHint', 'A holiday, or a day with other hours. Customers see the reason when you give one.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-3">
          {draft.dates.map((row, i) => (
            <DateRow key={row.key} index={i} row={row} disabled={!canWrite} onChange={(patch) => changeDate(row.key, patch)} onRemove={() => setDraft((d) => ({ ...d, dates: d.dates.filter((x) => x.key !== row.key) }))} />
          ))}
          {canWrite && (
            <Button
              variant="outline"
              data-testid="hours-add-date"
              onClick={() => {
                setDraft((d) => ({ ...d, dates: [...d.dates, { key: nextKey, date: '', times: [], note: {} }] }));
                setNextKey((k) => k - 1);
              }}
            >
              <Icon name="plus" />
              {t('catalogue.hours.addDate', 'Add a day')}
            </Button>
          )}
          {!canWrite && draft.dates.length === 0 && <p className="m-0 text-sm text-muted-foreground">{t('catalogue.hours.noDates', 'None')}</p>}
        </CardContent>
      </Card>

      <FromTheCalendar hours={hours} />

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <SaveBar
        dirty={dirty}
        summary={t('catalogue.hours.changed', 'Opening hours changed')}
        discardLabel={t('catalogue.discard', 'Discard')}
        saveLabel={t('catalogue.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft(draftOf(hours.own));
          setProblem(null);
        }}
        onSave={() => void save()}
      />
    </div>
  );
}

/**
 * WHIT-1565 (section 49 §5): the days the shared calendars close here, so
 * nobody types the same holiday twice. They are closed in the hours in force,
 * over anything typed for that day; each links to its day in the calendar.
 */
function FromTheCalendar({ hours }: { hours: Hours }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const zone = hours.in_force.time_zone;
  const dates = useDateDisplay({ timeZone: zone });
  const closures = hours.closures ?? [];
  if (closures.length === 0) return null;
  const label = (titles: { en?: string; ar?: string }) => (language === 'ar' ? titles.ar : titles.en) ?? titles.en ?? titles.ar ?? '';
  const day = (key: string) => {
    const date = parseDateKey(key);
    return date === null ? key : (dates.calendarLabel(labelInstant(date, zone), 'fullDate') ?? key);
  };
  return (
    <Card data-testid="hours-from-calendar">
      <CardHeader>
        <CardTitle>{t('catalogue.hours.fromCalendar', 'From the calendar')}</CardTitle>
        <CardDescription>
          {hours.in_force.is_set
            ? t('catalogue.hours.fromCalendarHint', 'Closures in the shared calendars. These days are closed whatever the hours say; change them in the calendar.')
            : t('catalogue.hours.fromCalendarUnset', 'Closures in the shared calendars. They close these days once opening hours are set.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="p-0">
        <ul className="m-0 list-none p-0">
          {closures.map((closure) => (
            <li key={`${closure.date}-${closure.event_id}`} className="flex min-h-12 items-center gap-3 border-t border-divider px-6 py-2" data-testid="hours-closure">
              <Icon name="calendar" className="text-muted-foreground" />
              <span className="min-w-0 flex-1">
                <span className="block truncate">{label(closure.titles)}</span>
                <small className="block text-xs text-muted-foreground">{day(closure.date)}</small>
              </span>
              <Link
                // @date-display-ignore: a calendar day in a link's address, not a date shown to the reader
                href={`/calendar?date=${closure.date}`}
                className="text-sm text-link underline-offset-4 hover:underline"
              >
                {t('catalogue.hours.openInCalendar', 'Open in the calendar')}
              </Link>
            </li>
          ))}
        </ul>
      </CardContent>
    </Card>
  );
}

/** "Open now, until 21:00", in the shop's own time. */
function OpenNow({ hours }: { hours: Hours }) {
  const t = useTranslation('admin');
  const now = hours.in_force;
  const dates = useDateDisplay({ timeZone: now.time_zone });
  // Null with no next change, and when the workspace hides dates and times.
  const time = now.closes_at && dates.time(now.closes_at);
  const when = now.opens_at && dates.dateTime(now.opens_at);
  if (now.open_now) return time ? t('catalogue.hours.openUntil', 'Open now, until {time}', { time }) : t('catalogue.hours.open', 'Open now');
  return when ? t('catalogue.hours.closedUntil', 'Closed now, opens {when}', { when }) : t('catalogue.hours.closed', 'Closed now');
}

const STARTS = timeOptions(15).map((v) => ({ value: v, label: v }));
const ENDS = timeOptions(15, true).map((v) => ({ value: v, label: v }));

function DateRow({ index, row, disabled, onChange, onRemove }: { index: number; row: HoursDate; disabled: boolean; onChange: (patch: Partial<HoursDate>) => void; onRemove: () => void }) {
  const t = useTranslation('admin');
  const id = `hours-date-${index}`;
  const setTime = (i: number, patch: { start?: string; end?: string }) => onChange({ times: row.times.map((r, at) => (at === i ? { ...r, ...patch } : r)) });
  return (
    <div className="grid gap-3 rounded-card border border-border p-3" data-testid={id}>
      <div className="flex flex-wrap items-end gap-x-6 gap-y-3">
        <div className="w-44">
          {/* @date-display-ignore: the value of a date field being edited, not a timestamp shown */}
          <Input id={`${id}-day`} type="date" label={t('catalogue.hours.day', 'Day')} value={row.date} disabled={disabled} onChange={(e) => onChange({ date: e.target.value })} />
        </div>
        <SwitchRow label={t('catalogue.hours.openThatDay', 'Open that day')} checked={row.times.length > 0} disabled={disabled} onChange={(on) => onChange({ times: on ? [{ start: '09:00', end: '17:00' }] : [] })} />
        {row.times.map((range, i) => (
          <div key={i} className="flex items-end gap-2">
            <div className="w-28">
              <Field id={`${id}-${i}-start`} label={t('catalogue.hours.from', 'From')}>
                <FieldSelect id={`${id}-${i}-start`} value={range.start} disabled={disabled} onChange={(start) => setTime(i, { start })} options={STARTS} />
              </Field>
            </div>
            <div className="w-28">
              <Field id={`${id}-${i}-end`} label={t('catalogue.hours.until', 'Until')}>
                <FieldSelect id={`${id}-${i}-end`} value={range.end} disabled={disabled} onChange={(end) => setTime(i, { end })} options={ENDS} />
              </Field>
            </div>
          </div>
        ))}
        {!disabled && (
          <Button type="button" variant="ghost" size="icon" className="ms-auto" aria-label={t('catalogue.hours.removeDay', 'Remove this day')} onClick={onRemove}>
            <Icon name="delete" />
          </Button>
        )}
      </div>
      <WordsInput id={`${id}-note`} label={t('catalogue.hours.why', 'Why (optional)')} value={row.note} disabled={disabled} onChange={(note) => onChange({ note: note as Record<string, string> })} />
    </div>
  );
}
