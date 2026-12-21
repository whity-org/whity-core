'use client';

import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';
import type { PrintTarget } from './api';
import { withPrintPart, type FormSchema, type ThemeTokens } from './model';

/**
 * What belongs to one document alone (WHIT-1708), be it a form, the approval
 * certificate or a template: its document control lines, whether the approved
 * document stamp prints on it and, for a form, the committee beside its office
 * box and its approval number's name. Choosing a document shows its own; one
 * with nothing set prints none of them.
 */
export function PrintOwnFields({
  schema,
  tokens,
  targets,
  chosen,
  disabled,
  ar,
  onChoose,
  onChange,
}: {
  schema: NonNullable<FormSchema['prints']>;
  tokens: ThemeTokens;
  targets: { forms: PrintTarget[]; templates: PrintTarget[] };
  chosen: string;
  disabled: boolean;
  ar: boolean;
  onChoose: (key: string) => void;
  onChange: (tokens: ThemeTokens) => void;
}) {
  const t = useTranslation('documents');
  const own = tokens.form?.prints?.[chosen] ?? {};
  const lines = own.control ?? [];
  const max = schema.control.max;
  const languages = { en: t('themes.paper.english', 'English'), ar: t('themes.paper.arabic', 'Arabic') };

  return (
    <div className="grid gap-4 border-t border-border pt-4">
      <div className="grid gap-2">
        <span id="print-own-form" className="text-sm font-medium text-foreground">
          {t('themes.paper.document', 'Details of one document')}
        </span>
        <Select value={chosen} onValueChange={onChoose}>
          <SelectTrigger aria-labelledby="print-own-form" className="w-full">
            <SelectValue placeholder={t('themes.paper.choose', 'Choose a form or a document')} />
          </SelectTrigger>
          <SelectContent>
            {targets.forms.map((form) => (
              <SelectItem key={form.key} value={form.key}>
                {t('themes.paper.oneForm', 'Form: {name}', { name: form.name })}
              </SelectItem>
            ))}
            <SelectItem value="certificate">{t('themes.paper.certificate', 'Certificate of approval')}</SelectItem>
            {targets.templates.map((template) => (
              <SelectItem key={template.key} value={template.key}>
                {t('themes.paper.oneTemplate', 'Template: {name}', { name: template.name })}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <p className="text-xs text-muted-foreground">
          {t('themes.paper.documentHint', 'A document’s code and stamp belong to it alone, so each one has its own. One with nothing set here prints without them.')}
        </p>
      </div>
      {chosen !== '' && (
        <>
          {(chosen.startsWith('form:') ? schema.texts : []).map((part) => {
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
                      onChange={(e) => onChange(withPrintPart(tokens, chosen, key, { ...own[key], [lang]: e.target.value }))}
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
                onChange={(e) => onChange(withPrintPart(tokens, chosen, 'control', Array.from({ length: max }, (_, j) => (j === i ? e.target.value : (lines[j] ?? '')))))}
              />
            ))}
            <p className="text-xs text-muted-foreground">
              {t('themes.paper.controlHint', 'Such as this document’s code and revision, its reference and its date. They print in its footer.')}
            </p>
          </fieldset>
          <label className="inline-flex items-center gap-2 text-sm text-foreground">
            <Checkbox checked={own.stamp === true} disabled={disabled} onCheckedChange={(on) => onChange(withPrintPart(tokens, chosen, 'stamp', on === true))} />
            {t('themes.paper.stampOn', 'Print the stamp on this document')}
          </label>
        </>
      )}
    </div>
  );
}
