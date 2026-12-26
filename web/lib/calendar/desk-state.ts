/**
 * What each state of a booking looks like at the front desk (WHIT-2146): the
 * state fills the booking, a fifth of its colour over the card (CV.5), and the
 * word is always written, so colour is never the only signal. With staff takes
 * the whole main colour: that is what is happening now. Dashed has not been
 * agreed yet: a request, or a payment still awaited.
 *
 * Theme tokens only. `desk-state-contrast.test.ts` reads these classes and
 * checks the words on them in every theme, light and dark, so a new fill has
 * to be written the same way.
 */
export const DESK_FILL: Record<string, string> = {
  expected: 'border-primary/50 bg-[color-mix(in_srgb,var(--primary)_20%,var(--card))] text-foreground',
  arrived: 'border-warning bg-[color-mix(in_srgb,var(--warning)_30%,var(--card))] text-foreground',
  with_staff: 'border-primary bg-primary text-primary-foreground',
  done: 'border-success/50 bg-[color-mix(in_srgb,var(--success)_20%,var(--card))] text-foreground',
  no_show: 'border-destructive/50 bg-[color-mix(in_srgb,var(--destructive)_20%,var(--card))] text-foreground',
  requested: 'border-dashed border-foreground/50 bg-[color-mix(in_srgb,var(--muted-foreground)_15%,var(--card))] text-foreground',
  pending_payment: 'border-dashed border-warning bg-card text-foreground',
};

/** Clear on every fill, the main colour included. */
export const DESK_SELECTED = 'z-10 ring-2 ring-foreground ring-offset-2 ring-offset-card';

export const deskFill = (state: string): string => DESK_FILL[state] ?? DESK_FILL.expected;

/** Counted above the day even when there are none. */
const ALWAYS = ['expected', 'arrived', 'with_staff', 'done', 'no_show'];
/** Counted only when there are some. */
const SOMETIMES = ['requested', 'pending_payment'];

/** How many bookings are in each state, in the order of a visit. */
export function deskCounts(bookings: readonly { desk_status?: string | null }[]): { state: string; count: number }[] {
  const of = (state: string) => bookings.filter((b) => (b.desk_status ?? 'expected') === state).length;
  return [...ALWAYS, ...SOMETIMES].map((state) => ({ state, count: of(state) })).filter(({ state, count }) => count > 0 || ALWAYS.includes(state));
}
