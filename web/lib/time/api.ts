/**
 * The time log as the web uses it (WHIT-1466, design section 44 §6, PQ.10).
 * Types come from the generated schema; every call goes through the typed
 * `api` client.
 *
 * ERRORS. A 403 on a read becomes `ForbiddenError` (the access-denied state);
 * a refused write keeps the server's sentence for 409 and 422, which says what
 * to change (a closed code, a full day, a locked entry).
 */

import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { ForbiddenError } from '@/lib/forbidden';

type Schemas = components['schemas'];

export type TimeCode = Schemas['TimeCode'];
export type TimeEntry = Schemas['TimeEntry'];
export type TimeEntryRequest = Schemas['TimeEntryRequest'];
export type TimeEntryUpdateRequest = Schemas['TimeEntryUpdateRequest'];
export type TimeSummary = Schemas['TimeSummary'];

export const TIME_LOG = 'time:log';
export const TIME_READ_ALL = 'time:read:all';

/** A refused time-log request, with the HTTP status and the server's sentence. */
export class TimeRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly serverMessage: string | null,
    public readonly field: string | null = null
  ) {
    super(message);
    this.name = 'TimeRequestError';
  }
}

interface Result {
  data?: unknown;
  error?: unknown;
  response: Response;
}

function refused(result: Result, fallback: string): TimeRequestError {
  const error = result.error as { error?: unknown; details?: { field?: unknown } } | null | undefined;
  const text = typeof error?.error === 'string' && error.error !== '' ? error.error : null;
  const field = typeof error?.details?.field === 'string' ? error.details.field : null;
  return new TimeRequestError(fallback, result.response.status, text, field);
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

export interface EntryList {
  data: TimeEntry[];
  total_minutes: number;
  billable_minutes: number;
}

export const timeApi = {
  codes: async () => read<TimeCode[]>(await api.GET('/api/v1/time/codes'), 'The time codes could not be loaded'),
  entries: async (from: string, to: string): Promise<EntryList> => {
    const result = await api.GET('/api/v1/time/entries', { params: { query: { from, to } } });
    if (result.response.status === 403) throw new ForbiddenError();
    if (!result.response.ok) throw refused(result, 'Your time could not be loaded');
    return result.data as EntryList;
  },
  log: async (body: TimeEntryRequest) => send<TimeEntry>(await api.POST('/api/v1/time/entries', { body }), 'The time could not be logged'),
  update: async (id: number, body: TimeEntryUpdateRequest) =>
    send<TimeEntry>(await api.PATCH('/api/v1/time/entries/{id}', { params: { path: { id } }, body }), 'The time could not be saved'),
  remove: async (id: number) =>
    send<{ deleted: boolean }>(await api.DELETE('/api/v1/time/entries/{id}', { params: { path: { id } } }), 'The time could not be deleted'),
  timer: async () => read<TimeEntry | null>(await api.GET('/api/v1/time/timer'), 'The timer could not be loaded'),
  start: async (timeCodeId: number, note = '') =>
    send<{ entry: TimeEntry; stopped: TimeEntry | null }>(await api.POST('/api/v1/time/timer/start', { body: { time_code_id: timeCodeId, note, work_date: dayKey(new Date()) } }), 'The timer could not start'),
  stop: async () => send<TimeEntry>(await api.POST('/api/v1/time/timer/stop'), 'The timer could not stop'),
};

/** The server's sentence for a refusal worth showing (409, 422), else our own words. */
export function timeErrorText(error: unknown): string {
  if (error instanceof TimeRequestError) {
    return (error.status === 422 || error.status === 409) && error.serverMessage !== null ? error.serverMessage : error.message;
  }
  return error instanceof Error ? error.message : String(error);
}

/** Minutes as hours and minutes, digits only: 90 → "1:30". */
export function hoursMinutes(minutes: number): string {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return `${h}:${m.toString().padStart(2, '0')}`;
}

/** "1:30", "1.5" or "90m" typed by a person → minutes, or null when it can't be read. */
export function parseDuration(text: string): number | null {
  const v = text.trim().replace(',', '.');
  if (v === '') return null;
  const clock = /^(\d{1,2}):([0-5]\d)$/.exec(v);
  if (clock) return Number(clock[1]) * 60 + Number(clock[2]);
  const mins = /^(\d{1,4})\s*m$/i.exec(v);
  if (mins) return Number(mins[1]);
  const hours = /^\d{1,2}(\.\d{1,2})?$/.exec(v);
  if (hours) return Math.round(Number(v) * 60);
  return null;
}

/** YYYY-MM-DD of a local calendar day. */
export function dayKey(d: Date): string {
  const y = d.getFullYear();
  const m = (d.getMonth() + 1).toString().padStart(2, '0');
  const day = d.getDate().toString().padStart(2, '0');
  return `${y}-${m}-${day}`;
}

/** The seven days of the week that holds `d`, starting on `firstDay` (0 = Sunday, 6 = Saturday). */
export function weekOf(d: Date, firstDay: number): string[] {
  const start = new Date(d.getFullYear(), d.getMonth(), d.getDate());
  start.setDate(start.getDate() - ((start.getDay() - firstDay + 7) % 7));
  return Array.from({ length: 7 }, (_, i) => dayKey(new Date(start.getFullYear(), start.getMonth(), start.getDate() + i)));
}
