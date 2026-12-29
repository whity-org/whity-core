'use client';

/** Moving about in an application while it is read (WHIT-2156): its sections by number, and the bar that stays in view. */
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { ContentDirection } from '@whity/ui/content-direction';
import { Icon, type IconName } from '@whity/ui/icon';
import { localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import { useNotesCounted } from '@/lib/notes-counted';
import { cn } from '@/lib/utils';
import type { ReadingSection } from './model';

/** The sections by number, with how many notes are in each. A phone opens them as a list with their names. */
export function SectionNumbers({ sections, n, counts, content, page }: { sections: ReadingSection[]; n: number; counts: number[]; content: ContentLanguage; page: (to: string) => string }) {
  const t = useTranslation('documents');
  const notes = useNotesCounted();
  if (sections.length < 2) return null;
  const total = sections.length;
  const here = counts[n - 1] ?? 0;
  const at = t('easyReview.section', 'Section {n} of {total}', { n, total });
  const line = here > 0 ? t('easyReview.section.withNotes', '{section}, {notes}', { section: at, notes: notes(here) }) : at;
  const label = t('easyReview.section.all', 'All sections');
  const nameOf = (section: ReadingSection, i: number) => localizedText(section.title, content.lang, 'en', '') || t('easyReview.sectionN', 'Section {n}', { n: i + 1 });
  return (
    <nav aria-label={label} data-slot="section-numbers" className="grid gap-2.5 text-base">
      <p className="font-semibold max-sm:hidden">{line}</p>
      <ol className="flex flex-wrap gap-2.5 max-sm:hidden">
        {sections.map((section, i) => {
          const count = counts[i] ?? 0;
          return (
            <li key={section.key ?? i} className="relative">
              <Link
                href={page(`read.${i + 1}`)}
                title={nameOf(section, i)}
                aria-current={i + 1 === n ? 'page' : undefined}
                aria-label={[nameOf(section, i), count > 0 ? notes(count) : ''].filter(Boolean).join(', ')}
                className={cn(
                  'grid size-12 place-items-center rounded-control border font-semibold tabular-nums outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  i + 1 === n ? 'border-primary bg-primary text-primary-foreground' : 'border-input bg-card hover:bg-muted',
                )}
              >
                {i + 1}
              </Link>
              {count > 0 && (
                <span aria-hidden="true" className="absolute -end-2 -top-2 grid h-6 min-w-6 place-items-center rounded-full border border-warning bg-warning-tint px-1 text-2xs leading-none font-semibold text-foreground tabular-nums">
                  {count}
                </span>
              )}
            </li>
          );
        })}
      </ol>
      <details className="group rounded-control border border-input bg-card sm:hidden">
        <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 py-2.5 font-semibold outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
          <span>{line}</span>
          <span className="flex shrink-0 items-center gap-1.5 text-link">
            {label}
            <Icon name="chevron-down" size={20} className="group-open:rotate-180" />
          </span>
        </summary>
        <ContentDirection content={content}>
          <ol className="grid border-t border-border">
            {sections.map((section, i) => (
              <li key={section.key ?? i} className="border-t border-border first:border-t-0">
                <Link href={page(`read.${i + 1}`)} aria-current={i + 1 === n ? 'page' : undefined} className="flex min-h-12 items-center gap-3 px-4 py-2.5 aria-[current]:font-semibold">
                  <span className="min-w-6 tabular-nums">{i + 1}</span>
                  <span className="min-w-0 flex-1 break-words">{nameOf(section, i)}</span>
                  {(counts[i] ?? 0) > 0 && <span className="shrink-0 rounded-full border border-warning bg-warning-tint px-2 text-sm">{notes(counts[i])}</span>}
                </Link>
              </li>
            ))}
          </ol>
        </ContentDirection>
      </details>
    </nav>
  );
}

export interface BarLink {
  label: string;
  href: string;
  icon?: IconName;
  /** Left out on a phone, where the bar holds two. */
  wide?: boolean;
  /** On a phone, on a line of its own under the other two. */
  under?: boolean;
}

/** One step back, the next step, and where it all ends, always in view. The phone's search steps into the tab bar for it. */
export function ReadingBar({ back, count, main, other }: { back: BarLink | null; count?: string | null; main: BarLink | null; other?: BarLink | null }) {
  const t = useTranslation('documents');
  const button = (link: BarLink, filled: boolean) => (
    <Button asChild variant={filled ? 'default' : 'outline'} className={cn('h-auto min-h-12 px-5 py-2.5 text-base whitespace-normal max-sm:flex-1 max-sm:px-3', filled && 'mb-0 ml-0', link.wide && 'max-sm:hidden', link.under && 'max-sm:basis-full')}>
      <Link href={link.href}>
        {link.icon && <Icon name={link.icon} size={20} className="size-5" />}
        {link.label}
      </Link>
    </Button>
  );
  return (
    <nav
      aria-label={t('easyReview.bar', 'Next')}
      data-phone-dock=""
      data-slot="reading-bar"
      className="sticky bottom-0 z-10 -mx-4 mt-6 flex items-center gap-3 max-sm:flex-wrap border-t border-border bg-card px-4 py-3 text-base text-foreground sm:mx-0 sm:rounded-t-card sm:border-x sm:px-5"
    >
      {back && button(back, false)}
      {count && <span className="font-semibold max-sm:hidden">{count}</span>}
      {main && button(main, true)}
      <span className="flex-1 max-sm:hidden" />
      {other && button(other, false)}
    </nav>
  );
}
