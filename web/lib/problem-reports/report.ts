/**
 * The report itself (WHIT-2180). One object is made when the dialog opens;
 * "See everything" shows that object and Send sends it, so the two can't differ.
 */
import { buildInfo } from '@/lib/build-info';
import { apiFetch } from '@/lib/api/client';
import { insideSomebodys, ownKey } from './own-words';
import { lastSteps, type Step } from './steps';
import { routePattern } from './routes';
import type { PublicPage } from './where';

export interface ReportFacts {
  page: string | null;
  doing: string | null;
  steps: Step[];
  language: 'en' | 'ar';
  browser: string | null;
  device: string | null;
  screen: { width: number; height: number } | null;
  version: string | null;
}

/** Who reads it: the person's own workspace, a public page's, or the one whose site this is. */
export type ReportTo = { kind: 'own' } | ({ kind: 'page' } & PublicPage) | { kind: 'site' };

const BROWSERS: readonly (readonly [string, RegExp])[] = [
  ['Edge', /Edg(?:A|iOS)?\/(\d{1,3})\b/],
  ['Opera', /OPR\/(\d{1,3})\b/],
  ['Firefox', /(?:Firefox|FxiOS)\/(\d{1,3})\b/],
  ['Chrome', /(?:Chrome|CriOS)\/(\d{1,3})\b/],
  ['Safari', /Version\/(\d{1,3})\b.*Safari\//],
];
const DEVICES: readonly (readonly [string, string])[] = [
  ['iPhone', 'iPhone'],
  ['iPad', 'iPad'],
  ['Android', 'Android'],
  ['Windows', 'Windows'],
  ['Macintosh', 'Mac'],
  ['Linux', 'Linux'],
];

/** As the server reads it from the same header: `ReportFacts::browser()`. */
export function browserOf(agent: string): string | null {
  for (const [name, pattern] of BROWSERS) {
    const version = pattern.exec(agent)?.[1];
    if (version !== undefined) return `${name} ${version}`;
  }
  return null;
}

/** As the server reads it: `ReportFacts::device()`. */
export const deviceOf = (agent: string): string | null => DEVICES.find(([sign]) => agent.includes(sign))?.[1] ?? null;

/** What the page or the open dialog is called, when its words are Whity's own. */
function doingNow(): string | null {
  const dialogs = [...document.querySelectorAll('[role="dialog"]:not([data-report-problem]) [data-slot="dialog-title"]')];
  const heading = dialogs.at(-1) ?? document.querySelector('main h1, h1');
  return heading === null || heading === undefined || insideSomebodys(heading) ? null : ownKey(heading.textContent ?? '');
}

export function makeReport(pathname: string, language: 'en' | 'ar'): ReportFacts {
  const version = buildInfo().core_version ?? '';
  return {
    page: routePattern(pathname),
    doing: doingNow(),
    steps: lastSteps(),
    language,
    browser: browserOf(navigator.userAgent),
    device: deviceOf(navigator.userAgent),
    screen: window.innerWidth > 0 && window.innerHeight > 0 ? { width: window.innerWidth, height: window.innerHeight } : null,
    version: /^\d{1,3}\.\d{1,3}\.\d{1,3}$/.test(version) ? version : null,
  };
}

const ADDRESS = (to: ReportTo) =>
  to.kind === 'own' ? '/api/v1/me/problem-reports' : to.kind === 'site' ? '/api/v1/public/problem-reports' : `/api/v1/public/problem-reports/${to.page}/${encodeURIComponent(to.key)}`;

export interface Typed {
  words: string;
  /** Before sign-in only. */
  email?: string;
  bot_token?: string;
}

/** The request's body. The picture goes without the name of its file. */
export function reportBody(facts: ReportFacts, typed: Typed, picture: Blob | null): FormData {
  const body = new FormData();
  body.append('report', JSON.stringify({ ...facts, ...typed }));
  if (picture !== null) body.append('picture', picture, picture.type === 'image/jpeg' ? 'picture.jpg' : 'picture.png');
  return body;
}

export async function sendReport(to: ReportTo, body: FormData): Promise<{ status: number; answer: unknown }> {
  const response = await apiFetch(ADDRESS(to), { method: 'POST', body });
  return { status: response.status, answer: await response.json().catch(() => null) };
}
