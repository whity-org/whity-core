'use client';

/** What the pages that send something share (WHIT-1863): names, options to pick, the email, and what they can and can't see. */
import { useCallback, useId, type ReactNode } from 'react';
import { Icon, type IconName } from '@whity/ui/icon';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyCard, EasyPage } from '@/components/easy/easy-parts';
import { REVIEWS_PATH, reviewHref, useGuidedReviews } from '@/lib/guided-reviews';
import { cn } from '@/lib/utils';

/** A page's buttons: side by side on a computer, under each other and as wide as the screen on a phone. */
export function Buttons({ children }: { children: ReactNode }) {
  return <div data-easy-group="" className="grid auto-rows-fr gap-3.5 sm:flex sm:flex-wrap sm:[&>*]:w-auto sm:[&>[role=alert]]:w-full">{children}</div>;
}

/** Three names, then how many more. */
export function useNames() {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  return useCallback(
    (people: { name: string }[], total: number) => {
      const shown = people.slice(0, 3).map((one) => one.name || t('record.person.former', 'A former member'));
      const names = shown.join(comma);
      return total > shown.length ? t('where.andMore', '{names} and {count} more', { names, count: total - shown.length }) : names;
    },
    [t, comma],
  );
}

/** Under a choice: what it does, and who hears of it. */
export function Told({ line, children }: { line: string; children: ReactNode }) {
  return (
    <span className="grid gap-1.5">
      <span>{line}</span>
      <span className="flex items-start gap-2 font-medium">
        <Icon name="mail" size={20} className="mt-0.5" />
        <span className="min-w-0">{children}</span>
      </span>
    </span>
  );
}

/** What they can and can't see, and what can still be undone. */
export function Fact({ icon, children }: { icon: IconName; children: ReactNode }) {
  return (
    <li className="flex items-start gap-3.5">
      <Icon name={icon} size={24} className="mt-0.5" />
      <span className="min-w-0">{children}</span>
    </li>
  );
}

/** The email word for word, in the language it is sent in. */
export function EmailCard({ to, language, subject, button, footnote = null, children }: { to: string; language: string; subject: string; button: string; footnote?: string | null; children: ReactNode }) {
  const t = useTranslation('documents');
  return (
    <section className="grid gap-2">
      <h2 className="font-semibold">{t('easyReview.check.email', 'The email to {who}', { who: to })}</h2>
      <EasyCard>
        <div lang={language} dir={language === 'ar' ? 'rtl' : 'ltr'} data-slot="review-email" className="grid gap-4">
          <p className="border-b border-border pb-3 text-sm break-words">
            <bdi>{subject}</bdi>
          </p>
          {children}
          <p className="justify-self-start rounded-control border border-input px-4 py-2 font-medium">{button}</p>
          {footnote && <p className="text-sm">{footnote}</p>}
        </div>
      </EasyCard>
    </section>
  );
}

/** What the sender wrote, as it stands in an email. */
export function Quoted({ children }: { children: string }) {
  return <blockquote dir="auto" className="border-s-4 border-input ps-4 break-words whitespace-pre-line">{children}</blockquote>;
}

// `relative` holds the hidden input: without it, choosing one scrolls the whole app shell away on a phone.
const OPTION =
  'relative flex min-h-16 cursor-pointer items-center gap-4 rounded-card border border-input bg-card px-5 py-3.5 hover:bg-muted has-checked:border-primary has-checked:ring-2 has-checked:ring-primary has-checked:ring-inset has-focus-visible:outline-2 has-focus-visible:outline-offset-4 has-focus-visible:outline-ring';

export interface Option<T extends string | number> {
  value: T;
  label: string;
  line?: string;
}

/** One of a few, side by side on a computer unless `stacked`. */
export function PickOne<T extends string | number>({ label, options, value, stacked = false, onChange }: { label: string; options: Option<T>[]; value: T | null; stacked?: boolean; onChange: (value: T) => void }) {
  const id = useId();
  return (
    <div role="radiogroup" aria-label={label} data-easy-group="" className={cn('grid auto-rows-fr gap-3', !stacked && 'sm:auto-cols-fr sm:grid-flow-col')}>
      {options.map((one) => (
        <label key={one.value} className={OPTION}>
          <input
            type="radio"
            name={id}
            className="peer sr-only"
            checked={value === one.value}
            onChange={() => onChange(one.value)}
            aria-labelledby={`${id}-${one.value}`}
            aria-describedby={one.line ? `${id}-${one.value}-line` : undefined}
          />
          <span aria-hidden="true" className="grid size-7 shrink-0 place-items-center rounded-full border-2 border-input peer-checked:border-primary peer-checked:[&>span]:block">
            <span className="hidden size-3.5 rounded-full bg-primary" />
          </span>
          <span className="grid min-w-0 gap-0.5">
            <span id={`${id}-${one.value}`} className="font-semibold">{one.label}</span>
            {one.line && <span id={`${id}-${one.value}-line`} className="text-sm">{one.line}</span>}
          </span>
        </label>
      ))}
    </div>
  );
}

/**
 * Somebody to choose. `strong` shows from the first look that it can be pressed,
 * and `state` says in words what the tick means, on a computer.
 */
export function PickPerson({ name, line, state, strong = false, checked, onChange }: { name: string; line: string; state?: string; strong?: boolean; checked: boolean; onChange: (checked: boolean) => void }) {
  const id = useId();
  return (
    <label className={cn(OPTION, strong && 'min-h-22 border-2 border-primary has-checked:bg-primary-tint has-checked:ring-1')}>
      <input
        type="checkbox"
        className="peer sr-only"
        checked={checked}
        onChange={(event) => onChange(event.target.checked)}
        aria-labelledby={`${id}-name`}
        aria-describedby={`${id}-line`}
      />
      <span aria-hidden="true" className={cn('grid size-7 shrink-0 place-items-center rounded-control border-2 bg-card text-primary-foreground peer-checked:border-primary peer-checked:bg-primary peer-checked:[&>svg]:block', strong ? 'border-primary' : 'border-input')}>
        <Icon name="check" size={20} className="hidden" />
      </span>
      <span className="grid min-w-0 flex-1 gap-0.5">
        <bdi id={`${id}-name`} className="font-semibold break-words">{name}</bdi>
        <span id={`${id}-line`} className="text-sm">{line}</span>
      </span>
      {state !== undefined && checked && <span aria-hidden="true" className="text-sm font-semibold text-link max-sm:hidden">{state}</span>}
    </label>
  );
}

/** Over the title, once something was sent. */
export function SentMark() {
  return (
    <span aria-hidden="true" className="mb-2 grid size-16 place-items-center rounded-full bg-success-tint text-success-text">
      <Icon name="check" size={32} />
    </span>
  );
}

/** After something was sent: what happened, the next application, and what else is possible. */
export function SentPage({ routeId, title, line, children }: { routeId: number; title: string; line: ReactNode; children?: ReactNode }) {
  const t = useTranslation('documents');
  const next = useGuidedReviews().data?.find((one) => one.route_id !== routeId && one.state !== 'asked');
  return (
    <EasyPage
      wide
      title={title}
      above={
        <SentMark />
      }
    >
      <p>{line}</p>
      <Buttons>
        {next ? <EasyButton main label={t('easyReview.sent.next', 'Next application')} href={reviewHref(next)} /> : <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />}
        {children}
      </Buttons>
    </EasyPage>
  );
}
