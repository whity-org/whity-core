'use client';

/**
 * A form that asks for the same paper in two places should take one upload. Under a
 * file question with no answer yet, this offers what they already attached to the
 * form's other questions. The answer is the same reference, so nothing is sent again.
 */

import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import type { Answer, KnownFiles } from '@/components/forms/form-fields';
import { isEarlier } from '@/lib/files/answer';

export interface AttachedFile {
  reference: string;
  name: string;
}

/** Files attached to the other questions, once each, in the order they are asked. Only those whose name is known. One sent before belongs to its own question. */
export function filesElsewhere(
  fields: { field_key: string; field_type: string }[],
  answers: Record<string, Answer>,
  known: KnownFiles | undefined,
  fieldKey: string
): AttachedFile[] {
  const listOf = (key: string) => [answers[key] ?? []].flat().filter((one): one is string => typeof one === 'string' && one !== '');
  const here = new Set(listOf(fieldKey));
  const found = new Map<string, string>();
  for (const field of fields) {
    if (field.field_type !== 'file' || field.field_key === fieldKey) continue;
    for (const reference of listOf(field.field_key)) {
      const name = known?.[reference]?.filename;
      if (name && !here.has(reference) && !isEarlier(reference)) found.set(reference, name);
    }
  }

  return [...found].map(([reference, name]) => ({ reference, name }));
}

export function UseFileAgain({ files, label, onUse }: { files: AttachedFile[]; label: string; onUse: (reference: string) => void }) {
  const t = useTranslation('forms');
  const [only] = files;
  if (only === undefined) return null;

  if (files.length === 1) {
    return (
      <Button type="button" variant="outline" size="sm" className="h-auto min-h-10 max-w-full py-1.5 text-sm whitespace-normal text-start max-sm:min-h-12 max-sm:text-base" onClick={() => onUse(only.reference)}>
        <Icon name="attach" size={16} aria-hidden />
        <span className="min-w-0 break-words">{t('files.useAgain', 'Use “{name}” here too', { name: only.name })}</span>
      </Button>
    );
  }

  return (
    <Select value="" onValueChange={onUse}>
      <SelectTrigger className="w-full max-sm:min-h-12 sm:w-auto sm:max-w-full" aria-label={t('files.useAgainFor', 'Use a file you already attached: {question}', { question: label })}>
        <SelectValue placeholder={t('files.useAgainPick', 'Use a file you already attached')} />
      </SelectTrigger>
      <SelectContent>
        {files.map((file) => (
          <SelectItem key={file.reference} value={file.reference}>
            {file.name}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );
}
