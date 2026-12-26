/**
 * Two people editing one record (WHIT-1986): the version of the record a
 * person opened, and the server's answer when somebody saved it meanwhile.
 *
 * The server side is `Whity\Sdk\Http\RecordVersion`. A record without a
 * version is saved without one, as before.
 */

/** The key the server puts a record's version under. */
export const RECORD_VERSION_KEY = '_version';

/** A save that was refused because the record changed since it was opened. */
export interface RecordConflict {
  /** The record as it is now, with its version. */
  current: Record<string, unknown>;
  /** Who saved it, when the server knows. */
  savedBy: string | null;
  savedAt: string | null;
}

function objectOrNull(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function textOrNull(value: unknown): string | null {
  return typeof value === 'string' && value !== '' ? value : null;
}

/** `If-Match` for a record, or nothing when it carries no version. */
export function versionHeader(record: Record<string, unknown> | null): Record<string, string> {
  const version = record?.[RECORD_VERSION_KEY];
  if (typeof version === 'string' && /^[\w.:-]+$/.test(version)) {
    return { 'If-Match': `"${version}"` };
  }
  // The sync engine counts in `version`. Text there is a plugin's own field,
  // such as an app's version, and may hold what a header can't.
  const count = record?.['version'];
  return typeof count === 'number' ? { 'If-Match': `"${count}"` } : {};
}

/** The conflict in a refused save, or null when it was refused for another reason. */
export function conflictOf(status: number, body: unknown): RecordConflict | null {
  const answer = objectOrNull(body);
  if (status !== 409 || answer === null) {
    return null;
  }
  const details = objectOrNull(answer['details']);
  if (details?.['reason'] === 'record_changed') {
    const current = objectOrNull(answer['current']);
    return current === null
      ? null
      : {
          current,
          savedBy: textOrNull(details['savedBy']),
          savedAt: textOrNull(details['savedAt']),
        };
  }
  // The sync engine's answer. A record deleted meanwhile has nothing to keep.
  const item = objectOrNull(answer['serverItem']);
  return item === null || textOrNull(item['deletedAt']) !== null
    ? null
    : { current: item, savedBy: null, savedAt: textOrNull(item['updatedAt']) };
}

const same = (a: unknown, b: unknown): boolean =>
  JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

/**
 * What the form holds once the other person's save is known: a field this
 * person changed keeps what they typed, any other takes the saved value, so
 * saving doesn't undo a change they never saw.
 */
export function keepMine<T>(
  mine: Record<string, T>,
  opened: Record<string, T>,
  theirs: Record<string, T>
): Record<string, T> {
  const kept: Record<string, T> = { ...mine };
  for (const name of new Set([...Object.keys(opened), ...Object.keys(theirs)])) {
    if (!same(mine[name], opened[name])) {
      continue;
    }
    if (name in theirs) {
      kept[name] = theirs[name];
    } else {
      delete kept[name];
    }
  }
  return kept;
}

/** The fields the other person changed. */
export function changedNames(
  names: string[],
  opened: Record<string, unknown>,
  theirs: Record<string, unknown>
): string[] {
  return names.filter((name) => !same(opened[name], theirs[name]));
}
