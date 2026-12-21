/**
 * Suggested answers in the guided way (WHIT-1710): what each one is right now, given
 * the answers so far. The form's author sets the rules up; the server checks them and
 * turns what only it knows (the person's account, their last submission) into plain
 * values. See {@see \Whity\Core\Form\AnswerSuggestions}.
 *
 * A suggestion FOLLOWS the answers it depends on until the person touches it, and never
 * takes the place of something they typed or chose. Which is which is kept in
 * {@link SuggestedMarks}, saved with the draft.
 */

import type { Answer } from '@/components/forms/form-fields';
import { fieldVisibility, type ConditionalField, type FieldConditionRule } from '@/components/forms/form-conditions';
import type { FillableField } from '@/components/forms/form-fill';
import type { LocalizedText } from '@/components/forms/form-fields';

export interface SuggestedDate {
  /** `today`, or the key of another date question. */
  from: string;
  years?: number;
  months?: number;
  days?: number;
}

export interface SuggestionRule {
  /** All of them must hold. */
  when?: FieldConditionRule[];
  value?: string | number | string[];
  date?: SuggestedDate;
  answer?: string;
}

export interface QuickAnswer {
  label?: LocalizedText;
  text?: LocalizedText;
  date?: SuggestedDate;
}

/** By question key, as a form's render sends them. */
export type Suggestions = Record<string, { rules: SuggestionRule[]; quick: QuickAnswer[] }>;

/**
 * What became of a suggestion: `filled` in and untouched, `kept` by the person's own
 * choice, `changed` or cleared by them, or their `own` answer from the start.
 */
export type SuggestedMark = 'filled' | 'kept' | 'changed' | 'own';
export type SuggestedMarks = Record<string, SuggestedMark>;

export type Answers = Record<string, Answer>;

/** A starter text's blank: three underscores or more. */
export const BLANK = /_{3,}/;

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
/** Suggestions can depend on each other; no form chains them deeper than this. */
const PASSES_MAX = 20;

function isoDate(year: number, month: number, day: number): string {
  return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

/** Today where the person is, not in UTC: late in the evening those are two different days. */
export function localToday(now: Date = new Date()): string {
  return isoDate(now.getFullYear(), now.getMonth() + 1, now.getDate());
}

/**
 * A calendar date some time after another, or null when there is nothing to count from.
 * Years and months keep the day of the month, or take the month's last day when it has
 * no such day (31 January and one month is 28 or 29 February); days are added after.
 */
export function dateAfter(from: unknown, offset: Omit<SuggestedDate, 'from'>): string | null {
  const parts = typeof from === 'string' ? ISO_DATE.exec(from.trim()) : null;
  if (parts === null) return null;
  const months = Number(parts[1]) * 12 + (Number(parts[2]) - 1) + (offset.years ?? 0) * 12 + (offset.months ?? 0);
  const year = Math.floor(months / 12);
  const month = months - year * 12;
  // Worked out in UTC, where no day is 23 or 25 hours long.
  const lastDay = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
  const date = new Date(Date.UTC(year, month, Math.min(Number(parts[3]), lastDay) + (offset.days ?? 0)));
  if (Number.isNaN(date.getTime()) || date.getUTCFullYear() > 9999 || date.getUTCFullYear() < 1000) return null;

  return isoDate(date.getUTCFullYear(), date.getUTCMonth() + 1, date.getUTCDate());
}

export function suggestedDate(date: SuggestedDate, answers: Answers, today: string): string | null {
  return dateAfter(date.from === 'today' ? today : answers[date.from], date);
}

function isBlank(value: Answer | undefined): boolean {
  return value === undefined || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && value.length === 0);
}

export function sameAnswer(one: Answer | undefined, other: Answer | undefined): boolean {
  if (Array.isArray(one) && Array.isArray(other)) {
    return one.length === other.length && (one as unknown[]).every((item) => (other as unknown[]).includes(item));
  }

  return one === other;
}

/** Whether the question offers every one of these choices. */
function offered(field: FillableField, value: Answer): boolean {
  if (field.field_type !== 'select' && field.field_type !== 'multiselect') return true;
  const options = field.options.map((option) => (typeof option === 'string' ? option : String(option.value ?? '')));

  return (Array.isArray(value) ? (value as string[]) : [String(value)]).every((one) => options.includes(one));
}

