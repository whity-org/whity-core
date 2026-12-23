import type { Membership } from '@/lib/auth-context';

/**
 * The order of the workspace switcher (WHIT-1801): the one on screen, then the
 * others by when this person last used them, on any device, then the ones never
 * opened in the order they came.
 */
export function recentFirst(memberships: readonly Membership[], activeTenantId: number | undefined): Membership[] {
  const at = (m: Membership) =>
    m.tenant_id === activeTenantId ? Infinity : m.last_used_at ? Date.parse(m.last_used_at) || 0 : 0;
  // Array.sort is stable, and Infinity - Infinity never happens: one is on screen.
  return [...memberships].sort((a, b) => (at(a) === at(b) ? 0 : at(b) - at(a)));
}

/**
 * Whether the page on screen is one the workspace just entered doesn't have: a
 * menu entry of the old one led there and none of the new one's does. A page no
 * menu names (your own settings) is in every workspace.
 */
export function pageIsGone(pathname: string, before: readonly string[], now: readonly string[]): boolean {
  const covers = (href: string) => pathname === href || pathname.startsWith(`${href}/`);
  return before.some(covers) && !now.some(covers);
}
