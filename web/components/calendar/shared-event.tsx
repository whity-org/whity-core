'use client';

/**
 * Shared calendars on the calendar screen (WHIT-1565, design section 49 §9):
 * an event's details beside it, and the dialog that adds, changes or deletes
 * one. A shared event belongs to the workspace's calendar or to a unit's; who
 * may post where comes from the server (`may_post`, `may_edit`). An event in a
 * category that closes is a closure: it must be all day, and it closes the day
 * for bookings, opening hours and working days.
 */

import { useMemo, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { FieldSelect } from '@/components/field-select';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Switch } from '@whity/ui/switch';
import { Textarea } from '@whity/ui/textarea';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { useFetch } from '@/hooks/useFetch';
import { labelInstant, parseDateKey } from '@/lib/calendar/layout';
import { timeOptions, timeToMinute } from '@/lib/calendar/times';
import {
  calendarsInLanguage,
  categoryColour,
  sharedApi,
  textOf,
  unitsInTreeOrder,
  type SharedCalendars,
  type SharedCategory,
  type SharedEvent,
} from '@/lib/calendar/shared';
import type { CalItem } from './time-grid';
import { useCalendarWords } from './use-calendar-words';

const STARTS = timeOptions(15);
const ENDS = timeOptions(15, true).slice(1);

/** The calendars a person sees and may post to, and the workspace's categories; null while loading or when they can't be read. */
export function useSharedCalendars(reloadKey = 0): { calendars: SharedCalendars | null; categories: SharedCategory[] } {
  const result = useFetch(async () => {
    try {
      const [calendars, categories] = await Promise.all([sharedApi.calendars(), sharedApi.categories()]);
      return { calendars, categories };
    } catch {
      // The calendar still works without shared calendars; the group is just not shown.
      return { calendars: null, categories: [] as SharedCategory[] };
    }
  }, [reloadKey]);
  const raw = result.data?.calendars ?? null;
  // Unit names in the reader's language (WHIT-1582).
  const language = useLanguageCode();
  const calendars = useMemo(() => (raw === null ? raw : calendarsInLanguage(raw, language)), [raw, language]);
  return { calendars, categories: result.data?.categories ?? [] };
}

/** "16 December 2026", or "16 – 18 December 2026", with the times when it has them. */
export function useSharedWhen(timeZone: string) {
  const t = useTranslation('calendar');
  const dates = useDateDisplay({ timeZone });
  return (event: SharedEvent): string => {
    const first = parseDateKey(event.start_date);
    const last = parseDateKey(event.end_date);
    if (first === null || last === null) return event.start_date;
    const from = dates.calendarLabel(labelInstant(first, timeZone), 'fullDate') ?? event.start_date;
    const to = dates.calendarLabel(labelInstant(last, timeZone), 'fullDate') ?? event.end_date;
    const days = event.start_date === event.end_date ? from : t('shared.days', '{from} to {to}', { from, to });
    return event.all_day ? days : t('shared.withTimes', '{days} · {start} – {end}', { days, start: event.start_time ?? '', end: event.end_time ?? '' });
  };
}

