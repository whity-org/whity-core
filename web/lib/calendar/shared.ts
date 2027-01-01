/**
 * Shared calendars as the web uses them (WHIT-1565, design section 49): the
 * workspace's calendar and each unit's, their categories, and closures. The
 * grid draws shared events as items of their own kind: never busy time, in
 * the category's colour, with the category's name written beside the title
 * so colour is never the only signal (CV.4).
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { toZonedIso, zonedInstant } from '@whity/features/datetime';
import { CalendarRequestError } from './api';
import { seriesColour } from './colours';
import { addDays, parseDateKey } from './layout';
import { ForbiddenError } from '@/lib/forbidden';
import { localizedText } from '@whity/ui/localized-text';
import type { CalItem } from '@/components/calendar/time-grid';

type Schemas = components['schemas'];

export type SharedEvent = Schemas['SharedCalendarEvent'];
export type SharedEventRequest = Schemas['SharedCalendarEventRequest'];
export type SharedEventUpdate = Schemas['SharedCalendarEventUpdateRequest'];
export type SharedCategory = Schemas['SharedCalendarCategory'];
export type SharedCategoryRequest = Schemas['SharedCalendarCategoryRequest'];
export type SharedCategoryUpdate = Schemas['SharedCalendarCategoryUpdateRequest'];
export type SharedCalendars = Schemas['SharedCalendarList'];
export type SharedText = Schemas['SharedCalendarText'];

/** The workspace calendar's id in the panel's ticks (`hidden_calendars`); units use their own ids. */
export const WORKSPACE_CALENDAR = 0;

/** How many colours a category can take (the categorical series, CV.4). */
export const CATEGORY_COLOURS = 6;

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function refused(result: Result, fallback: string): CalendarRequestError {
  const error = result.error as { error?: unknown; details?: Record<string, unknown> | null } | null | undefined;
  const details = error?.details ?? {};
  return new CalendarRequestError(
    fallback,
    result.response.status,
    typeof error?.error === 'string' && error.error !== '' ? error.error : null,
    null,
    typeof details.code === 'string' ? details.code : null,
    details
  );
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw refused(result, fallback);
  return (result.data as { data: T }).data;
}

export const sharedApi = {
  calendars: async () => read<SharedCalendars>(await api.GET('/api/v1/calendar/shared/calendars'), 'The shared calendars could not be loaded'),
  /** Events between two days, both included (at most 400 days); `calendar` keeps one: `workspace` or a unit's id. */
  events: async (from: string, to: string, calendar?: string) =>
    read<SharedEvent[]>(
      await api.GET('/api/v1/calendar/shared/events', { params: { query: (calendar === undefined ? { from, to } : { from, to, calendar }) as never } }),
      'The shared events could not be loaded'
    ),
  createEvent: async (body: SharedEventRequest) =>
    send<SharedEvent>(await api.POST('/api/v1/calendar/shared/events', { body }), 'The shared event could not be saved'),
  updateEvent: async (id: number, body: SharedEventUpdate) =>
    send<SharedEvent>(await api.PATCH('/api/v1/calendar/shared/events/{id}', { params: { path: { id } }, body }), 'The shared event could not be saved'),
  deleteEvent: async (id: number) => {
    const result = await api.DELETE('/api/v1/calendar/shared/events/{id}', { params: { path: { id } } });
    if (!result.response.ok) throw refused(result, 'The shared event could not be deleted');
  },
  categories: async () => read<SharedCategory[]>(await api.GET('/api/v1/calendar/shared/categories'), 'The categories could not be loaded'),
  createCategory: async (body: SharedCategoryRequest) =>
    send<SharedCategory>(await api.POST('/api/v1/calendar/shared/categories', { body }), 'The category could not be saved'),
  updateCategory: async (id: number, body: SharedCategoryUpdate) =>
    send<SharedCategory>(await api.PATCH('/api/v1/calendar/shared/categories/{id}', { params: { path: { id } }, body }), 'The category could not be saved'),
};

