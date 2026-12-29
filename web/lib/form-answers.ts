import type { Answer } from '@/components/forms/form-fields';
import type { TableRow } from '@/components/forms/form-field-kinds';

/** A table answer as its rows hold it: text and ticks, with a person's id as text. */
function rowsFrom(value: unknown[]): TableRow[] {
  return value
    .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null && !Array.isArray(row))
    .map((row) =>
      Object.fromEntries(
        Object.entries(row).flatMap(([column, cell]) =>
          typeof cell === 'string' || typeof cell === 'boolean'
            ? [[column, cell]]
            : typeof cell === 'number'
              ? [[column, String(cell)]]
              : []
        )
      )
    );
}

/**
 * Earlier answers as the fill page holds them. A signature is left out: whoever signed
 * signs the changed answers again. A file is `true` on an edit, which the server reads
 * as the one already attached, and left out of a new submission. A list of text and
 * numbers is a multiple choice: a choice such as 2025 was once stored as a number.
 */
export function answersFrom(
  data: Record<string, unknown> | [],
  fileKeys: Set<string>,
  editing: boolean
): Record<string, Answer> {
  const out: Record<string, Answer> = {};
  if (Array.isArray(data)) return out;
  for (const [key, value] of Object.entries(data)) {
    if (fileKeys.has(key)) {
      if (editing && value === true) out[key] = true;
      continue;
    }
    if (typeof value === 'string' || typeof value === 'boolean') out[key] = value;
    else if (typeof value === 'number') out[key] = String(value);
    else if (
      Array.isArray(value)
      && value.every((item) => typeof item === 'string' || typeof item === 'number')
    ) {
      out[key] = value.map(String);
    } else if (Array.isArray(value)) out[key] = rowsFrom(value);
  }
  return out;
}
