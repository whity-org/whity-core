'use client';

/**
 * How a suggested answer looks on its question (WHIT-1710): a line that says it is one,
 * with a tap to clear it, and the quick answers a tap puts in.
 */

import { Icon } from '@whity/ui/icon';
import { Button } from '@whity/ui/button';
import { localizedText } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import type { Answer } from '@/components/forms/form-fields';
import type { FillableField } from '@/components/forms/form-fill';
import { BLANK, suggestedDate, type Answers, type QuickAnswer, type SuggestedDate } from '@/components/forms/suggestions';

export function SuggestedNote({ label, onClear }: { label: string; onClear: () => void }) {
  const t = useTranslation('forms');

  return (
    <div className="flex flex-wrap items-center justify-between gap-x-3 -mt-2 text-sm" data-testid="suggested-note">
      <span className="inline-flex items-center gap-1.5 text-muted-foreground">
        <Icon name="edit" size={16} aria-hidden />
        {t('suggest.note', 'Suggested, change it if needed')}
      </span>
      <Button type="button" variant="ghost" size="lg" className="text-sm" onClick={onClear}>
        {t('suggest.clear', 'Clear')}
        <span className="sr-only">{label}</span>
      </Button>
    </div>
  );
}

/** "6 months", "1 year and 15 days", in the reader's language with Western digits. */
function lengthOf(date: SuggestedDate, language: 'ar' | 'en'): string {
  const locale = language === 'ar' ? 'ar-u-nu-latn' : 'en';
  const parts = (['years', 'months', 'days'] as const).flatMap((unit) => {
    const count = date[unit] ?? 0;

    return count === 0 ? [] : [new Intl.NumberFormat(locale, { style: 'unit', unit: unit.slice(0, -1), unitDisplay: 'long' }).format(count)];
  });

  return new Intl.ListFormat(locale, { type: 'conjunction' }).format(parts);
}

export function QuickAnswers({
  field,
  label,
  quick,
  answers,
  today,
  language,
  textLanguage,
  onAnswer,
}: {
  field: FillableField;
  /** The question, for a screen reader. */
  label: string;
  quick: QuickAnswer[];
  answers: Answers;
  today: string;
  /** The page's, for a length of time; the form's own words are in `textLanguage`. */
  language: 'ar' | 'en';
  textLanguage: string;
  onAnswer: (value: Answer) => void;
}) {
  const t = useTranslation('forms');
  const now = answers[field.field_key];
  const typed = typeof now === 'string' ? now : '';
  const choices = quick.flatMap((one) => {
    const value = one.date !== undefined ? suggestedDate(one.date, answers, today) : localizedText(one.text, textLanguage);
    if (value === null || value === '') return [];
    const words = localizedText(one.label, textLanguage) || (one.date !== undefined ? lengthOf(one.date, language) || t('suggest.sameDay', 'Same day') : value);

    return [{ value, words }];
  });
  if (choices.length === 0) return null;

  function put(value: string) {
    // Another quick answer gives way. Anything they wrote stays, with this after it.
    const own = typed.trim() !== '' && field.field_type === 'textarea' && !choices.some((choice) => choice.value === typed.trim());
    const next = own ? `${typed.trimEnd()}\n${value}` : value;
    onAnswer(next);
    const blank = BLANK.exec(next);
    if (blank === null) return;
    // The first blank is selected, so typing fills it in.
    requestAnimationFrame(() => {
      const box = document.getElementById(`question-${field.field_key}`)?.querySelector<HTMLInputElement | HTMLTextAreaElement>('textarea, input');
      box?.focus();
      box?.setSelectionRange(blank.index, blank.index + blank[0].length);
    });
  }

  return (
    <div data-private="" role="group" aria-label={t('suggest.quick', 'Quick answers: {question}', { question: label })} className="flex flex-wrap gap-2" data-testid="quick-answers">
      {choices.map((choice) => (
        <button
          key={choice.words}
          type="button"
          aria-pressed={typed.trim() === choice.value}
          onClick={() => put(choice.value)}
          className="min-h-11 max-w-full rounded-xl border border-input bg-card px-4 py-2 text-start text-sm font-medium break-words outline-none hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-pressed:border-primary aria-pressed:bg-primary-tint aria-pressed:text-primary-tint-foreground max-sm:min-h-12"
        >
          {choice.words}
        </button>
      ))}
    </div>
  );
}
