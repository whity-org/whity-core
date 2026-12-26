/**
 * Turning a wire timestamp into something a person reads — THE implementation,
 * and the only one (#1068).
 *
 * WHY THIS FILE IS ALLOWED TO CALL `toLocale*` AND NOTHING ELSE IS
 * ----------------------------------------------------------------
 * `ui.hide_dates` promises a tenant that no date reaches any screen. A promise
 * like that is only as true as its leakiest surface, and before #1068 there were
 * six ways a date got onto a page: this pair of helpers, seven private
 * `formatWhen`/`formatStamp`/`formatTimestamp` copies in individual screens,
 * inline `new Date(x).toLocaleString(locale)` at the call site, a `DataTable`
 * column with an `accessorKey` and no `cell` (which renders the raw wire string),
 * two hand-rolled relative-age helpers, and a handful of values interpolated
 * straight into a sentence. Gating one of six would have made the setting 90%
 * true, and the screen that leaked would have been the one nobody checked.
 *
 * So there is now exactly one path, {@see useDateDisplay}, and
 * `scripts/ci-date-display-guard.php` fails the build on any other. This file
 * is the sanctioned inside of that path; everything here is pure, so the guard's
 * exemption for it is a statement about ONE directory rather than a habit.
 *
 * PARSING: ONE READING OF THE WIRE, AND IT IS UTC
 * ----------------------------------------------
 * The two implementations this file replaces disagreed, and the disagreement was
 * invisible. `formatRecordDateTime` used a bare `new Date(value)`; the status and
 * error screens' own helpers normalised first. That matters because PostgreSQL
 * hands back `2026-08-25 14:02:11` — a space, no offset — and `new Date()` reads
 * an offset-less string in the LOCAL zone, so a UTC instant was being printed
 * three hours out on a UTC+3 machine while the same value on the status page was
 * printed correctly. Consolidating forced a choice between two readings of the
 * same string, and the correct one is the one that matches what the server
 * stores. See {@see parseWireDate}.
 *
 * THE LOCALE ARGUMENT
 * -------------------
 * A person who has chosen Arabic in THIS product has told us which language to
 * render in; their browser's Accept-Language is a different statement, often made
 * by whoever set the machine up. So the locale is the resolved UI language,
 * supplied by {@see useDateDisplay} from `useFormattingLocale()` — which is why
 * these functions take it rather than reaching for a hook, and why no call site
 * has to remember to pass it any more. Eight of the twenty old call sites did
 * not, and every one of those screens quietly followed the browser instead.
 */

/** The resolved UI language, or undefined to fall back to the runtime's. */
export type DateLocale = string | undefined

/**
 * A wire timestamp read as the UTC instant the server meant.
 *
 * Accepts the three shapes this platform actually emits: PostgreSQL's
 * `2026-08-25 14:02:11`, SQLite's identical shape, and genuine ISO 8601 with a
 * `Z` or a numeric offset. The first two carry no zone and are UTC by
 * construction — every writer in `src/` uses `gmdate()` or lets the database
 * default to UTC — so the missing designator is supplied rather than guessed at.
 *
 * A value carrying its own offset is left alone: appending `Z` to
 * `2026-08-25T14:02:11+03:00` would produce nonsense, so the check is for a zone
 * DESIGNATOR and not merely for a `T`.
 *
 * @returns the instant, or null when the value is absent or unparseable.
 */
export function parseWireDate(value: string | null | undefined): Date | null {
  if (value === null || value === undefined || value === '') return null

  const trimmed = value.trim()
  // `+`/`-` only count as an offset in the TIME half; a bare date is all
  // hyphens, and `2026-08-25` must not be read as carrying a zone.
  const timeHalf = trimmed.slice(11)
  const hasZone = /[Zz]$/.test(trimmed) || /[+-]\d{2}:?\d{2}$/.test(timeHalf)
  const normalised = trimmed.replace(' ', 'T') + (hasZone ? '' : 'Z')

  const parsed = new Date(normalised)

  return Number.isNaN(parsed.getTime()) ? null : parsed
}

/**
 * The house style for dates (decision register: "27 Oct 2026", 24-hour times,
 * Western digits). The month is a word, so 3/11 is never read as March or
 * November, and the day leads in English the way it does in Arabic.
 */
const SHORT_DATE: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric' }

/**
 * The language to format in: English as day-first (en-GB order), every
 * language with Western digits (`-u-nu-latn`), whatever else the locale says.
 */
function shortStyleLocale(locale: DateLocale): string {
  const base = locale === undefined || locale.startsWith('en') ? 'en-GB' : locale.split('-u-')[0]
  // Arabic with no region is the names of an unknown country (WHIT-1837).
  return `${base === 'ar' ? ARABIC_LOCALES.gregorian : base}-u-nu-latn`
}

