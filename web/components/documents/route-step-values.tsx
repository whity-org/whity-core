'use client';

/**
 * The values a stage asks whoever lets something through to fill in (WHIT-1016):
 * on the panel that sends it, and when the sender changes them (WHIT-1856).
 */

import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageDirection, useTranslation } from '@whity/features/i18n';
import type { DocumentRoute } from './routing-wire';
import { RoutePersonValue } from './route-person-value';

type StepInputs = NonNullable<DocumentRoute['steps'][number]['inputs']>;

export function RouteStepValues({
  inputs,
  idPrefix,
  values,
  onChange,
}: {
  inputs: StepInputs;
  idPrefix: string;
  values: Record<string, string>;
  onChange: (key: string, value: string) => void;
}) {
  const t = useTranslation('documents');
  const dir = useLanguageDirection();
  return (
    <>
      {inputs.map((input) => (
        <div key={input.key} className="space-y-1">
          <label htmlFor={`${idPrefix}-${input.key}`} className="block text-sm">
            {(dir === 'rtl' && input.label_ar) || input.label}
            {!input.required && (
              <span className="ms-1 text-muted-foreground">{t('routing.act.values.optional', '(optional)')}</span>
            )}
          </label>
          {input.type === 'choice' ? (
            // WHIT-1163: one of the stage's options, such as the decision.
            <Select
              value={values[input.key] ?? ''}
              onValueChange={(value) => onChange(input.key, value)}
            >
              <SelectTrigger id={`${idPrefix}-${input.key}`} aria-required={input.required}>
                <SelectValue placeholder={t('routing.act.values.choose', 'Choose one')} />
              </SelectTrigger>
              <SelectContent>
                {(input.options ?? []).map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {(dir === 'rtl' && option.label_ar) || option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          ) : input.type === 'person' ? (
            <RoutePersonValue
              id={`${idPrefix}-${input.key}`}
              value={values[input.key] ?? ''}
              required={input.required}
              onChange={(value) => onChange(input.key, value)}
            />
          ) : (
            <Input
              id={`${idPrefix}-${input.key}`}
              value={values[input.key] ?? ''}
              maxLength={input.max_length}
              aria-required={input.required}
              onChange={(e) => onChange(input.key, e.target.value)}
            />
          )}
        </div>
      ))}
    </>
  );
}
