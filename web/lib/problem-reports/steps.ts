/**
 * The last steps before a problem (WHIT-2180): pages opened, buttons pressed,
 * and requests that failed.
 *
 * They live in this page's memory only, the newest 30, and are gone when it
 * closes or somebody else signs in. A step can't hold what a person typed, an
 * address, an id or a token: a page is its route, a button is the key of
 * Whity's own words, and a failure is a status and an error reference. `add`
 * is the only way in, and it drops everything else.
 *
 * Nothing here may break or slow a page: every way in catches its own faults.
 */
import { insideSomebodys, ownKey, plain, TEXT_KEY } from './own-words';

export interface Step {
  at: string;
  kind: 'opened' | 'pressed' | 'failed';
  label: string | null;
  count: number;
  status: number | null;
  reference: string | null;
}

export const MAX_STEPS = 30;
const MAX_COUNT = 999;
/** As the server reads a route: `ReportFacts::page()`. */
const ROUTE = /^\/$|^(?:\/(?:[a-z]{1,20}(?:-[a-z]{1,20}){0,4}|\[[A-Za-z]{1,30}\])){1,10}$/;
const REFERENCE = /^[0-9a-f]{4}-[0-9a-f]{4}$/;

let steps: Step[] = [];
let whose: string | null = null;

/** A copy, oldest first. */
export const lastSteps = (): Step[] => steps.map((step) => ({ ...step }));

export function forgetSteps(): void {
  steps = [];
}

/** Steps belong to one person in one workspace: signing in, out, or into another one starts afresh. */
export function stepsBelongTo(identity: string): void {
  if (whose !== null && whose !== identity) forgetSteps();
  whose = identity;
}

function add(kind: Step['kind'], at: Date, label: string | null, status: number | null = null, reference: string | null = null): void {
  const allowed = kind === 'opened' ? ROUTE : TEXT_KEY;
  const step: Step = {
    at: `${at.toISOString().slice(0, 19)}Z`,
    kind,
    label: kind !== 'failed' && label !== null && allowed.test(label) ? label : null,
    count: 1,
    status: kind === 'failed' && Number.isInteger(status) ? status : null,
    reference: kind === 'failed' && reference !== null && REFERENCE.test(reference) ? reference : null,
  };
  // Pressing and being refused again and again reads as two steps, not thirty.
  const same = steps.slice(kind === 'opened' ? -1 : -2).find((each) => each.kind === kind && each.label === step.label && each.status === step.status);
  if (same !== undefined) {
    same.count = Math.min(MAX_COUNT, same.count + 1);
    same.reference = step.reference ?? same.reference;
    return;
  }
  steps = [...steps, step].sort((a, b) => a.at.localeCompare(b.at)).slice(-MAX_STEPS);
}

/** A page that is on the list of routes. Any other is left out. */
export async function noteOpened(pathname: string): Promise<void> {
  try {
    const at = new Date();
    const before = whose;
    const { routePattern } = await import('./routes');
    const route = routePattern(pathname);
    if (route !== null && before === whose) add('opened', at, route);
  } catch {
    // A report with fewer steps is still a report.
  }
}

/** A failed answer: a fault of ours, or something a person asked for that was refused. */
export function noteFailed(method: string, status: number | null, reference: string | null = null): void {
  try {
    if (typeof window === 'undefined') return;
    if (status !== null && (status < 400 || (status < 500 && method === 'GET'))) return;
    add('failed', new Date(), null, status, reference);
  } catch {
    // As above.
  }
}

const PRESSABLE = 'button, a[href], summary, [role="button"], [role="tab"], [role="menuitem"], [role="link"]';
/** Pressing one of these is an answer, whatever it is drawn as: not even that it was pressed is kept. */
const CHOICE = [
  'input, select, textarea, option, label, [aria-pressed], [aria-checked]',
  ...['radio', 'radiogroup', 'checkbox', 'switch', 'option', 'listbox', 'combobox', 'menuitemradio', 'menuitemcheckbox', 'slider', 'spinbutton', 'gridcell'].map((role) => `[role="${role}"]`),
].join(',');

/** The words on a button: all of them, its name for a screen reader, or those beside a count. */
function wordsOn(pressed: Element): string[] {
  const own = [...pressed.childNodes].filter((node) => node.nodeType === Node.TEXT_NODE).map((node) => node.textContent ?? '').join(' ');
  return [pressed.textContent ?? '', pressed.getAttribute('aria-label') ?? '', own].map(plain);
}

function onPress(event: Event): void {
  try {
    if (!(event.target instanceof Element) || event.target.closest(CHOICE) !== null) return;
    const pressed = event.target.closest(PRESSABLE);
    if (pressed === null || pressed.closest('[data-report-problem]') !== null) return;
    const at = new Date();
    const words = insideSomebodys(pressed) ? [] : wordsOn(pressed);
    const before = whose;
    // After the click has done its work, so the page never waits for this.
    setTimeout(() => {
      try {
        if (before === whose) add('pressed', at, words.map(ownKey).find((key) => key !== null) ?? null);
      } catch {
        // As above.
      }
    }, 0);
  } catch {
    // As above.
  }
}

/** Starts noticing presses. Returns how to stop. */
export function notePresses(): () => void {
  document.addEventListener('click', onPress, { capture: true, passive: true });
  return () => document.removeEventListener('click', onPress, { capture: true });
}