/** A category's colour as a CSS value; out-of-range colours fall back to the first. */
export function categoryColour(colour: number): string {
  const n = Number.isInteger(colour) && colour >= 1 && colour <= CATEGORY_COLOURS ? colour : 1;
  return seriesColour(n - 1);
}

/** Which calendar an event is in, as the panel's ticks count it. */
export function calendarOf(event: Pick<SharedEvent, 'ou'>): number {
  return event.ou?.id ?? WORKSPACE_CALENDAR;
}

export interface SharedItemContext {
  /** The zone the grid draws in; all-day events cover their dates there. */
  timeZone: string;
  hidden: Set<number>;
  search: string;
  label: (names: Record<string, string> | null | undefined) => string;
  words: {
    workspace: string;
    closed: string;
  };
}

/**
 * Shared events as grid items. All-day events run from midnight on their
 * first day to midnight after their last, in the grid's zone, so a date is the
 * same date wherever the unit is; timed ones keep their own instants.
 */
export function toSharedItems(events: readonly SharedEvent[], ctx: SharedItemContext): CalItem[] {
  const out: CalItem[] = [];
  const needle = ctx.search.trim().toLowerCase();
  for (const event of events) {
    if (ctx.hidden.has(calendarOf(event))) continue;
    let starts = event.starts_at;
    let ends = event.ends_at;
    if (event.all_day || starts === null || ends === null) {
      const first = parseDateKey(event.start_date);
      const last = parseDateKey(event.end_date);
      if (first === null || last === null) continue;
      starts = toZonedIso(zonedInstant(first, 0, ctx.timeZone), ctx.timeZone);
      ends = toZonedIso(zonedInstant(addDays(last, 1), 0, ctx.timeZone), ctx.timeZone);
    }
    const title = ctx.label(event.titles as Record<string, string>);
    const category = ctx.label(event.category.names as Record<string, string>);
    const calendar = event.ou?.name ?? ctx.words.workspace;
    const item: CalItem = {
      key: `shared:${event.id}`,
      kind: event.is_closure ? 'closure' : 'shared',
      starts_at: starts,
      ends_at: ends,
      allDay: event.all_day,
      title,
      who: event.is_closure ? `${ctx.words.closed} · ${category}` : category,
      where: calendar,
      colour: categoryColour(event.category.colour),
      shared: event,
      can: { open: true, move: false, resize: false, cancel: false },
    };
    if (needle !== '' && !`${item.title} ${item.who} ${item.where}`.toLowerCase().includes(needle)) continue;
    out.push(item);
  }
  return out;
}

/** The first and last day of a grid range, for the shared events query (`to` is included). */
export function sharedRange(range: { first: { year: number; month: number; day: number }; end: { year: number; month: number; day: number } }): {
  from: string;
  to: string;
} {
  const key = (d: { year: number; month: number; day: number }) =>
    `${String(d.year).padStart(4, '0')}-${String(d.month).padStart(2, '0')}-${String(d.day).padStart(2, '0')}`;
  return { from: key(range.first), to: key(addDays(range.end, -1)) };
}

/** A two-language text with only what was typed. */
export function textOf(en: string, ar: string): SharedText {
  const out: SharedText = {};
  if (en.trim() !== '') out.en = en.trim();
  if (ar.trim() !== '') out.ar = ar.trim();
  return out;
}

export type SharedUnit = SharedCalendars['units'][number];

/**
 * The units a person sees, in tree order: each unit after its parent, with its
 * depth among the units shown (a unit whose parent is not shown starts at 0).
 */
export function unitsInTreeOrder(units: readonly SharedUnit[]): Array<{ unit: SharedUnit; depth: number }> {
  const ids = new Set(units.map((u) => u.id));
  const children = new Map<number | null, SharedUnit[]>();
  for (const unit of units) {
    const parent = unit.parent_id !== null && unit.parent_id !== undefined && ids.has(unit.parent_id) ? unit.parent_id : null;
    children.set(parent, [...(children.get(parent) ?? []), unit]);
  }
  const out: Array<{ unit: SharedUnit; depth: number }> = [];
  const seen = new Set<number>();
  const walk = (parent: number | null, depth: number) => {
    for (const unit of children.get(parent) ?? []) {
      if (seen.has(unit.id)) continue;
      seen.add(unit.id);
      out.push({ unit, depth });
      walk(unit.id, depth + 1);
    }
  };
  walk(null, 0);
  return out;
}

