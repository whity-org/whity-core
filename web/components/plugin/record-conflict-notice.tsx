'use client';

/**
 * Shown above a form whose save was refused because somebody else saved the
 * record first (WHIT-1986): who, when, what they changed, and the two ways on.
 * What the person typed stays in the form the whole time.
 */

import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { preferredLocalizedText, toLocalizedTextValue } from '@/components/plugin/crud-form';
import { useDirection } from '@/lib/direction-context';
import type { RecordConflict } from '@/lib/record-version';

export interface ConflictField {
  name: string;
  label: string;
  /** What the other person saved. */
  value: unknown;
}

export function RecordConflictNotice({
  conflict,
  fields,
  busy,
  onKeepMine,
  onUseTheirs,
}: {
  conflict: RecordConflict;
  /** Only what the other person changed. */
  fields: ConflictField[];
  busy: boolean;
  onKeepMine: () => void;
  onUseTheirs: () => void;
}) {
  const t = useTranslation('plugin');
  const { dir } = useDirection();
  const { dateTime } = useDateDisplay();
  const when = dateTime(conflict.savedAt);

  const shown = (value: unknown): string => {
    const isTwoLanguages =
      typeof value === 'object' && value !== null && ('ar' in value || 'en' in value);
    const plain = isTwoLanguages
      ? preferredLocalizedText(toLocalizedTextValue(value), dir)
      : value;
    if (plain === null || plain === undefined || plain === '') {
      return t('record.conflict.empty', 'Empty');
    }
    if (typeof plain === 'boolean') {
      return plain ? t('record.conflict.yes', 'Yes') : t('record.conflict.no', 'No');
    }
    return typeof plain === 'object' ? JSON.stringify(plain) : String(plain);
  };

  return (
    <Alert variant="warning" role="alert" className="mb-4" data-testid="record-conflict">
      <AlertTitle>
        {conflict.savedBy === null
          ? t('record.conflict.title.someone', 'Someone else saved this record while you were editing')
          : t('record.conflict.title.name', '{name} saved this record while you were editing', {
              name: conflict.savedBy,
            })}
      </AlertTitle>
      <AlertDescription className="space-y-3">
        {when !== null && <p>{t('record.conflict.when', 'Saved: {when}', { when })}</p>}
        <p>
          {t(
            'record.conflict.kept',
            'Your changes are not saved yet. Everything you typed is still in the form.'
          )}
        </p>
        {fields.length > 0 && (
          <div>
            <p>{t('record.conflict.changed', 'What they changed:')}</p>
            <dl className="mt-1 space-y-1">
              {fields.map((field) => (
                <div key={field.name} className="flex flex-wrap gap-x-2">
                  <dt className="font-medium">{field.label}</dt>
                  <dd className="min-w-0 break-words" dir="auto">
                    {shown(field.value)}
                  </dd>
                </div>
              ))}
            </dl>
          </div>
        )}
        <div className="flex flex-wrap gap-2">
          <Button type="button" size="sm" disabled={busy} onClick={onKeepMine}>
            {t('record.conflict.keepMine', 'Save mine')}
          </Button>
          <Button type="button" size="sm" variant="outline" disabled={busy} onClick={onUseTheirs}>
            {t('record.conflict.useTheirs', 'Use their version')}
          </Button>
        </div>
      </AlertDescription>
    </Alert>
  );
}
