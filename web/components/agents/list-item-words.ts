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

/** Everything the call sends, exactly as it was sent. */
export function sentWords(proposal: AgentProposal, item: ListItem, language: string | undefined, dates: DateWords): ReadableChange[] {
  return proposalChanges({ ...proposal, diff: null, arguments: item.arguments }, language, dates);
}