/** The two sets of Arabic month names: كانون الأول, or ديسمبر (WHIT-1837). */
export type ArabicMonths = 'levant' | 'gregorian'

/** The server's value, read safely: anything else is an unknown country's. */
export function readArabicMonths(value: unknown): ArabicMonths {
  return value === 'levant' ? 'levant' : 'gregorian'
}

/** A locale whose names each set is. Not a claim about where the reader is. */
const ARABIC_LOCALES: Record<ArabicMonths, string> = { levant: 'ar-JO', gregorian: 'ar-EG' }

/**
 * The locale to write dates in, for a reader's language and the month names of
 * the workspace's country. Every Arabic takes the workspace's names, whatever
 * region the reader's own language code carries: a workspace shows one set.
 */
export function dateLocaleFor(locale: DateLocale, months: ArabicMonths): string {
  return shortStyleLocale(locale !== undefined && /^ar\b/i.test(locale) ? ARABIC_LOCALES[months] : locale)
}

/** The twelve month names, January first, in a locale from {@see dateLocaleFor}. */
export function monthNames(locale: string): string[] {
  return Array.from({ length: 12 }, (_, month) =>
    new Date(Date.UTC(2026, month, 15)).toLocaleDateString(shortStyleLocale(locale), { month: 'long', timeZone: 'UTC' })
  )
}

/**
 * The zone to read an instant in, when the caller names one (the calendar
 * shows the WORKSPACE's zone, ADR 0017). Left out, the runtime's zone is used,
 * exactly as before. An unknown name falls back to UTC rather than throwing,
 * which is what the server does with one.
 */
function zoneOption(timeZone: string | undefined): Intl.DateTimeFormatOptions {
  if (timeZone === undefined) return {}
  try {
    new Intl.DateTimeFormat('en', { timeZone })
    return { timeZone }
  } catch {
    return { timeZone: 'UTC' }
  }
}

/**
 * A calendar date, or null when the value is absent or unparseable.
 *
 * NULL RATHER THAN THE RAW VALUE, which is the one behavioural change from the
 * function this replaces. That one returned the wire string when it could not
 * parse it, so that a malformed value rendered as ITSELF rather than as "Invalid
 * Date" — a reasonable instinct that becomes a hole the moment a tenant asks for
 * dates to be gone: the caller writes `?? raw`, the formatter is bypassed, and a
 * timestamp appears on a screen that promised none. Callers now say what an
 * absent date looks like with a LITERAL, and the guard refuses a fallback that
 * is anything else.
 */
export function formatDate(value: string | null | undefined, locale: DateLocale, timeZone?: string): string | null {
  const parsed = parseWireDate(value)
  // A bare date names a day rather than an instant, so it stays that day in every zone.
  const options = /^\d{4}-\d{2}-\d{2}$/.test((value ?? '').trim())
    ? { ...SHORT_DATE, timeZone: 'UTC' }
    : { ...SHORT_DATE, ...zoneOption(timeZone) }

  return parsed === null ? null : parsed.toLocaleDateString(shortStyleLocale(locale), options)
}

/**
 * A time of day alone, 24-hour, under {@see formatDate}'s rules: for a list
 * that already says which day it covers (an activity timeline headed "Today").
 */
export function formatTime(value: string | null | undefined, locale: DateLocale, timeZone?: string): string | null {
  const parsed = parseWireDate(value)

  return parsed === null
    ? null
    : parsed.toLocaleTimeString(shortStyleLocale(locale), {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        ...zoneOption(timeZone),
      })
}

/** A date and a time, under {@see formatDate}'s rules. */
export function formatDateTime(value: string | null | undefined, locale: DateLocale, timeZone?: string): string | null {
  const parsed = parseWireDate(value)

  return parsed === null
    ? null
    : parsed.toLocaleString(shortStyleLocale(locale), {
        ...SHORT_DATE,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        ...zoneOption(timeZone),
      })
}

/**
 * The parts of a date a calendar heads its columns and pages with, under
 * {@see formatDate}'s rules (Western digits, the workspace's Arabic months):
 *  - `weekday`: "Sat" / "السبت", for a column;
 *  - `weekdayLong`: "Saturday" / "السبت", inside a sentence;
 *  - `weekdayDay`: "Sat 14" / "السبت 14", for a column on a wider screen;
 *  - `dayMonth`: "14 Nov" / "14 تشرين الثاني", for a list grouped by day;
 *  - `monthYear`: "November 2026" / "تشرين الثاني 2026", for a page title;
 *  - `dayNumber`: "14", for a month cell;
 *  - `dayMonthLong`: "14 November" / "14 تشرين الثاني", for a range title;
 *  - `month`: "November" / "تشرين الثاني", for a month in a year;
 *  - `monthShort`: "Nov" / "تشرين الثاني", under a column of a chart.
 */
