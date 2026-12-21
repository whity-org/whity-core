'use client';

import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';
import type { PrintForm } from './api';
import { withPrintPart, type FormSchema, type ThemeTokens } from './model';

/**
 * What belongs to one form alone (WHIT-1708): the committee beside its office
 * box, its approval number's name, its document control lines and whether the
 * approved document stamp prints on it. Choosing a form shows its own; a form
 * with nothing set prints none of them.
 */
export function PrintOwnFields({
  schema,
  tokens,
  forms,
  formKey,
  disabled,
  ar,
  onFormKey,
  onChange,
}: {
  schema: NonNullable<FormSchema['prints']>;
  tokens: ThemeTokens;
  forms: PrintForm[];
  formKey: string;
  disabled: boolean;
  ar: boolean;
  onFormKey: (key: string) => void;
  onChange: (tokens: ThemeTokens) => void;
}) {
  const t = useTranslation('documents');
  const print = `form:${formKey}`;
  const own = tokens.form?.prints?.[print] ?? {};
  const lines = own.control ?? [];
  const max = schema.control.max;
  const languages = { en: t('themes.paper.english', 'English'), ar: t('themes.paper.arabic', 'Arabic') };

  return (
    <div className="grid gap-4 border-t border-border pt-4">
      <div className="grid gap-2">
        <span id="print-own-form" className="text-sm font-medium text-foreground">
          {t('themes.paper.form', 'Details of one form')}
        </span>
        <Select value={formKey} onValueChange={onFormKey} disabled={forms.length === 0}>
          <SelectTrigger aria-labelledby="print-own-form" className="w-full">
            <SelectValue placeholder={forms.length === 0 ? t('themes.paper.noForms', 'No forms yet') : t('themes.paper.chooseForm', 'Choose a form')} />
          </SelectTrigger>
          <SelectContent>
            {forms.map((form) => (
              <SelectItem key={form.key} value={form.key}>
                {form.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <p className="text-xs text-muted-foreground">
          {t('themes.paper.formHint', 'A form’s code and stamp belong to that form alone, so each one has its own. A form with nothing set here prints without them.')}
        </p>
      </div>
      {formKey !== '' && (
        <>
          {schema.texts.map((part) => {
            const label = ar ? part.labelAr : part.label;
            const key = part.key as 'committee' | 'approvalLabel';
            return (
              <fieldset key={part.key} className="grid gap-2">
                <legend className="mb-2 text-sm font-medium text-foreground">{label}</legend>
                <div className="grid gap-2 sm:grid-cols-2">
                  {(['en', 'ar'] as const).map((lang) => (
                    <Input
                      key={lang}
                      dir={lang === 'ar' ? 'rtl' : 'ltr'}
                      lang={lang}
                      aria-label={`${label} (${languages[lang]})`}
                      placeholder={languages[lang]}
                      maxLength={160}
                      disabled={disabled}
                      value={own[key]?.[lang] ?? ''}
                      onChange={(e) => onChange(withPrintPart(tokens, print, key, { ...own[key], [lang]: e.target.value }))}
                    />
                  ))}
                </div>
              </fieldset>
            );
          })}
          <fieldset className="grid gap-2">
            <legend className="mb-2 text-sm font-medium text-foreground">{t('themes.paper.control', 'Document control lines')}</legend>
            {Array.from({ length: max }, (_, i) => (
              <Input
                key={i}
                aria-label={t('themes.paper.controlLine', 'Control line {n}', { n: String(i + 1) })}
                maxLength={schema.control.maxLength}
                disabled={disabled}
                value={lines[i] ?? ''}
                onChange={(e) => onChange(withPrintPart(tokens, print, 'control', Array.from({ length: max }, (_, j) => (j === i ? e.target.value : (lines[j] ?? '')))))}
              />
            ))}
            <p className="text-xs text-muted-foreground">
              {t('themes.paper.controlHint', 'Such as this form’s code and revision, its reference and its date. They print in its footer.')}
            </p>
          </fieldset>
          <label className="inline-flex items-center gap-2 text-sm text-foreground">
            <Checkbox checked={own.stamp === true} disabled={disabled} onCheckedChange={(on) => onChange(withPrintPart(tokens, print, 'stamp', on === true))} />
            {t('themes.paper.stampOn', 'Print the stamp on this form')}
          </label>
        </>
      )}
    </div>
  );
}
