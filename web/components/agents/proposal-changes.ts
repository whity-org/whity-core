import { BILINGUAL, isLocalizedText, localizedText, localizedTextLanguage, type LocalizedText } from '@whity/ui/localized-text';
import type { ActionProposalChange } from '@whity/ui/action-proposal';
import type { DateWords } from './date-words';
import { ARABIC_FIELD_WORDS } from './field-words';
import { humanizeKey, impactPlanOf, type AgentProposal } from './proposals';

/**
 * The rows that say what a proposal changes, in words its reader reads
 * (WHIT-1965). The Approvals card, a list of calls, Edit and easy mode all use
 * these, so a value never shows as code in one of them. No React here.
 */

const isArabic = (language: string): boolean => language.toLowerCase().startsWith('ar');

/** A field's name in words: `due_date` → "Due date", or "تاريخ الاستحقاق" in Arabic. */
export function fieldLabel(key: string, language = 'en'): string {
  if (isArabic(language)) {
    const name = key.replace(/([a-z0-9])([A-Z])/g, '$1_$2').trim().replace(/[\s-]+/g, '_').toLowerCase();
    const word = (of: string) => (Object.hasOwn(ARABIC_FIELD_WORDS, of) ? ARABIC_FIELD_WORDS[of] : undefined);
    const ending = /_(ids?|minor|bp)$/.exec(name);
    const found = word(name) ?? (ending ? word(name.slice(0, ending.index)) : undefined);
    // 31200 under "Amount" would read as a hundred times too much: the label says how it is counted.
    const counted = ending?.[1] === 'minor' ? ' (بأصغر وحدة للعملة)' : ending?.[1] === 'bp' ? ' (من 10,000)' : '';
    if (found !== undefined) return found + counted;
  }
  return humanizeKey(key);
}

/** The two-language text a string holds as `{"ar": …, "en": …}`, or null when it is just text. */
function languagesIn(text: string): LocalizedText | null {
  if (!text.trimStart().startsWith('{')) return null;
  try {
    const value: unknown = JSON.parse(text);
    return isLocalizedText(value) ? value : null;
  } catch {
    return null;
  }
}

/** The language a text is looked up in: "ar-JO" reads Arabic, "en-GB" English. */
const base = (language: string): string => language.toLowerCase().split('-')[0];

/** A text as its reader reads it: one kept as `{"ar": …, "en": …}` is a text in two languages. */
export function readableText(text: string, language = 'en'): string {
  const languages = languagesIn(text);
  return languages === null ? text : localizedText(languages, base(language), null, '—');
}

/**
 * Any value in words: a two-language text in the reader's, a group as its fields.
 * `textLanguage` reads the texts in another language and keeps the reader's labels;
 * `dates` writes a date the workspace's way.
 */
export function readableValue(value: unknown, language = 'en', textLanguage = language, dates?: DateWords): string {
  const arabic = isArabic(language);
  if (value === null || value === undefined) return '—';
  if (typeof value === 'string') return dates?.(value) ?? readableText(value, textLanguage);
  if (typeof value === 'boolean') return arabic ? (value ? 'نعم' : 'لا') : value ? 'Yes' : 'No';
  if (typeof value !== 'object') return String(value);
  const comma = arabic ? '، ' : ', ';
  if (Array.isArray(value)) {
    const groups = value.some((one) => one !== null && typeof one === 'object' && !isLocalizedText(one));
    return value.map((one) => readableValue(one, language, textLanguage, dates)).join(groups ? (arabic ? '؛ ' : '; ') : comma);
  }
  if (isLocalizedText(value)) return localizedText(value, base(textLanguage), null, '—');
  const fields = Object.entries(value);
  return fields.length === 0
    ? '—'
    : fields.map(([key, one]) => `${fieldLabel(key, language)}: ${readableValue(one, language, textLanguage, dates)}`).join(comma);
}

