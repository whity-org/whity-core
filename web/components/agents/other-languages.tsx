'use client';

/**
 * Under a value written in more than one language: what the others say, closed
 * until asked for but always there, and which language has no text (WHIT-1965).
 * A person approves what is saved, not only the language they read.
 */

import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { Icon } from '@whity/ui/icon';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { OtherTexts, ReadableChange } from './proposal-changes';

function languageName(code: string, reader: string | undefined): string {
  try {
    return new Intl.DisplayNames([reader ?? 'en'], { type: 'language' }).of(code) ?? code;
  } catch {
    return code;
  }
}

export function OtherLanguages({ others, label }: { others: OtherTexts | undefined; /** Which field, where the value itself stands apart. */ label?: string }) {
  const t = useTranslation('common');
  const reader = useFormattingLocale();
  if (others === undefined || (others.also.length === 0 && others.missing.length === 0)) return null;
  const name = (code: string) => languageName(code, reader);
  const of = label === undefined ? '' : `${label} · `;

  return (
    <div className="grid justify-items-start gap-1 text-sm font-normal" data-slot="other-languages">
      {others.missing.map(({ language, part }) => (
        <span key={language} className="text-muted-foreground">
          {of}
          {part
            ? t('agents.languages.partMissing', 'Part of this has no {language} text.', { language: name(language) })
            : t('agents.languages.missing', 'There is no {language} text.', { language: name(language) })}
        </span>
      ))}
      {others.shownIn !== undefined && (
        <span className="text-muted-foreground">{of}{t('agents.languages.shownIn', 'This text is in {language}.', { language: name(others.shownIn) })}</span>
      )}
      {others.also.map(({ language, before, after }) => (
        <Collapsible key={language} className="w-full min-w-0">
          <CollapsibleTrigger className="group inline-flex min-h-8 items-center gap-1 rounded-sm text-start font-medium text-link outline-none focus-visible:ring-2 focus-visible:ring-ring max-sm:min-h-11">
            {of}
            {t('agents.languages.also', 'Also in {language}', { language: name(language) })}
            <Icon name="chevron-down" size={16} className="shrink-0 transition-transform group-data-[state=open]:rotate-180" />
          </CollapsibleTrigger>
          <CollapsibleContent className="min-w-0 pb-1 break-words" lang={language}>
            {before !== undefined && (
              <span className="text-muted-foreground line-through">
                <bdi>{before}</bdi>
              </span>
            )}{' '}
            <bdi>{after}</bdi>
          </CollapsibleContent>
        </Collapsible>
      ))}
    </div>
  );
}

/** The rows as the approval card takes them, each with its other languages under it. */
export function cardChanges(changes: ReadableChange[]) {
  return changes.map(({ others, ...change }) => ({ ...change, note: others ? <OtherLanguages others={others} /> : undefined }));
}
