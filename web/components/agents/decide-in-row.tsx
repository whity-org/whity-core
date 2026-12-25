'use client';

/**
 * What a person may approve from a row, on Home and in the Inbox, from a card in
 * a chat and in easy mode, and what is shown of it there (WHIT-1816, WHIT-2039).
 * One place, so they never differ.
 *
 * A row decides only what stays inside the workspace, can be undone, and is
 * shown there in full. Everything else opens: what reaches a customer or moves
 * money, and anything this can't put in plain words.
 */

import { useTranslation } from '@whity/features/i18n';
import { impactPlanOf, opensAlone, type AgentProposal } from './proposals';

/**
 * What a call with an undo may touch and still never leave the workspace. A
 * reply to a customer can be undone too, but only until it is sent, and a row
 * can't say who it goes to; a plugin's call may reach anywhere.
 */
const STAYS_INSIDE = ['contacts', 'forms', 'tags', 'fields'];

/** The fields a row has a word for. A change to any other one opens. */
const FIELDS = ['name', 'contact_person', 'email', 'mobile', 'phone', 'address', 'notes', 'job_title', 'website', 'description', 'tags'] as const;
type Field = (typeof FIELDS)[number];

/** More, or longer, than this is read on the proposal's own page. */
const MOST_CHANGES = 3;
const LONGEST = 120;

export interface RowChange {
  field: Field;
  before?: string;
  after: string;
}

/** A value in plain sight, or null when a row can't show all of it. */
function shown(value: unknown): string | null {
  const text = Array.isArray(value) && value.every((one) => typeof one === 'string') ? value.join(', ') : value;
  return (typeof text === 'string' || typeof text === 'number') && String(text).length <= LONGEST ? String(text) : null;
}

/**
 * What approving it would change, all of it, for a row that also shows its
 * subject. Null when that is not the whole story: the record has no name here,
 * or a change has no plain word, or there are too many. Then it is opened.
 */
export function changesInFull(proposal: AgentProposal): RowChange[] | null {
  if (proposal.previewFailed) return null;
  const previewed = proposal.diff as unknown;
  if (previewed !== null && previewed !== undefined && !Array.isArray(previewed)) return null;
  const { id, ...args } = (proposal.arguments ?? {}) as Record<string, unknown>;
  // It acts on a record: the row has to say which one.
  if (id !== undefined && !proposal.subject) return null;
  const rows = Array.isArray(previewed)
    ? previewed.map((row: { field?: unknown; label?: unknown; before?: unknown; after?: unknown }) => ({ field: String(row?.field ?? row?.label ?? ''), before: row?.before, after: row?.after }))
    : Object.entries(args).map(([field, after]) => ({ field, before: undefined, after }));
  if (rows.length > MOST_CHANGES || (rows.length === 0 && !proposal.subject)) return null;

  const changes: RowChange[] = [];
  for (const row of rows) {
    const field = FIELDS.find((one) => one === row.field.toLowerCase());
    const after = shown(row.after);
    const before = row.before === undefined || row.before === null ? undefined : shown(row.before);
    if (field === undefined || after === null || before === null) return null;
    changes.push({ field, before, after });
  }
  return changes;
}

/** The changes of a proposal a row may decide by itself; null when the person has to open it. */
export function changesInRow(proposal: AgentProposal): RowChange[] | null {
  const staysInside = proposal.permissions.length > 0 && proposal.permissions.every((permission) => STAYS_INSIDE.includes(permission.split(':')[0]));
  if (proposal.status !== 'waiting' || opensAlone(proposal) || proposal.agentPaused || impactPlanOf(proposal) !== null) return null;
  if (!staysInside || !proposal.undoWindowSeconds) return null;
  return changesInFull(proposal);
}

/** What a person calls each field a row can show. */
export function useRowFieldNames(): Record<Field, string> {
  const t = useTranslation('common');
  return {
    name: t('agents.row.field.name', 'Name'),
    contact_person: t('agents.row.field.contactPerson', 'Contact person'),
    email: t('agents.row.field.email', 'Email'),
    mobile: t('agents.row.field.mobile', 'Mobile'),
    phone: t('agents.row.field.phone', 'Phone'),
    address: t('agents.row.field.address', 'Address'),
    notes: t('agents.row.field.notes', 'Notes'),
    job_title: t('agents.row.field.jobTitle', 'Job title'),
    website: t('agents.row.field.website', 'Website'),
    description: t('agents.row.field.description', 'Description'),
    tags: t('agents.row.field.tags', 'Tags'),
  };
}

/** One change: the value before, when it is known, and the value after. */
export function RowChangeValue({ change }: { change: RowChange }) {
  const t = useTranslation('common');
  return (
    <>
      {change.before !== undefined && (
        <>
          <bdi>{change.before}</bdi> {t('agents.row.to', 'to')}{' '}
        </>
      )}
      <bdi className="text-foreground">{change.after}</bdi>
    </>
  );
}

/** The changes under a row's title, every one in full. */
export function RowChanges({ changes }: { changes: RowChange[] }) {
  const names = useRowFieldNames();
  return changes.map((change) => (
    <p key={change.field} className="text-sm break-words text-muted-foreground">
      {names[change.field]}: <RowChangeValue change={change} />
    </p>
  ));
}
