'use client';

import { useCallback, useLayoutEffect, useRef } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

type Details = Readonly<Record<string, unknown>>;

/** What a refused save, a refused print of labels, or a document that couldn't be made, says by its code. */
export function usePaperWords(): (details: Details) => Record<string, string> {
  const t = useTranslation('documents');

  return useCallback(
    (details) => {
      const max = Number(details.max ?? 0);
      const column = String(details.column ?? '');
      const first = Array.isArray(details.missing) ? (details.missing[0] as { label?: unknown } | undefined) : undefined;
      return {
        not_allowed: t('paperRefused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        document_gone: t('paperRefused.documentGone', 'This document isn’t here any more.'),

        // Saving in the editor.
        template_gone: t('paperRefused.documentGone', 'This document isn’t here any more.'),
        text_long: t('paperRefused.titleLong', 'The title is too long. Use at most {max} characters.', { max }),
        blocks_many: t('paperRefused.blocksMany', 'This document is too long. It can hold at most {max} blocks.', { max }),

        // Printing labels.
        pdf_off: t('paperRefused.pdfOff', 'Making PDFs is turned off here. Ask an administrator to turn it on.'),
        pdf_unavailable: t('paperRefused.pdfUnavailable', 'PDFs can’t be made right now. Try again later, or ask an administrator.'),
        sheet_unpublished: t('paperRefused.sheetUnpublished', 'Publish this label sheet first, then print it.'),
        sheet_no_grid: t('paperRefused.sheetNoGrid', 'Choose the label paper for this sheet first.'),
        records_many: t('paperRefused.recordsMany', 'Too many labels for one print. The most is {max}.', { max }),
        record_gone: t('paperRefused.recordGone', 'One of the records you chose isn’t here any more. Choose again.'),
        labels_missing: t('paperRefused.labelsMissing', 'Some labels have empty fields that are needed. The first is label {n}.', { n: Number(first?.label ?? 0) }),
        print_limit: t('paperRefused.printLimit', 'This workspace has made all the PDFs its plan allows for now.'),
        print_layout_unsupported: t('paperRefused.printLayout', 'The print service here is older and can’t print labels with a dark band yet. Choose the plain arrangement, or ask an administrator to update it.'),
        print_rejected: t('paperRefused.printRejected', 'These labels couldn’t be printed. Try fewer labels, or smaller pictures.'),

        // The file the labels come from.
        csv_empty: t('paperRefused.csvEmpty', 'This file is empty. Choose another one.'),
        csv_large: t('paperRefused.csvLarge', 'This file is too large. The most is {max} MB.', { max }),
        csv_encoding: t('paperRefused.csvEncoding', 'The letters in this file can’t be read. Save it as CSV UTF-8, then choose it again.'),
        csv_no_match: t('paperRefused.csvNoMatch', 'Match at least one column to a field.'),
        csv_unreadable: t('paperRefused.csvUnreadable', 'This file can’t be read. Save it as CSV, then choose it again.'),
        csv_no_header: t('paperRefused.csvNoHeader', 'The first row has to hold the names of the columns.'),
        csv_column_gone: t('paperRefused.csvColumnGone', 'The file has no column “{column}”. Choose the file again.', { column }),
        csv_field_gone: t('paperRefused.csvFieldGone', 'The field chosen for the column “{column}” isn’t on this label any more. Choose another one.', { column }),
        csv_rows_many: t('paperRefused.csvRowsMany', 'This file has too many rows. The most is {max}. Print it in parts.', { max }),
        csv_no_rows: t('paperRefused.csvNoRows', 'The file has no rows under the names of the columns.'),

        // Making a document from a template.
        template_unpublished: t('paperRefused.templateUnpublished', 'This template isn’t published yet. Publish it first.'),
        concurrent_edit: t('paperRefused.concurrentEdit', 'Somebody changed this document just now. Try again.'),
        missing_fields: t('paperRefused.missingFields', 'Some needed fields are empty.'),
        field_conflict: t('paperRefused.fieldConflict', 'Some fields already have a value from the record, so they can’t be changed here. Load the page again.'),
        unprintable_block: t('paperRefused.unprintableBlock', 'Part of this document can’t be printed, perhaps because its plugin is off. Open the document and check it.'),
        value_long: t('paperRefused.valueLong', 'A value is too long. Use at most {max} characters.', { max }),
        fields_changed: t('paperRefused.fieldsChanged', 'The fields of this template have changed. Load the page again.'),
        record_needed: t('paperRefused.recordNeeded', 'Choose the record this document is for.'),
      };
    },
    [t]
  );
}

/**
 * Why a document wasn't saved or made, or labels didn't print, in the reader's language (#3480).
 * Always the same function: the editor loads its document again when it gets a new one.
 */
export function usePaperRefusal(): (answer: unknown, fallback: string, status: number) => string {
  const words = usePaperWords();
  const language = useLanguageCode();
  const now = useRef({ words, language });
  useLayoutEffect(() => {
    now.current = { words, language };
  }, [words, language]);

  return useCallback((answer, fallback, status) => {
    const details = (answer as { details?: Details | null } | null | undefined)?.details ?? {};
    return refusedText(answer, now.current.language, now.current.words(details), fallback, status);
  }, []);
}
