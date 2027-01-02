/**
 * What both ways of filling a form check before going on, and how they take somebody
 * to the question that stopped them: required answers, and required cells of a table
 * row that was started. The server checks everything again.
 */

import { useTranslation } from '@whity/features/i18n';
import { localizedText } from '@whity/ui/localized-text';
import type { Answer } from '@/components/forms/form-fields';
import type { TableRow } from '@/components/forms/form-field-kinds';
import type { FillableField } from '@/components/forms/form-fill';
import { hasBlankLeft, type Suggestions } from '@/components/forms/suggestions';

export function hasText(value: unknown): boolean {
  if (typeof value === 'string') return value.trim() !== '';

  return value !== undefined && value !== null && value !== false;
}

export function isUnanswered(field: FillableField, value: Answer | undefined): boolean {
  if (field.field_type === 'checkbox') return value !== true;
  if (value === undefined) return true;
  if (typeof value === 'string') return value.trim() === '';
  // A row with nothing typed in it is dropped by the server, so it can't answer.
  if (field.field_type === 'repeating') {
    return !Array.isArray(value) || !(value as TableRow[]).some((row) => Object.values(row).some(hasText));
  }
  if (field.field_type === 'signature') {
    return typeof value !== 'object' || !('name' in value) || !hasText(value.name);
  }

  return Array.isArray(value) && value.length === 0;
}

/** The id a table cell's control carries, as form-fields names it. */
export function cellId(fieldKey: string, rowIndex: number, columnKey: string): string {
  return `field-${fieldKey}-${rowIndex}-${columnKey}`;
}

/**
 * Moves to a question: scrolls it into view and focuses its first control, or
 * `controlId` inside it (an empty cell of a table row).
 */
export function focusQuestion(fieldKey: string, controlId?: string) {
  const question = document.getElementById(`question-${fieldKey}`);
  if (question === null) return;
  const target = controlId !== undefined ? document.getElementById(controlId) : null;
  if (target !== null && question.contains(target)) {
    target.scrollIntoView?.({ block: 'center' });
    target.focus({ preventScroll: true });

    return;
  }
  question.scrollIntoView?.({ block: 'center' });
  // A file question's own box is out of sight: its button stands for it.
  const control = question.querySelector<HTMLElement>('[data-choose-files]') ?? question.querySelector<HTMLElement>(
    'input:not([type="hidden"]):not([hidden]):not([disabled]), textarea, select, button:not([disabled]), [tabindex]:not([tabindex="-1"])'
  );
  (control ?? question).focus({ preventScroll: true });
}

/** The first required cell left empty in a row that has something in it. */
function emptyRequiredCell(
  field: FillableField,
  value: Answer | undefined,
  language: 'ar' | 'en'
): { row: number; column: string; label: string } | null {
  if (field.field_type !== 'repeating' || !Array.isArray(value)) return null;
  const columns = field.validation?.columns ?? [];
  const rows = value as TableRow[];
  for (let row = 0; row < rows.length; row++) {
    if (!Object.values(rows[row] ?? {}).some(hasText)) continue;
    for (const column of columns) {
      if (column.required === true && !hasText(rows[row][column.key])) {
        return { row, column: column.key, label: localizedText(column.label, language) || column.key };
      }
    }
  }

  return null;
}

export interface CheckResult {
  /** What is wrong, by question. */
  errors: Record<string, string>;
  /** Where in the question to land: the empty cell of a table row, by question. */
  targets: Record<string, string>;
}

export function useAnswerChecks(labelOf: (fieldKey: string) => string, language: 'ar' | 'en', suggestions?: Suggestions) {
  const t = useTranslation('forms');

  return (toCheck: FillableField[], answers: Record<string, Answer>): CheckResult => {
    const errors: Record<string, string> = {};
    const targets: Record<string, string> = {};
    for (const field of toCheck) {
      const key = field.field_key;
      if (field.is_required && isUnanswered(field, answers[key])) {
        errors[key] =
          field.field_type === 'checkbox'
            ? t('refusal.mustBeTicked', '{label} must be ticked.', { label: labelOf(key) })
            : field.field_type === 'file'
              ? t('files.missing', 'Add at least one file here, then try again.')
              : t('refusal.required', '{label} is required.', { label: labelOf(key) });
        continue;
      }
      // A starter text nobody finished isn't an answer (WHIT-1710).
      if (hasBlankLeft(suggestions?.[key]?.quick, answers[key])) {
        errors[key] = t('refusal.blankLeft', '{label} still has a blank (___) to fill in.', { label: labelOf(key) });
        continue;
      }
      // A row somebody started must have its required cells, as the server checks.
      const cell = emptyRequiredCell(field, answers[key], language);
      if (cell !== null) {
        errors[key] = t('fill.rowCellRequired', '{label}, row {row}: {column} is required.', {
          label: labelOf(key),
          row: cell.row + 1,
          column: cell.label,
        });
        targets[key] = cellId(key, cell.row, cell.column);
      }
    }

    return { errors, targets };
  };
}