/** What the reader's own language leaves out of a value written in more than one. */
export interface OtherTexts {
  /** The value in each language it is not shown in; every one a person could still miss. */
  also: { language: string; before?: string; after: string }[];
  /** Arabic or English that all of it lacks, or a part of it. The reader's own comes first. */
  missing: { language: string; part: boolean }[];
  /** The one language it is shown in instead, when all of the reader's is missing. */
  shownIn?: string;
}

function textsIn(value: unknown): LocalizedText[] {
  if (typeof value === 'string') {
    const languages = languagesIn(value);
    return languages === null ? [] : [languages];
  }
  if (value === null || typeof value !== 'object') return [];
  if (isLocalizedText(value)) return [value];
  return Object.values(value).flatMap(textsIn);
}

/**
 * What else a value says, so nobody approves a text they can't see: a harmless
 * Arabic name can stand beside an English one that says something else.
 * Undefined when nothing in it is written by language.
 */
export function otherTexts(change: { before?: unknown; after: unknown }, language = 'en', dates?: DateWords): OtherTexts | undefined {
  const texts = [...textsIn(change.before), ...textsIn(change.after)];
  if (texts.length === 0) return undefined;
  const reader = base(language);
  const has = (text: LocalizedText, code: string) => (text[code] ?? '').trim() !== '';
  const shown = texts.map((text) => localizedTextLanguage(text, reader));

  const codes = [...new Set([...BILINGUAL, ...texts.flatMap((text) => Object.keys(text))])];
  const also = codes
    .filter((code) => texts.some((text, index) => shown[index] !== code && has(text, code)))
    .map((code) => ({
      language: code,
      ...(change.before === undefined ? {} : { before: readableValue(change.before, language, code, dates) }),
      after: readableValue(change.after, language, code, dates),
    }));
  const missing = [...new Set([reader, ...BILINGUAL])]
    .map((code) => ({ language: code, lacking: texts.filter((text) => !has(text, code)).length }))
    .filter(({ lacking }) => lacking > 0)
    .map((one) => ({ language: one.language, part: one.lacking < texts.length }));
  const instead = [...new Set(shown)];
  return {
    also,
    missing,
    ...(texts.every((text) => !has(text, reader)) && instead.length === 1 && instead[0] !== null ? { shownIn: instead[0] } : {}),
  };
}

/** The server's own rule for a list (`ProposalList::HIDDEN`): the name stays, the value is covered. */
const HIDDEN = /password|secret|token|code|hash/i;

export function covered(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(covered);
  if (value === null || typeof value !== 'object') return value;
  return Object.fromEntries(Object.entries(value).map(([key, one]) => [key, HIDDEN.test(key) ? '•••' : covered(one)]));
}

/** A row of the card, with what its other languages say. */
export interface ReadableChange extends ActionProposalChange {
  before?: string;
  after: string;
  others?: OtherTexts;
}

/**
 * What will change. A `diff` the operation previewed wins: a list of
 * `{label|field, before, after}`. Without one, the arguments the agent will
 * send are the change: one row per argument, with no "before".
 */
export function proposalChanges(proposal: Pick<AgentProposal, 'tool' | 'diff' | 'arguments'>, language = 'en', dates?: DateWords): ReadableChange[] {
  // An impact plan has its own rows (ImpactPlanView), never the manifest as text.
  if (impactPlanOf(proposal) !== null) return [];
  const diff = proposal.diff as unknown;
  const rows = Array.isArray(diff)
    ? diff
        .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
        .map((row) => ({ key: String(row.label ?? row.field ?? ''), before: row.before, after: row.after }))
    : Object.entries((proposal.arguments ?? {}) as Record<string, unknown>).map(([key, after]) => ({ key, before: undefined, after }));
  return rows.map(({ key, before, after }) => ({
    label: fieldLabel(key, language),
    before: before === undefined ? undefined : readableValue(before, language, language, dates),
    after: readableValue(after, language, language, dates),
    others: otherTexts({ before, after }, language, dates),
  }));
}
