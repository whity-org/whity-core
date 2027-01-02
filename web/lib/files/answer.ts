/**
 * The files an answer holds (WHIT-2078). A question for one file answers with a
 * reference, one for several with a list of them.
 */

/** A file already on the submission, when nothing more is known of it: the whole answer stays as it is. */
export const KEPT = 'kept';
/** A file sent before, by its number. Only the page writes it so; see {@link withEarlier}. */
const KEEP = 'keep:';

export const keepReference = (id: number): string => `${KEEP}${id}`;
export const isEarlier = (reference: string): boolean => reference === KEPT || reference.startsWith(KEEP);

export function heldIn(value: unknown): string[] {
  if (value === true) return [KEPT];
  if (typeof value === 'string') return value.trim() === '' ? [] : [value];

  return Array.isArray(value) ? value.filter((one): one is string => typeof one === 'string' && one !== '') : [];
}

export function answerOf(held: readonly string[], max: number): string | string[] {
  return max > 1 ? [...held] : (held[0] ?? '');
}

/** The answer with one more file, in the place of `replaces` when it is still there. */
export function withFile(value: unknown, reference: string, max: number, replaces?: string): string | string[] {
  const held = heldIn(value).filter((one) => one !== reference);
  const at = replaces === undefined ? -1 : held.indexOf(replaces);
  if (at >= 0) held[at] = reference;
  else held.push(reference);

  return answerOf(max > 1 ? held.filter((one) => one !== KEPT) : [reference], max);
}

/** The files a submission holds, as the server lists them to the person who sent it. */
export interface EarlierFile {
  id: number;
  field_key: string;
  filename: string | null;
  byte_size: number;
}

/** Each question's earlier files, as the page holds them. */
export function earlierAnswers(files: readonly EarlierFile[], maxOf: (fieldKey: string) => number): Record<string, string | string[]> {
  const held: Record<string, string[]> = {};
  for (const file of files) (held[file.field_key] ??= []).push(keepReference(file.id));

  // More files than the question takes now, or a question for one file with several: all of them stay.
  return Object.fromEntries(Object.entries(held).map(([key, list]) => [key, list.length > 1 ? list : answerOf(list, maxOf(key))]));
}

/**
 * Which file they had sent each new one took the place of, because they pressed Replace
 * on it (WHIT-2337): new reference => the earlier file's number. Never guessed.
 */
export type Replaced = Record<string, number>;

const earlierId = (reference: string): number | undefined => (reference.startsWith(KEEP) ? Number(reference.slice(KEEP.length)) : undefined);

/** One more. Replacing a file that isn't sent yet still points to the one that was. */
export function alsoReplaced(replaced: Replaced, reference: string, by: string): Replaced {
  const id = earlierId(reference) ?? replaced[reference];

  return id === undefined ? replaced : { ...replaced, [by]: id };
}

/** What saved changes say about it. */
export function replacedIn(saved: Record<string, unknown>): Replaced {
  const entries = Object.values(saved).flatMap((value) => (typeof value === 'object' && value !== null && 'files' in value && Array.isArray(value.files) ? (value.files as unknown[]) : []));

  return Object.fromEntries(entries.flatMap((one) => (isReplacement(one) ? [[one.file, one.replaces]] : [])));
}

const isReplacement = (one: unknown): one is { file: string; replaces: number } =>
  typeof one === 'object' && one !== null && 'file' in one && typeof one.file === 'string' && 'replaces' in one && typeof one.replaces === 'number';

const same = (a: readonly string[], b: readonly string[]) => a.length === b.length && a.every((one, at) => one === b[at]);

/**
 * Answers of a submission that came back, as the server takes them. A question whose
 * files nobody touched says `true`, as it always has: they stay. One they changed says
 * file by file what it holds now, and only that can take an earlier file away.
 */
export function withEarlier<T>(
  answers: Record<string, T>,
  earlier: Record<string, string | string[]>,
  replaced: Replaced = {}
): Record<string, T | true | { files: Array<string | { keep: number } | { file: string; replaces: number }> }> {
  return Object.fromEntries(
    Object.entries(answers).map(([key, value]) => {
      const before = earlier[key] === undefined ? [] : heldIn(earlier[key]);
      const held = heldIn(value);
      if (before.length === 0 || value === true) return [key, value];
      if (same(held, before)) return [key, true];

      return [
        key,
        {
          files: held.map((one) => {
            const keep = earlierId(one);
            if (keep !== undefined) return { keep };
            const replaces = replaced[one];
            // Only a file that was under this question, and no longer is.
            const out = replaces !== undefined && before.includes(keepReference(replaces)) && !held.includes(keepReference(replaces));

            return out ? { file: one, replaces } : one;
          }),
        },
      ];
    })
  );
}

/** The other way: changes that were saved and not sent, as the page holds them. */
export function fromEarlier<T>(saved: Record<string, T>, earlier: Record<string, string | string[]>, maxOf: (fieldKey: string) => number): Record<string, T | string | string[]> {
  return Object.fromEntries(
    Object.entries(saved).map(([key, value]) => {
      const files = typeof value === 'object' && value !== null && 'files' in value && Array.isArray(value.files) ? (value.files as unknown[]) : null;
      if (files !== null) {
        const held = files.flatMap((one) => {
          if (typeof one === 'string') return [one];
          if (isReplacement(one)) return [one.file];
          const id = typeof one === 'object' && one !== null && 'keep' in one ? Number(one.keep) : 0;

          return id > 0 ? [keepReference(id)] : [];
        });

        return [key, held.length > 1 ? held : answerOf(held, maxOf(key))];
      }
      // Saved before a file could be taken out: nothing, or `true`, leaves what was sent.
      return [key, earlier[key] !== undefined && (value === true || heldIn(value).length === 0) ? earlier[key] : value];
    })
  );
}
