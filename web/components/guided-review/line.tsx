'use client';

/** Where the application is, over every easy review page (WHIT-1858). */
import { Icon } from '@whity/ui/icon';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import type { LineKind, LineStep } from './model';

export function useLineWords(viewerId: number | null) {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const kinds: Record<LineKind, string> = {
    sent: t('easyReview.line.sent', 'Sent'),
    changes: t('easyReview.line.changes', 'Changes'),
    review: t('easyReview.line.review', 'Review'),
    opinions: t('easyReview.line.opinions', 'Opinions'),
    decision: t('easyReview.line.decision', 'Decision'),
    refused: t('easyReview.line.refused', 'Not approved'),
    document: t('easyReview.line.document', 'Final document'),
    told: t('easyReview.line.told', 'Applicant told'),
  };
  return {
    title: (step: LineStep) => step.label || kinds[step.kind],
    who: (step: LineStep) => {
      if (step.kind === 'opinions' && step.people.length === 0) return t('easyReview.line.ifAsked', 'If they are asked for');
      const names = step.people
        .map(({ id, name }) => (id === viewerId ? t('easyReview.line.you', '{name} (you)', { name }) : name || t('record.person.former', 'A former member')))
        .join(comma);
      return step.more > 0 ? t('where.andMore', '{names} and {count} more', { names, count: step.more }) : names;
    },
  };
}

export function WhereLine({ title, by, steps, viewerId }: { title: string; by: string; steps: LineStep[]; viewerId: number | null }) {
  const t = useTranslation('documents');
  const words = useLineWords(viewerId);
  const found = steps.findIndex((step) => step.state === 'now');
  const n = found < 0 ? steps.length - 1 : found;
  const at = steps[n];
  const label = t('easyReview.line.label', 'Where the application is');

  return (
    <header data-slot="review-line" className="grid gap-4 border-b border-border pb-5 text-base text-foreground">
      <p className="grid">
        <span className="font-semibold break-words">
          <bdi>{title}</bdi>
        </span>
        {by !== '' && <span className="text-sm">{by}</span>}
      </p>
      <details className="group lg:hidden">
        <summary className="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 rounded-card border border-input bg-card px-4 py-2.5 outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
          <span className="grid min-w-0">
            <span className="text-sm">{t('easyReview.line.step', 'Step {n} of {total}', { n: n + 1, total: steps.length })}</span>
            <span className="font-semibold break-words">{[words.title(at), words.who(at)].filter(Boolean).join(': ')}</span>
          </span>
          <Icon name="chevron-down" size={24} className="group-open:rotate-180" />
        </summary>
        <ol aria-label={label} className="grid pt-4">
          {steps.map((step, index) => (
            <li key={step.key} aria-current={step.state === 'now' ? 'step' : undefined} className="relative grid grid-cols-[1.625rem_minmax(0,1fr)] gap-x-3.5 pb-4">
              {index < steps.length - 1 && <span aria-hidden="true" className="absolute start-3 top-6.5 bottom-0 w-0.5 bg-input" />}
              <Pin state={step.state} />
              <Words step={step} words={words} />
            </li>
          ))}
        </ol>
      </details>
      <ol aria-label={label} className="grid auto-cols-fr grid-flow-col max-lg:hidden">
        {steps.map((step, index) => (
          <li key={step.key} aria-current={step.state === 'now' ? 'step' : undefined} className="relative grid content-start justify-items-start gap-2 pe-3">
            {index < steps.length - 1 && <span aria-hidden="true" className="absolute start-6.5 end-0 top-3 h-0.5 bg-input" />}
            <Pin state={step.state} />
            <Words step={step} words={words} />
          </li>
        ))}
      </ol>
    </header>
  );
}

function Words({ step, words }: { step: LineStep; words: ReturnType<typeof useLineWords> }) {
  const t = useTranslation('documents');
  const who = words.who(step);
  return (
    <span className="grid min-w-0 text-sm">
      <span className={cn('break-words', step.state === 'now' ? 'font-semibold' : 'font-medium')}>
        {words.title(step)}
        {step.state === 'done' && <span className="sr-only">{` (${t('easyReview.line.done', 'done')})`}</span>}
      </span>
      {who !== '' && <span className="break-words">{who}</span>}
    </span>
  );
}

function Pin({ state }: { state: LineStep['state'] }) {
  return (
    <span
      aria-hidden="true"
      className={cn(
        'z-1 grid size-6.5 shrink-0 place-items-center rounded-full border-2',
        state === 'done' ? 'border-foreground bg-foreground text-background' : state === 'now' ? 'border-8 border-primary bg-card' : 'border-input bg-card',
      )}
    >
      {state === 'done' && <Icon name="check" size={16} />}
    </span>
  );
}