export function SharedEventDetails({
  item,
  timeZone,
  onClose,
  onEdit,
  inSheet = false,
}: {
  item: CalItem;
  timeZone: string;
  onClose: () => void;
  onEdit: () => void;
  /** Inside the phone's sheet (CV.11): full width, no card of its own. */
  inSheet?: boolean;
}) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const when = useSharedWhen(timeZone);
  const event = item.shared;
  if (event === undefined) return null;
  const notes = words.label(event.notes as Record<string, string>);
  return (
    <div
      role="dialog"
      aria-label={item.title}
      className={inSheet ? 'grid gap-3 text-base text-foreground' : 'grid w-[340px] gap-3 rounded-[14px] border border-border bg-card p-4 text-sm text-foreground shadow-float'}
      data-testid="shared-event-details"
      onPointerDown={(e) => e.stopPropagation()}
    >
      <div className="flex items-start gap-3">
        <span aria-hidden="true" className="mt-1.5 size-3 shrink-0 rounded-[3px]" style={{ background: item.colour }} />
        <h3 className="m-0 min-w-0 flex-1 text-lg leading-snug font-semibold">{item.title}</h3>
        <Button variant="ghost" size="icon-sm" aria-label={t('action.close', 'Close')} title={t('action.close', 'Close')} onClick={onClose}>
          <Icon name="close" />
        </Button>
      </div>
      <p className="m-0 flex items-start gap-3">
        <Icon name="clock" className="mt-[3px] text-muted-foreground" />
        <span>{when(event)}</span>
      </p>
      <p className="m-0 flex items-start gap-3">
        <Icon name="calendar" className="mt-[3px] text-muted-foreground" />
        <span>
          {item.where}
          <small className="block text-xs text-muted-foreground">
            {event.is_closure
              ? t('shared.closedBecause', '{category} · closed for bookings that day', { category: words.label(event.category.names as Record<string, string>) })
              : words.label(event.category.names as Record<string, string>)}
          </small>
        </span>
      </p>
      {event.is_closure && (
        <p className="m-0 flex items-start gap-3" data-testid="shared-closure-reach">
          <Icon name="lock" className="mt-[3px] text-muted-foreground" />
          <span>
            {event.ou === null
              ? t('shared.closesWorkspace', 'On the workspace calendar it closes the whole workspace, every unit included.')
              : t('shared.closesBelow', 'It closes {unit} and every unit below it.', { unit: event.ou.name })}
          </span>
        </p>
      )}
      {notes !== '' && <p className="m-0 whitespace-pre-line text-muted-foreground">{notes}</p>}
      {event.may_edit && (
        <div className="flex justify-end">
          <Button variant="outline" onClick={onEdit} data-testid="shared-event-edit">
            <Icon name="edit" />
            {t('shared.edit', 'Edit')}
          </Button>
        </div>
      )}
    </div>
  );
}

export interface SharedEventDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The event to change; null adds one. */
  event: SharedEvent | null;
  /** For a new event: the day, and the times when it came from a slot. */
  initial?: { date: string; start?: string; end?: string } | null;
  /** For a new event: the calendar to start on (`workspace` or a unit's id), when the person may post there. */
  initialCalendar?: string;
  calendars: SharedCalendars;
  categories: SharedCategory[];
  onSaved: (message: string) => void;
}

export function SharedEventDialog(props: SharedEventDialogProps) {
  return (
    <Dialog open={props.open} onOpenChange={props.onOpenChange}>
      {props.open && <SharedEventForm key={`${props.event?.id ?? 'new'}-${props.initial?.date ?? ''}-${props.initial?.start ?? ''}`} {...props} />}
    </Dialog>
  );
}

