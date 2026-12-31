import type { DateWords } from './date-words';
import { otherTexts, proposalChanges, readableText, type OtherTexts, type ReadableChange } from './proposal-changes';
import type { AgentProposal } from './proposals';

export type ListItem = NonNullable<AgentProposal['items']>[number];

export interface ListItemWords {
  /** What it acts on, or null when nothing names it: show its number then. */
  name: string | null;
  /** What the name says in the languages it is not shown in. */
  nameOthers?: OtherTexts;
  /** What it changes, without the row that is the name already. */
  details: ReadableChange[];
}

/**
 * One call of a list in words, the same on the list and one at a time. With no
 * preview it is all the call carries: a name says which record, not what is done
 * to it. Only the id goes, when the name stands for it (WHIT-2008).
 */
export function listItemWords(proposal: AgentProposal, item: ListItem, language: string | undefined, dates: DateWords): ListItemWords {
  const name = item.name ? readableText(item.name, language) : null;
  const { id: record, ...rest } = (item.arguments ?? {}) as Record<string, unknown>;
  const carried = name || record === undefined ? rest : { id: record, ...rest };
  const nameOthers = item.name ? otherTexts({ after: item.name }, language) : undefined;
  const details = proposalChanges({ ...proposal, diff: item.diff, arguments: carried }, language, dates).filter(
    (change) => change.before != null || change.after !== name || JSON.stringify(change.others) !== JSON.stringify(nameOthers),
  );
  return { name, nameOthers, details };
}

/** The fields that say what something is called, so the heading can stand for them. */
const TITLES = new Set(['name', 'title', 'text', 'subject', 'label', 'summary']);

/**
 * What the call sends that its card doesn't say yet (WHIT-2310). A field goes only
 * when exactly its value already stands there: the name as the heading, "high" as
 * "High priority", or the same row of the preview. The id of a record the preview
 * names goes to `ids`, for Show technical details. Whatever differs, or nothing
 * else shows, stays: an id with no known name too.
 */
export function sentWords(
  proposal: AgentProposal,
  item: ListItem,
  shown: { highPriority: boolean },
  language: string | undefined,
  dates: DateWords,
): { sent: ReadableChange[]; ids: ReadableChange[] } {
  const diff = item.diff as unknown;
  const preview = (Array.isArray(diff) ? diff : [])
    .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null)
    .map((row) => ({ key: String(row.label ?? row.field ?? ''), after: row.after }));
  const sent: Record<string, unknown> = {};
  const ids: Record<string, unknown> = {};
  for (const [key, value] of Object.entries((item.arguments ?? {}) as Record<string, unknown>)) {
    if (typeof value === 'string' && value === item.name) {
      if (!TITLES.has(key)) sent[key] = value;
    } else if (key === 'priority' && value === 'high' && shown.highPriority) {
      continue;
    } else if (typeof value === 'string' && preview.some((row) => row.key === key && row.after === value)) {
      continue;
    } else if (key.endsWith('_id') && preview.some((row) => row.key === key.slice(0, -3) && typeof row.after === 'string' && row.after.trim() !== '')) {
      ids[key] = value;
    } else {
      sent[key] = value;
    }
  }
  const read = (carried: Record<string, unknown>) => proposalChanges({ ...proposal, diff: null, arguments: carried }, language, dates);
  return { sent: read(sent), ids: read(ids) };
}
