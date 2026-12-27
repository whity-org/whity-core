'use client';

/** Where the application is, over its sender's pages (WHIT-1867). */
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import type { LineKind, LineStep } from './model';

function useLineTitle(): (step: LineStep) => string {
  const t = useTranslation('documents');
  const kinds: Record<LineKind, string> = {
    sent: t('easyReview.line.sent', 'Sent'),
    changes: t('easyReview.line.changes', 'Changes'),
    review: t('easyReview.line.review', 'Review'),
    refused: t('easyReview.line.refused', 'Not approved'),
    document: t('easyReview.line.document', 'Final document'),
  };
  return (step) => step.label || kinds[step.kind];
}

export function WhereLine({ title, by, steps }: { title: string; by: string; steps: LineStep[] }) {
  const t = useTranslation('documents');
  const titleOf = useLineTitle();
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
            <span className="font-semibold break-words">{titleOf(at)}</span>
          </span>
          <Icon name="chevron-down" size={24} className="group-open:rotate-180" />
        </summary>
        <ol aria-label={label} className="grid pt-4">
          {steps.map((step, index) => (
            <li key={step.key} aria-current={step.state === 'now' ? 'step' : undefined} className="relative grid grid-cols-[1.625rem_minmax(0,1fr)] gap-x-3.5 pb-4">
              {index < steps.length - 1 && <span aria-hidden="true" className="absolute start-3 top-6.5 bottom-0 w-0.5 bg-input" />}
              <Pin state={step.state} />
              <Words step={step} title={titleOf(step)} />
            </li>
          ))}
        </ol>
      </details>
      <ol aria-label={label} className="grid auto-cols-fr grid-flow-col max-lg:hidden">
        {steps.map((step, index) => (
          <li key={step.key} aria-current={step.state === 'now' ? 'step' : undefined} className="relative grid content-start justify-items-start gap-2 pe-3">
            {index < steps.length - 1 && <span aria-hidden="true" className="absolute start-6.5 end-0 top-3 h-0.5 bg-input" />}
            <Pin state={step.state} />
            <Words step={step} title={titleOf(step)} />
          </li>
        ))}
      </ol>
    </header>
  );
}

function Words({ step, title }: { step: LineStep; title: string }) {
  const t = useTranslation('documents');
  return (
    <span className="grid min-w-0 text-sm">
      <span className={cn('break-words', step.state === 'now' ? 'font-semibold' : 'font-medium')}>
        {title}
        {step.state === 'done' && <span className="sr-only">{` (${t('easyReview.line.done', 'done')})`}</span>}
      </span>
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
