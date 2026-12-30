'use client';

/** Finding one application among many: the search box, and what to show with how many of each (WHIT-2253). */
import { Button } from '@whity/ui/button';
import { SearchField } from '@whity/ui/search-field';
import { useTranslation } from '@whity/features/i18n';

export function Finder({ words, onWords }: { words: string; onWords: (words: string) => void }) {
  const t = useTranslation('documents');
  return (
    <SearchField
      inPlace
      className="[&_input]:h-14 [&_input]:text-base"
      label={t('easyReview.find', 'Search the applications')}
      placeholder={t('easyReview.find.hint', 'Search by title, name or number')}
      clearLabel={t('easyReview.find.clear', 'Clear the search')}
      value={words}
      onValueChange={onWords}
    />
  );
}

/** Null is all of them. Nothing to choose between: no buttons. */
export function Choices<Key extends string>({ value, onChange, total, choices }: { value: Key | null; onChange: (key: Key | null) => void; total: number; choices: { key: Key; label: string; n: number }[] }) {
  const t = useTranslation('documents');
  const chip = (key: Key | null, label: string, n: number) => (
    <Button key={key ?? 'all'} variant="outline" active={value === key} aria-pressed={value === key} className="h-auto min-h-12 rounded-full px-5 text-base" onClick={() => onChange(key)}>
      {label} <span className="tabular-nums">{n}</span>
    </Button>
  );
  return (
    <div role="group" aria-label={t('easyReview.all.filter', 'Show')} className="flex flex-wrap gap-2.5">
      {chip(null, t('easyReview.all.all', 'All'), total)}
      {choices.filter((one) => one.n > 0).map((one) => chip(one.key, one.label, one.n))}
    </div>
  );
}

export function NothingFound({ words }: { words: string }) {
  const t = useTranslation('documents');
  return <p role="status">{t('easyReview.find.none', 'No application here matches “{words}”.', { words: words.trim() })}</p>;
}
