import { isLocalizedText, localizedText } from '@whity/ui/localized-text';
import type { ActionProposalChange } from '@whity/ui/action-proposal';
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

/** A text as its reader reads it: one kept as `{"ar": …, "en": …}` is a text in two languages. */
export function readableText(text: string, language = 'en'): string {
  if (!text.trimStart().startsWith('{"')) return text;
  try {
    const value: unknown = JSON.parse(text);
    return isLocalizedText(value) ? localizedText(value, isArabic(language) ? 'ar' : language, null, '—') : text;
  } catch {
    return text;
  }
}

/** Any value in words: a two-language text in the reader's, a group as its fields. */
export function readableValue(value: unknown, language = 'en'): string {
  const arabic = isArabic(language);
  if (value === null || value === undefined) return '—';
  if (typeof value === 'string') return readableText(value, language);
  if (typeof value === 'boolean') return arabic ? (value ? 'نعم' : 'لا') : value ? 'Yes' : 'No';
  if (typeof value !== 'object') return String(value);
  const comma = arabic ? '، ' : ', ';
  if (Array.isArray(value)) {
    const groups = value.some((one) => one !== null && typeof one === 'object' && !isLocalizedText(one));
    return value.map((one) => readableValue(one, language)).join(groups ? (arabic ? '؛ ' : '; ') : comma);
  }
  if (isLocalizedText(value)) return localizedText(value, isArabic(language) ? 'ar' : language, null, '—');
  const fields = Object.entries(value);
  return fields.length === 0 ? '—' : fields.map(([key, one]) => `${fieldLabel(key, language)}: ${readableValue(one, language)}`).join(comma);
}

/**
 * What will change. A `diff` the operation previewed wins: a list of
 * `{label|field, before, after}`. Without one, the arguments the agent will
 * send are the change: one row per argument, with no "before".
 */
export function proposalChanges(proposal: AgentProposal, language = 'en'): ActionProposalChange[] {
  // An impact plan has its own rows (ImpactPlanView), never the manifest as text.
  if (impactPlanOf(proposal) !== null) return [];
  const diff = proposal.diff as unknown;
  if (Array.isArray(diff)) {
    return diff
      .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
      .map((row) => ({
        label: fieldLabel(String(row.label ?? row.field ?? ''), language),
        before: row.before === undefined ? undefined : readableValue(row.before, language),
        after: readableValue(row.after, language),
      }));
  }
  return Object.entries((proposal.arguments ?? {}) as Record<string, unknown>).map(([key, value]) => ({
    label: fieldLabel(key, language),
    after: readableValue(value, language),
  }));
}
