import { type ReactNode } from 'react';

/** What a control needs to show its line of help and to be read out with it. */
export interface FieldHelp {
  /** For the control's `aria-describedby`: the help, then the error when there is one. */
  describedBy: string | undefined;
  /** For the element that shows the error; undefined without help. */
  errorId: string | undefined;
  /** The line itself, to place under the control. */
  line: ReactNode;
}

const NONE: FieldHelp = { describedBy: undefined, errorId: undefined, line: null };

/**
 * The line of help a plugin wrote for one of its form fields (SDK 1.279), on
 * block screens and on the generated forms alike. It is plain text: React
 * escapes it, and nothing reads it as HTML or Markdown. A field without help
 * gets nothing at all, so it is drawn exactly as before.
 *
 * `id` has to be unique on the page. `spaceBelow` is for block forms, whose
 * fields can stand close together: without it the line reads as the next field's.
 */
export function fieldHelp(id: string, help: string | undefined, error: string | undefined, spaceBelow = false): FieldHelp {
  if (typeof help !== 'string' || help.trim() === '') {
    return NONE;
  }
  const helpId = `${id}-help`;
  const errorId = `${id}-error`;
  return {
    describedBy: error ? `${helpId} ${errorId}` : helpId,
    errorId,
    line: (
      <p id={helpId} data-slot="field-help" className={`text-xs break-words text-muted-foreground${spaceBelow ? ' mb-3' : ''}`}>
        {help}
      </p>
    ),
  };
}