export type CalendarLabelStyle = 'weekday' | 'weekdayLong' | 'weekdayDay' | 'dayMonth' | 'dayMonthLong' | 'month' | 'monthShort' | 'monthYear' | 'dayNumber' | 'fullDate'

const CALENDAR_LABELS: Record<CalendarLabelStyle, Intl.DateTimeFormatOptions> = {
  weekday: { weekday: 'short' },
  weekdayLong: { weekday: 'long' },
  weekdayDay: { weekday: 'short', day: 'numeric' },
  dayMonth: { day: 'numeric', month: 'short' },
  dayMonthLong: { day: 'numeric', month: 'long' },
  month: { month: 'long' },
  monthShort: { month: 'short' },
  monthYear: { month: 'long', year: 'numeric' },
  dayNumber: { day: 'numeric' },
  fullDate: { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' },
}

/** A calendar heading for an instant, in `timeZone` when given. */
export function formatCalendarLabel(
  value: string | null | undefined,
  style: CalendarLabelStyle,
  locale: DateLocale,
  timeZone?: string
): string | null {
  const parsed = parseWireDate(value)

  return parsed === null
    ? null
    : parsed.toLocaleDateString(shortStyleLocale(locale), { ...CALENDAR_LABELS[style], ...zoneOption(timeZone) })
}

/** The coarsest unit in which an age still reads as a duration. */
export type RelativeAgeUnit = 'seconds' | 'minutes' | 'hours' | 'days'

/** How long ago something was, as a magnitude and the unit to say it in. */
export interface RelativeAge {
  unit: RelativeAgeUnit
  n: number
}

/**
 * An age, bucketed — the arithmetic half of "3m ago", with no words in it.
 *
 * The words stay at the call site because each unit is its own translation key:
 * the unit letter and the word order both move between languages, so `{n}` has
 * to sit INSIDE the string rather than in front of it. What was duplicated
 * between the status page and the error list was never the strings; it was these
 * four thresholds, and they are what lives here.
 *
 * Never negative: a clock a few seconds ahead of the server should read "0s ago",
 * not "in 4 seconds", which would be a whole tense the strings do not have.
 */
export function relativeAge(value: string | null | undefined, now: number = Date.now()): RelativeAge | null {
  const parsed = parseWireDate(value)
  if (parsed === null) return null

  const seconds = Math.max(0, Math.round((now - parsed.getTime()) / 1000))

  if (seconds < 90) return { unit: 'seconds', n: seconds }
  if (seconds < 5400) return { unit: 'minutes', n: Math.round(seconds / 60) }
  if (seconds < 172800) return { unit: 'hours', n: Math.round(seconds / 3600) }

  return { unit: 'days', n: Math.round(seconds / 86400) }
}

/**
 * Whether a field NAME reads as a timestamp.
 *
 * A heuristic, and it is one because the alternative does not exist yet: not a
 * single field in `public/openapi.json` carries `format: date-time` (the
 * generator emits a bare `{"type": "string"}` for every one of them), and a
 * plugin's schema is whatever that plugin declared. So the schema-driven
 * surfaces — the plugin CRUD table, whose columns are derived from an item
 * schema nobody in this repo wrote — have the field's name and nothing else to
 * go on.
 *
 * Deliberately conservative. It matches the suffixes this platform actually
 * uses for recorded timestamps (`created_at`, `createdAt`, `birthDate`,
 * `timestamp`, `expires`) and does NOT match a field merely containing the
 * substring "date" somewhere, so `update_mandate` or `candidate_name` are safe.
 * A false positive here hides a column a tenant wanted; a false negative leaves
 * a date on a screen that promised none, so where the two are in tension this
 * errs towards hiding — but only for names that genuinely read as timestamps.
 */
export function isDateFieldName(name: string): boolean {
  return /(^|_|\b)(at|date|time|timestamp|expires|deadline|since|until)$/i.test(name)
    || /[a-z0-9](At|Date|Time|Timestamp|Expires|Deadline|Since|Until)$/.test(name)
    // `_on` in SNAKE case only: `issued_on`, `revoked_on`, `stage_on` are this
    // platform's vocabulary for a value the server has already reduced to a
    // calendar date. Not the camel-case `On`, which reads as a boolean
    // (`turnedOn`, `isOn`) far more often than as a date.
    || /_on$/.test(name)
}