/** What a question is suggested right now, or undefined. */
function suggestionFor(field: FillableField, rules: SuggestionRule[], fields: ConditionalField[], answers: Answers, today: string): Answer | undefined {
  for (const rule of rules) {
    const holds = (rule.when ?? []).every((condition) => {
      // Asked as a question's own condition would be, so a hidden question's old answer doesn't count.
      const probe = { field_key: '', field_type: 'text', visible_when: condition };

      return fields.some((one) => one.field_key === condition.field) && fieldVisibility([...fields, probe], answers)[''];
    });
    if (!holds) continue;
    const given =
      rule.date !== undefined
        ? suggestedDate(rule.date, answers, today)
        : rule.answer !== undefined
          ? answers[rule.answer]
          : typeof rule.value === 'number'
            ? String(rule.value)
            : rule.value;
    if (given !== null && !isBlank(given) && offered(field, given as Answer)) return given as Answer;
  }

  return undefined;
}

export interface Settled {
  answers: Answers;
  marks: SuggestedMarks;
}

/**
 * The answers with every suggestion worked out again.
 *
 * `starting` is the guided way: any untouched question may be suggested an answer. In
 * the normal form only what was already filled in goes on following, so nothing new
 * appears there and nothing left over is out of date.
 */
export function settle(
  fields: FillableField[],
  suggestions: Suggestions | undefined,
  given: Answers,
  marks: SuggestedMarks,
  { today, starting }: { today: string; starting: boolean }
): Settled {
  const candidates = fields.filter((field) => {
    const mark = marks[field.field_key];

    return (suggestions?.[field.field_key]?.rules.length ?? 0) > 0 && (mark === 'filled' || (starting && mark === undefined));
  });
  if (suggestions === undefined || candidates.length === 0) return { answers: given, marks };

  let answers = { ...given };
  const following = candidates.filter((field) => marks[field.field_key] === 'filled' || isBlank(given[field.field_key]));
  for (const field of following) delete answers[field.field_key];

  for (let pass = 0; pass < PASSES_MAX; pass++) {
    const asked = fieldVisibility(fields, answers);
    const next = { ...answers };
    let moved = false;
    for (const field of following) {
      const key = field.field_key;
      const value = asked[key] === false ? undefined : suggestionFor(field, suggestions[key].rules, fields, next, today);
      if (sameAnswer(value, answers[key])) continue;
      moved = true;
      if (value === undefined) delete next[key];
      else next[key] = value;
    }
    answers = next;
    if (!moved) break;
  }

  const settledMarks: SuggestedMarks = {};
  for (const [key, mark] of Object.entries(marks)) if (mark !== 'filled') settledMarks[key] = mark;
  for (const field of candidates) {
    const key = field.field_key;
    if (isBlank(answers[key])) continue;
    // Something the workspace already filled in counts too, when it is what would be suggested.
    if (following.includes(field) || sameAnswer(answers[key], suggestionFor(field, suggestions[key].rules, fields, answers, today))) {
      settledMarks[key] = 'filled';
    }
  }

  return { answers, marks: settledMarks };
}

/** The marks once the person has answered `key` themselves. */
export function touched(suggestions: Suggestions | undefined, was: Settled, key: string, value: Answer | undefined): SuggestedMarks {
  if ((suggestions?.[key]?.rules.length ?? 0) === 0) return was.marks;
  const before = was.marks[key];
  const mark: SuggestedMark =
    before === undefined || before === 'own' ? 'own' : before !== 'changed' && sameAnswer(value, was.answers[key]) ? 'kept' : 'changed';

  return { ...was.marks, [key]: mark };
}

/** How many suggestions these questions keep and how many the person changed; undefined when there were none. */
export function countSuggestions(asked: FillableField[], marks: SuggestedMarks): { kept: number; changed: number } | undefined {
  const of = asked.map((field) => marks[field.field_key]);
  const kept = of.filter((mark) => mark === 'filled' || mark === 'kept').length;
  const changed = of.filter((mark) => mark === 'changed').length;

  return kept + changed > 0 ? { kept, changed } : undefined;
}

/** Whether an answer still has a blank of the starter text it began as. */
export function hasBlankLeft(quick: QuickAnswer[] | undefined, value: Answer | undefined): boolean {
  return (
    typeof value === 'string' &&
    BLANK.test(value) &&
    (quick ?? []).some((one) => Object.values(one.text ?? {}).some((text) => typeof text === 'string' && BLANK.test(text)))
  );
}
