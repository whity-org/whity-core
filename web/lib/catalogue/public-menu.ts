/**
 * The public menu as its page reads it (WHIT-1520). Nobody is signed in, so
 * this is a plain `fetch` to the same-origin proxy, never the app's client,
 * which would try to refresh a session and send a visitor to /login.
 */

import type { components } from '@whity/api-client';
import { dateInZone } from '@/lib/calendar/layout';

export type PublicMenu = components['schemas']['PublicMenu'];
export type PublicListing = PublicMenu['sections'][number]['listings'][number];
export type PublicHours = PublicMenu['hours'];

/** The menu, or why there is none: not shown by the shop, too many tries, or it didn't load. */
export type MenuLoad = { menu: PublicMenu; why?: undefined } | { menu: null; why: 'closed' | 'busy' | 'failed' };

const page = (workspace: string) => `/api/v1/public/menu/${encodeURIComponent(workspace)}`;

export const publicPhotoUrl = (workspace: string, id: number): string => `${page(workspace)}/photos/${id}`;

export async function loadPublicMenu(workspace: string): Promise<MenuLoad> {
  try {
    const res = await fetch(page(workspace), { headers: { Accept: 'application/json' } });
    if (res.ok) return { menu: ((await res.json()) as { data: PublicMenu }).data };
    return { menu: null, why: res.status === 404 ? 'closed' : res.status === 429 ? 'busy' : 'failed' };
  } catch {
    return { menu: null, why: 'failed' };
  }
}

/** Today's ISO weekday (1 is Monday) where the shop is. */
export function isoWeekdayIn(timeZone: string, now: Date = new Date()): number {
  const day = dateInZone(now, timeZone);
  return new Date(Date.UTC(day.year, day.month - 1, day.day)).getUTCDay() || 7;
}
