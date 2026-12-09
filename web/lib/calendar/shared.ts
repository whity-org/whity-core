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

function serverText(error: unknown): string | null {
  const text = (error as { error?: unknown } | null | undefined)?.error;
  return typeof text === 'string' && text !== '' ? text : null;
}

function read<T>(result: Result, fallback: string): T {
  if (result.response.status === 403) throw new ForbiddenError();
  if (!result.response.ok) throw new CalendarRequestError(fallback, result.response.status, serverText(result.error));
  return (result.data as { data: T }).data;
}

function send<T>(result: Result, fallback: string): T {
  if (!result.response.ok) throw new CalendarRequestError(fallback, result.response.status, serverText(result.error));
  return (result.data as { data: T }).data;
}

export const sharedApi = {
  calendars: async () => read<SharedCalendars>(await api.GET('/api/v1/calendar/shared/calendars'), 'The shared calendars could not be loaded'),
  /** Events between two days, both included (at most 400 days). */
  events: async (from: string, to: string) =>
    read<SharedEvent[]>(await api.GET('/api/v1/calendar/shared/events', { params: { query: { from, to } as never } }), 'The shared events could not be loaded'),
  createEvent: async (body: SharedEventRequest) =>
    send<SharedEvent>(await api.POST('/api/v1/calendar/shared/events', { body }), 'The shared event could not be saved'),
  updateEvent: async (id: number, body: SharedEventUpdate) =>
    send<SharedEvent>(await api.PATCH('/api/v1/calendar/shared/events/{id}', { params: { path: { id } }, body }), 'The shared event could not be saved'),
  deleteEvent: async (id: number) => {
    const result = await api.DELETE('/api/v1/calendar/shared/events/{id}', { params: { path: { id } } });
    if (!result.response.ok) throw new CalendarRequestError('The shared event could not be deleted', result.response.status, serverText(result.error));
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
