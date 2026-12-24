/**
 * The shape of `/api/v1/ui/preferences` and how a body is read, shared by the
 * server render (lib/ui-preferences.ts, server-only) and the browser's refresh
 * (lib/ui-preferences-context.tsx).
 */

import type { ArabicMonths } from '@whity/features/datetime';

export type UiPreferences = {
  hideDates: boolean;
  /** The workspace's IANA zone, which every time on a screen is shown in (WHIT-1536). */
  timeZone?: string;
  /** Which Arabic month names its country uses (WHIT-1837). Left out by an older server. */
  arabicMonths?: ArabicMonths;
};

/** The preferences in a `/api/v1/ui/preferences` body; anything malformed falls back. */
export function readUiPreferences(body: unknown): UiPreferences {
  const data =
    typeof body === 'object' && body !== null && 'data' in body && typeof (body as { data: unknown }).data === 'object'
      ? ((body as { data: Record<string, unknown> | null }).data ?? {})
      : {};
  const zone = data.timeZone;
  return {
    hideDates: data.hideDates === true,
    ...(typeof zone === 'string' && zone !== '' && validZone(zone) ? { timeZone: zone } : {}),
    ...(data.arabicMonths !== undefined ? { arabicMonths: data.arabicMonths === 'levant' ? 'levant' : 'gregorian' } : {}),
  };
}

function validZone(zone: string): boolean {
  try {
    // @date-display-ignore: only checks that the runtime knows the zone's name; nothing is formatted or shown.
    new Intl.DateTimeFormat('en', { timeZone: zone });
    return true;
  } catch {
    return false;
  }
}
