/**
 * "Make it real" (WHIT-1860): what a visitor built in the demo on the website,
 * on its way into a new workspace.
 *
 * The website opens `/register#setup=<base64url of UTF-8 JSON>`:
 *
 *   { "v": 1, "kind": "bakery", "name": "Example Bakery", "theme": "desert", "limit": 25, "lang": "en" }
 *
 * `kind` is required; everything else may be missing. A fragment never reaches
 * a server, so the company's name stays out of every log, and the register
 * page takes it out of the address bar once it is read.
 *
 * Anyone can write such a link, so it is untrusted: `kind`, `theme` and `lang`
 * are looked up in fixed lists, the name is cut to plain text of a sane length,
 * and anything else in it is ignored. A link that can't be read, or of a
 * version this Whity doesn't know, is no link at all. It only ever fills a
 * field or preselects a choice: the person confirms each one, and the routes
 * behind them apply their usual rules.
 *
 * It is remembered in this browser between sign-up and the first sign-in,
 * because confirming an address or an identity provider comes between them.
 * Opened on another device, or with storage blocked, the new workspace simply
 * starts with the usual choice of ready setups.
 */
import { templatePickerPath } from '@/lib/workspace-template';

const STORAGE_KEY = 'whity.demoSetup';
const VERSION = 1;

/** As long as a confirmation could reasonably take; then it is forgotten. */
export const DEMO_SETUP_DAYS = 7;

/** Longest `setup` value read at all, and the longest name kept. */
const MAX_ENCODED = 2048;
export const DEMO_NAME_MAX = 60;
const MAX_LIMIT = 100_000;

/** The ready setup for each kind of company; null when there is none yet. */
const TEMPLATE_FOR = {
  bakery: 'bakery',
  clinic: 'clinic',
  salon: 'salon',
  shop: null,
  office: null,
} as const;

export type DemoKind = keyof typeof TEMPLATE_FOR;

/** Whity's own themes a link may name, without their `whity.` prefix. */
export const DEMO_THEMES = [
  'arena', 'balm', 'beacon', 'bloom', 'chalkboard', 'citrus', 'counsel', 'desert',
  'grove', 'harbour', 'ink', 'majlis', 'poster', 'town-hall', 'velvet', 'workshop',
] as const;

export interface DemoSetup {
  kind: DemoKind;
  /** '' when the link gave none. */
  name: string;
  /** A theme id such as `whity.desert`. */
  theme: string | null;
  /** The amount above which a stock write-off waits for approval. */
  limit: number | null;
  lang: 'en' | 'ar' | null;
}

/**
 * Plain text on one line: no control characters, no invisible ones and none
 * that reorder the text around them. The joiners (U+200C, U+200D) stay: some
 * scripts are spelled with them.
 */
function cleanName(value: unknown): string {
  if (typeof value !== 'string') return '';
  const text = value
    .normalize('NFC')
    .replace(/[\s\p{Cc}]+/gu, ' ')
    .replace(/(?![\u200C\u200D])[\p{Cf}\p{Cs}\p{Co}\p{Cn}]/gu, '')
    .trim();

  return Array.from(text).slice(0, DEMO_NAME_MAX).join('').trim();
}

/** The setup in a parsed link, or null when it is not one we know. */
function readSetup(value: unknown): DemoSetup | null {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return null;
  const raw = value as Record<string, unknown>;
  if (raw.v !== VERSION || typeof raw.kind !== 'string' || !Object.hasOwn(TEMPLATE_FOR, raw.kind)) return null;

  return {
    kind: raw.kind as DemoKind,
    name: cleanName(raw.name),
    theme: (DEMO_THEMES as readonly unknown[]).includes(raw.theme) ? `whity.${raw.theme as string}` : null,
    limit: typeof raw.limit === 'number' && Number.isInteger(raw.limit) && raw.limit > 0 && raw.limit <= MAX_LIMIT ? raw.limit : null,
    lang: raw.lang === 'en' || raw.lang === 'ar' ? raw.lang : null,
  };
}

/** The setup in an address's fragment (`#setup=…`), or null. */
export function demoSetupFrom(hash: string): DemoSetup | null {
  const encoded = /^#setup=([A-Za-z0-9_-]+)$/.exec(hash)?.[1];
  if (encoded === undefined || encoded.length > MAX_ENCODED) return null;
  try {
    const bytes = Uint8Array.from(atob(encoded.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));

    return readSetup(JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes)));
  } catch {
    return null;
  }
}

/**
 * On arrival: read the setup from the address, remember it, and take it out of
 * the address bar and the history entry. Without one in the address, the one
 * remembered earlier still counts (the page was reloaded).
 */
export function arriveWithDemoSetup(now: number = Date.now()): DemoSetup | null {
  const { hash, pathname, search } = window.location;
  if (!hash.startsWith('#setup=')) return pendingDemoSetup(now);

  const setup = demoSetupFrom(hash);
  window.history.replaceState(window.history.state, '', pathname + search);
  if (setup === null) return pendingDemoSetup(now);
  try {
    const wire = { ...setup, v: VERSION, theme: setup.theme?.slice('whity.'.length) };
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ setup: wire, at: now }));
  } catch {
    // Storage blocked: the name is still filled in, the rest is dropped.
  }

  return setup;
}

/** The remembered setup, checked again as if it had just arrived, or null. */
export function pendingDemoSetup(now: number = Date.now()): DemoSetup | null {
  try {
    const stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null') as { setup?: unknown; at?: unknown } | null;
    if (stored === null) return null;
    const age = typeof stored.at === 'number' ? now - stored.at : -1;
    const setup = age >= 0 && age <= DEMO_SETUP_DAYS * 86_400_000 ? readSetup(stored.setup) : null;
    if (setup === null) forgetDemoSetup();

    return setup;
  } catch {
    return null;
  }
}

/** Once it was used or turned down, so it never comes up for another workspace. */
export function forgetDemoSetup(): void {
  try {
    window.localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing to forget.
  }
}

/** The ready setup to preselect: the one for this kind of company, else Blank. */
export function demoTemplateKey(setup: DemoSetup): string {
  return TEMPLATE_FOR[setup.kind] ?? 'blank';
}

/**
 * Where a first sign-in goes when a setup is waiting: the ready-setup screen,
 * only while this workspace is still offered it. Null otherwise, so an
 * ordinary sign-in goes where it always did and asks the server nothing.
 */
export async function demoSetupPath(): Promise<string | null> {
  return pendingDemoSetup() === null ? null : templatePickerPath();
}