function SharedEventForm({ event, initial, initialCalendar, calendars, categories, onOpenChange, onSaved }: SharedEventDialogProps) {
  const t = useTranslation('calendar');
  const words = useCalendarWords();
  const { addToast } = useToast();
  const readOnly = event !== null && !event.may_edit;

  const postable = useMemo(
    () => [
      ...(calendars.workspace.may_post || event?.ou === null ? [{ value: 'workspace', label: t('shared.workspace', 'Workspace calendar') }] : []),
      // In tree order, indented under their parent, so a faculty's departments read as its own.
      ...unitsInTreeOrder(calendars.units)
        .filter(({ unit }) => unit.may_post || unit.id === event?.ou?.id)
        .map(({ unit, depth }) => ({ value: String(unit.id), label: `${' '.repeat(depth)}${unit.name}` })),
    ],
    [calendars, event, t]
  );
  const usable = categories.filter((c) => !c.archived || c.id === event?.category.id);

  const [calendar, setCalendar] = useState(
    event === null
      ? (postable.find((option) => option.value === initialCalendar)?.value ?? postable[0]?.value ?? 'workspace')
      : event.ou === null
        ? 'workspace'
        : String(event.ou.id)
  );
  const [categoryId, setCategoryId] = useState(String(event?.category.id ?? usable.find((c) => !c.closes)?.id ?? usable[0]?.id ?? ''));
  const [titleEn, setTitleEn] = useState(event?.titles.en ?? '');
  const [titleAr, setTitleAr] = useState(event?.titles.ar ?? '');
  const [notesEn, setNotesEn] = useState(event?.notes.en ?? '');
  const [notesAr, setNotesAr] = useState(event?.notes.ar ?? '');
  const [allDay, setAllDay] = useState(event?.all_day ?? (initial?.start === undefined));
  const [from, setFrom] = useState(event?.start_date ?? initial?.date ?? '');
  const [until, setUntil] = useState(event?.end_date ?? initial?.date ?? '');
  const [startTime, setStartTime] = useState(event?.start_time ?? initial?.start ?? '09:00');
  const [endTime, setEndTime] = useState(event?.end_time ?? initial?.end ?? '10:00');
  const [saving, setSaving] = useState(false);
  const [removing, setRemoving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const category = usable.find((c) => String(c.id) === categoryId) ?? null;
  const closes = category?.closes === true;
  const wholeDays = allDay || closes;

  const save = async () => {
    setProblem(null);
    if (titleEn.trim() === '' && titleAr.trim() === '') return setProblem(t('shared.needTitle', 'Give the event a title, in English or Arabic.'));
    if (category === null) return setProblem(t('shared.needCategory', 'Choose a category.'));
    if (from === '') return setProblem(t('shared.needDay', 'Choose the first day.'));
    const last = until === '' || until < from ? from : until;
    if (!wholeDays) {
      const start = timeToMinute(startTime);
      const end = timeToMinute(endTime);
      if (last === from && start !== null && end !== null && end <= start) return setProblem(t('shared.endAfterStart', 'The end must come after the start.'));
    }
    const body = {
      ou_id: calendar === 'workspace' ? null : Number(calendar),
      category_id: category.id,
      titles: textOf(titleEn, titleAr),
      notes: textOf(notesEn, notesAr),
      start_date: from,
      end_date: last,
      all_day: wholeDays,
      start_time: wholeDays ? null : startTime,
      end_time: wholeDays ? null : endTime,
    };
    setSaving(true);
    try {
      if (event === null) await sharedApi.createEvent(body);
      else await sharedApi.updateEvent(event.id, body);
      onSaved(event === null ? t('shared.added', 'Shared event added') : t('shared.saved', 'Shared event saved'));
      onOpenChange(false);
    } catch (error) {
      setProblem(words.errorText(error, t('shared.saveFailed', 'The shared event could not be saved. Try again.')));
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    if (event === null) return;
    setSaving(true);
    try {
      await sharedApi.deleteEvent(event.id);
      onSaved(t('shared.deleted', 'Shared event deleted'));
      onOpenChange(false);
    } catch (error) {
      addToast(words.errorText(error, t('shared.deleteFailed', 'The shared event could not be deleted. Try again.')), 'error');
    } finally {
      setSaving(false);
    }
  };

  const shownTitle = words.label((event?.titles ?? {}) as Record<string, string>);

  return (
    <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto" data-testid="shared-event-dialog">
      <DialogHeader>
        <DialogTitle>{event === null ? t('shared.new.title', 'Add a shared event') : readOnly ? shownTitle : t('shared.edit.title', 'Change shared event')}</DialogTitle>
        <DialogDescription>
          {readOnly
            ? t('shared.readOnly', 'Only people who may post to this calendar can change it.')
            : t('shared.description', 'Everyone who sees this calendar sees it. It is not busy time, except a closure, which closes the day for bookings.')}
        </DialogDescription>
      </DialogHeader>

      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          void save();
        }}
      >
        <fieldset disabled={readOnly || saving} className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1">
              <label htmlFor="shared-calendar" className="text-sm font-medium text-foreground">
                {t('shared.field.calendar', 'Calendar')}
              </label>
              <FieldSelect id="shared-calendar" value={calendar} onChange={setCalendar} options={postable} />
            </div>
            <div className="space-y-1">
              <label htmlFor="shared-category" className="text-sm font-medium text-foreground">
                {t('shared.field.category', 'Category')}
              </label>
              <FieldSelect
                id="shared-category"
                value={categoryId}
                onChange={setCategoryId}
                options={usable.map((c) => ({ value: String(c.id), label: words.label(c.names as Record<string, string>) }))}
              />
            </div>
          </div>
          {closes && (
            <p className="m-0 rounded-control bg-muted px-3 py-2 text-sm" data-testid="shared-closes-note">
              {t('shared.closesNote', 'This category closes the day: no bookings, the opening hours show closed, and it is not a working day.')}{' '}
              {calendar === 'workspace'
                ? t('shared.closesWorkspace', 'On the workspace calendar it closes the whole workspace, every unit included.')
                : t('shared.closesBelow', 'It closes {unit} and every unit below it.', {
                    unit: calendars.units.find((unit) => String(unit.id) === calendar)?.name ?? (event?.ou?.name ?? ''),
                  })}
            </p>
          )}

          <div className="grid gap-4 sm:grid-cols-2">
            <Input id="shared-title-en" label={t('shared.field.titleEn', 'Title in English')} maxLength={200} value={titleEn} onChange={(e) => setTitleEn(e.target.value)} dir="ltr" />
            <Input id="shared-title-ar" label={t('shared.field.titleAr', 'Title in Arabic')} maxLength={200} value={titleAr} onChange={(e) => setTitleAr(e.target.value)} dir="rtl" />
          </div>

          <label className="flex min-h-10 items-center justify-between gap-3">
            <span className="text-sm font-medium text-foreground">{t('event.field.allDay', 'All day')}</span>
            <Switch checked={wholeDays} disabled={closes} onCheckedChange={setAllDay} aria-label={t('event.field.allDay', 'All day')} />
          </label>

          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              id="shared-from"
              type="date"
              label={t('event.field.firstDay', 'First day')}
              value={from}
              onChange={(e) => {
                setFrom(e.target.value);
                if (until < e.target.value) setUntil(e.target.value);
              }}
            />
            <Input id="shared-until" type="date" label={t('event.field.lastDay', 'Last day')} value={until} min={from} onChange={(e) => setUntil(e.target.value)} />
          </div>

          {!wholeDays && (
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1">
                <label htmlFor="shared-start" className="text-sm font-medium text-foreground">
                  {t('shared.field.start', 'Starts on the first day')}
                </label>
                <FieldSelect id="shared-start" value={startTime} onChange={setStartTime} options={STARTS.map((v) => ({ value: v, label: v }))} />
              </div>
              <div className="space-y-1">
                <label htmlFor="shared-end" className="text-sm font-medium text-foreground">
                  {t('shared.field.end', 'Ends on the last day')}
                </label>
                <FieldSelect id="shared-end" value={endTime} onChange={setEndTime} options={ENDS.filter((v) => v !== '24:00').map((v) => ({ value: v, label: v }))} />
              </div>
            </div>
          )}

          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1">
              <label htmlFor="shared-notes-en" className="text-sm font-medium text-foreground">
                {t('shared.field.notesEn', 'Notes in English')}
              </label>
              <Textarea id="shared-notes-en" rows={3} maxLength={2000} value={notesEn} onChange={(e) => setNotesEn(e.target.value)} dir="ltr" />
            </div>
            <div className="space-y-1">
              <label htmlFor="shared-notes-ar" className="text-sm font-medium text-foreground">
                {t('shared.field.notesAr', 'Notes in Arabic')}
              </label>
              <Textarea id="shared-notes-ar" rows={3} maxLength={2000} value={notesAr} onChange={(e) => setNotesAr(e.target.value)} dir="rtl" />
            </div>
          </div>
        </fieldset>

        {problem && (
          <Alert variant="destructive" data-testid="shared-problem">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}

        <DialogFooter className="gap-2">
          {event !== null && !readOnly && (
            <Button type="button" variant="outline" className="sm:me-auto" onClick={() => setRemoving(true)} data-testid="shared-delete">
              {t('shared.delete', 'Delete')}
            </Button>
          )}
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={saving}>
            {readOnly ? t('action.close', 'Close') : t('action.cancel', 'Cancel')}
          </Button>
          {!readOnly && (
            <Button type="submit" loading={saving} data-testid="shared-save">
              {event === null ? t('shared.new.submit', 'Add shared event') : t('shared.edit.submit', 'Save')}
            </Button>
          )}
        </DialogFooter>
      </form>

      <ConfirmAction
        open={removing}
        onOpenChange={setRemoving}
        title={t('shared.deleteTitle', 'Delete “{title}”?', { title: shownTitle })}
        description={t('shared.deleteDescription', 'It disappears from this calendar for everyone who sees it. A closure stops closing the day. This can’t be undone.')}
        confirmLabel={t('shared.delete', 'Delete')}
        cancelLabel={t('shared.keep', 'Keep it')}
        variant="destructive"
        onConfirm={async () => {
          setRemoving(false);
          await remove();
        }}
      />
    </DialogContent>
  );
}

/** A category's colour swatch, for lists and the panel. */
export function CategorySwatch({ colour }: { colour: number }) {
  return <span aria-hidden="true" className="inline-block size-3 shrink-0 rounded-[3px]" style={{ background: categoryColour(colour) }} />;
}
