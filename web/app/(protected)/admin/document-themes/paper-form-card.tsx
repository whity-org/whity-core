'use client';

import { ColorPicker } from '@whity/ui/color-picker';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';
import { MarksUploader } from './marks-uploader';
import { PrintOwnFields } from './print-own-fields';
import { withFormPart, type FormSchema, type Mark, type ThemeTokens } from './model';
import type { PrintTarget } from './api';

/**
 * What an official paper form carries beside its layout (WHIT-1708): the
 * department under the logo, the logo, the approved document stamp, the
 * colours of its answers and label cells, and what each document sets for itself.
 */
export function PaperFormCard({
  schema,
  tokens,
  disabled,
  ar,
  targets,
  chosen,
  onChoose,
  onChange,
}: {
  schema: FormSchema;
  tokens: ThemeTokens;
  disabled: boolean;
  ar: boolean;
  targets: { forms: PrintTarget[]; templates: PrintTarget[] };
  /** The document whose own details show; when it is a form, the preview prints a response to it. */
  chosen: string;
  onChoose: (key: string) => void;
  onChange: (tokens: ThemeTokens) => void;
}) {
  const t = useTranslation('documents');
  const form = tokens.form ?? {};
  const set = (key: string, value: unknown) => onChange(withFormPart(tokens, key, value));
  const name = (part: { label: string; labelAr: string }) => (ar ? part.labelAr : part.label);
  const text = (key: string) => (form[key] ?? {}) as { en?: string; ar?: string };
  const images: Record<string, { hint: string; add: string }> = {
    stamp: {
      hint: t('themes.paper.stampHint', 'Your approved document stamp. PNG, JPEG or WebP, 300 KB at most. Switch it on below for each document it belongs on.'),
      add: t('themes.paper.stampAdd', 'Add a stamp'),
    },
    logo: {
      hint: t('themes.paper.logoHint', 'For the official header, when printed forms use another logo than the workspace’s.'),
      add: t('themes.paper.logoAdd', 'Add a logo'),
    },
  };

  return (
    <>
      <p className="text-xs text-muted-foreground">
        {t('themes.paper.hint', 'These print with the official header and the paper form questions. Leave a field empty to leave it out.')}
      </p>
      {(schema.texts ?? []).map((part) => (
        <fieldset key={part.key} className="grid gap-2">
          <legend className="mb-2 text-sm font-medium text-foreground">{name(part)}</legend>
          <div className="grid gap-2 sm:grid-cols-2">
            {(['en', 'ar'] as const).map((lang) => (
              <Input
                key={lang}
                dir={lang === 'ar' ? 'rtl' : 'ltr'}
                lang={lang}
                aria-label={`${name(part)} (${lang === 'ar' ? t('themes.paper.arabic', 'Arabic') : t('themes.paper.english', 'English')})`}
                placeholder={lang === 'ar' ? t('themes.paper.arabic', 'Arabic') : t('themes.paper.english', 'English')}
                maxLength={160}
                disabled={disabled}
                value={text(part.key)[lang] ?? ''}
                onChange={(e) => {
                  const next = { ...text(part.key), [lang]: e.target.value };
                  if (next[lang] === '') delete next[lang];
                  set(part.key, next);
                }}
              />
            ))}
          </div>
        </fieldset>
      ))}
      <div className="grid gap-4 sm:grid-cols-2">
        {(schema.colours ?? []).map((part) => (
          <ColorPicker
            key={part.key}
            label={name(part)}
            value={typeof form[part.key] === 'string' ? (form[part.key] as string) : undefined}
            placeholder={t('themes.docs.notSet', 'Not set')}
            clearable
            clearLabel={t('themes.paper.clear', 'Use the standard colour')}
            disabled={disabled}
            onChange={(color) => set(part.key, color ?? undefined)}
          />
        ))}
      </div>
      {(schema.images ?? []).map((part) => (
        <MarksUploader
          key={part.key}
          marks={form[part.key] ? [form[part.key] as Mark] : []}
          max={1}
          disabled={disabled}
          words={{ title: name(part), hint: images[part.key]?.hint ?? '', add: images[part.key]?.add ?? name(part) }}
          onChange={(marks) => set(part.key, marks[0])}
        />
      ))}
      {schema.prints && (
        <PrintOwnFields schema={schema.prints} tokens={tokens} targets={targets} chosen={chosen} disabled={disabled} ar={ar} onChoose={onChoose} onChange={onChange} />
      )}
    </>
  );
}