/** Whether any unit the person sees sits below this one (a closure there closes them too). */
export function hasUnitsBelow(units: readonly SharedUnit[], id: number): boolean {
  return units.some((u) => u.parent_id === id);
}

/**
 * Which calendars a closure closes, in words' terms: the whole workspace, a unit
 * and every unit below it, or just that unit. Design section 49 §5: a closure
 * closes its unit and every unit below it, whether the person sees those or not.
 */
export function closureReach(event: Pick<SharedEvent, 'ou'>): 'workspace' | 'unit' {
  return event.ou === null || event.ou === undefined ? 'workspace' : 'unit';
}

/**
 * Shared events grouped by the day they are listed under, for the agenda: an
 * event is listed once, under its first day, or under `from` when it began
 * earlier. Days in order; in a day, all-day events first, then by start time.
 */
export function agendaDays(events: readonly SharedEvent[], from: string): Array<{ day: string; events: SharedEvent[] }> {
  const byDay = new Map<string, SharedEvent[]>();
  for (const event of events) {
    const day = event.start_date < from ? from : event.start_date;
    byDay.set(day, [...(byDay.get(day) ?? []), event]);
  }
  return [...byDay.entries()]
    .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
    .map(([day, list]) => ({
      day,
      events: [...list].sort((a, b) => {
        if (a.all_day !== b.all_day) return a.all_day ? -1 : 1;
        const at = a.start_time ?? '';
        const bt = b.start_time ?? '';
        if (at !== bt) return at < bt ? -1 : 1;
        return a.id - b.id;
      }),
    }));
}

/**
 * What a link into the calendar asks for: `/calendar?date=2026-12-25` opens
 * that day; `&view=month` or `&view=week` opens that view instead (the shared
 * calendars' agenda links to both), and `&calendar=12` (0 for the workspace)
 * makes sure that shared calendar is ticked. Returns the choices to change, or
 * null when the link asks for nothing.
 */
export function linkChoices(
  search: string,
  hidden: readonly number[] | undefined
): { date: string; view: 'day' | 'week' | 'month'; hidden_calendars?: number[] } | null {
  const params = new URLSearchParams(search);
  const date = params.get('date');
  if (parseDateKey(date) === null || date === null) return null;
  const asked = params.get('view');
  const view = asked === 'week' || asked === 'month' ? asked : 'day';
  const out: { date: string; view: 'day' | 'week' | 'month'; hidden_calendars?: number[] } = { date, view };
  const calendar = params.get('calendar');
  if (calendar !== null && /^\d+$/.test(calendar)) {
    const id = Number(calendar);
    if ((hidden ?? []).includes(id)) out.hidden_calendars = (hidden ?? []).filter((h) => h !== id);
  }
  return out;
}

/**
 * Unit names in the reader's language (WHIT-1582). The shared calendars' API
 * gives each unit's `name` as written and its `names` in every language it has;
 * the screens show the reader's, falling back to the name as written.
 */
export function unitName(unit: { name: string; names?: Record<string, string> | null }, language: string | null): string {
  return localizedText(unit.names ?? null, language, null, unit.name);
}

export function calendarsInLanguage(calendars: SharedCalendars, language: string | null): SharedCalendars {
  return { ...calendars, units: calendars.units.map((unit) => ({ ...unit, name: unitName(unit, language) })) };
}

export function eventsInLanguage(events: readonly SharedEvent[], language: string | null): SharedEvent[] {
  return events.map((event) => (event.ou ? { ...event, ou: { ...event.ou, name: unitName(event.ou, language) } } : event));
}
