'use client';

/**
 * The question kinds that hold more than one value: a table of rows and a signature. Drawn from {@link FormField}, which also draws each cell of a row.
 */

import type { ReactNode } from 'react';
import { Button } from '@whity/ui/button';
import { Input } from '@whity/ui/input';
import { useTranslation } from '@whity/features/i18n';
import { SignaturePad, type SignatureAppearance } from '@/components/documents/signature-drawing';
import type { Answer, FormFieldSpec, LocalizedText } from '@/components/forms/form-fields';

export interface TableColumn {
  key: string;
  type: string;
  label: LocalizedText | string;
  required?: boolean;
  options?: FormFieldSpec['options'];
}

export type TableRow = Record<string, Answer>;

/**
 * A table the person adds rows to. It always shows at least one row to type into,
 * and the server drops a row left blank, so an untouched row is not an answer.
 */
export function RepeatingField({
  value,
  maxRows,
  onChange,
  renderCell,
}: {
  value: TableRow[];
  maxRows: number;
  onChange: (value: TableRow[]) => void;
  renderCell: (row: TableRow, onCell: (next: TableRow) => void, rowIndex: number) => ReactNode;
}) {
  const t = useTranslation('forms');
  const rows = value.length > 0 ? value : [{}];

  return (
    <div className="space-y-3">
      {rows.map((row, index) => (
        <fieldset key={index} className="space-y-3 rounded-xl border border-border/60 p-3">
          <div className="flex items-center justify-between gap-3">
            <legend className="text-sm font-medium">{t('field.row', 'Row {number}', { number: index + 1 })}</legend>
            {rows.length > 1 && (
              <Button type="button" variant="ghost" size="sm" onClick={() => onChange(rows.filter((_, other) => other !== index))}>
                {t('field.removeRow', 'Remove row')}
              </Button>
            )}
          </div>
          {renderCell(row, (next) => onChange(rows.map((other, at) => (at === index ? next : other))), index)}
        </fieldset>
      ))}
      <Button type="button" variant="outline" size="sm" disabled={rows.length >= maxRows} onClick={() => onChange([...rows, {}])}>
        {t('field.addRow', 'Add a row')}
      </Button>
    </div>
  );
}

/**
 * A signature: the typed name, and (design 3.4, FP.7) the signature drawn on a
 * touch screen, which the printout shows beside "Confirmed in Whity". Drawing is
 * optional, so nobody without a pointer is stuck; the time is the server's.
 */
export function SignatureField({
  id,
  required,
  value,
  drawing,
  onChange,
}: {
  id: string;
  required: boolean;
  value: string;
  drawing?: SignatureAppearance | null;
  onChange: (name: string, drawing: SignatureAppearance | null) => void;
}) {
  const t = useTranslation('forms');

  return (
    <div className="space-y-1.5">
      <Input id={id} type="text" aria-required={required} autoComplete="name" value={value} onChange={(event) => onChange(event.target.value, drawing ?? null)} />
      <p className="text-xs text-muted-foreground">
        {t('field.signatureNote', 'Typing your full name here counts as your signature. The time is recorded when you send this form.')}
      </p>
      <div className="space-y-1.5 pt-2">
        <p className="text-sm font-medium">{t('field.signatureDraw', 'Draw your signature (optional)')}</p>
        <SignaturePad value={drawing ?? null} onChange={(next) => onChange(value, next)} />
        <p className="text-xs text-muted-foreground">
          {t('field.signatureDrawNote', 'With a finger, a pen or the mouse. It prints beside your name on the form’s record.')}
        </p>
      </div>
    </div>
  );
}
