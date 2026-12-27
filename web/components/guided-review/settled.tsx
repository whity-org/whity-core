'use client';

/**
 * How many notes an application has, on which answers, and what became of each
 * (WHIT-2156): on top of every page where somebody sends it somewhere or decides.
 */
import type { components } from '@whity/api-client';
import { Icon, type IconName } from '@whity/ui/icon';
import { localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { EasyLink } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import { cn } from '@/lib/utils';
import { numbered } from './model';
import { useNotesCounted } from '@/lib/notes-counted';

export type Settled = components['schemas']['ReviewSettledResponse']['data'];
type State = Settled['items'][number]['state'];

/**
 * Read again whenever one of these pages opens; what is still being saved is waited for first.
 * `undefined` until it is known: the page waits, so its buttons don't move under a finger.
 */
export function useSettled(routeId: number, wanted: boolean, saved: () => Promise<void>, deps: React.DependencyList): Settled | null | undefined {
  const found = useFetch<{ wanted: boolean; settled: Settled | null }>(async () => {
    if (!wanted) return { wanted, settled: null };
    try {
      await saved();
      const { data, response } = await api.GET('/api/v1/routes/{routeId}/settled', { params: { path: { routeId } } });
      return { wanted, settled: response.ok ? (data?.data ?? null) : null };
    } catch {
      // The pages work without it.
      return { wanted, settled: null };
    }
  }, [routeId, wanted, ...deps]);
  if (!wanted) return null;
  return found.data?.wanted === true ? found.data.settled : undefined;
}

function useStates(): Record<State, { words: string; icon: IconName; tone: string }> {
  const t = useTranslation('documents');
  const done = 'text-success-text';
  const open = 'text-warning-text';
  return {
    undecided: { words: t('easyReview.settled.undecided', 'Not decided yet'), icon: 'clock', tone: open },
    to_send: { words: t('easyReview.settled.toSend', 'For the applicant'), icon: 'check', tone: done },
    asked: { words: t('easyReview.settled.asked', 'Asked in chat, no answer yet'), icon: 'clock', tone: open },
    sent: { words: t('easyReview.settled.sent', 'Sent to the applicant, not changed'), icon: 'info', tone: open },
    changed: { words: t('easyReview.settled.changed', 'Changed by the applicant'), icon: 'check', tone: done },
    chat: { words: t('easyReview.settled.chat', 'Answered in chat'), icon: 'check', tone: done },
    left_out: { words: t('easyReview.settled.left', 'Left out'), icon: 'close', tone: '' },
  };
}

function useSettledTitle(): (settled: Settled, decides: boolean) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  const notes = useNotesCounted();
  return ({ notes: n, questions: q, settled: done }, decides) => {
    if (n > 0 && done === n) {
      return counted(n, {
        one: t('easyReview.settled.all.one', 'The note is settled'),
        two: t('easyReview.settled.all.two', 'Both notes are settled'),
        few: t('easyReview.settled.all.few', 'All {n} notes are settled', { n }),
        other: t('easyReview.settled.all.other', 'All {n} notes are settled', { n }),
      });
    }
    if (n > 0 && decides) return t('easyReview.settled.some', '{notes}, {n} not settled', { notes: notes(n), n: n - done });
    const chat = counted(q, {
      one: t('easyReview.settled.questions.one', '1 chat question'),
      two: t('easyReview.settled.questions.two', '2 chat questions'),
      few: t('easyReview.settled.questions.few', '{n} chat questions', { n: q }),
      other: t('easyReview.settled.questions.other', '{n} chat questions', { n: q }),
    });
    const what = n === 0 ? chat : q === 0 ? notes(n) : t('easyReview.settled.both', '{notes} and {questions}', { notes: notes(n), questions: chat });
    return t('easyReview.settled.has', 'This application has {what}', { what });
  };
}

export function SettledSummary({ settled, content, decides = false, short = false, undecided = null }: { settled: Settled | null; content: ContentLanguage; decides?: boolean; /** One line for each outcome instead of one for each answer. */ short?: boolean; /** Where the notes nobody chose about are read. */ undecided?: string | null }) {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const states = useStates();
  const titleOf = useSettledTitle();
  if (settled === null) return null;
  if (settled.items.length === 0) {
    return decides ? null : <p data-slot="settled" className="rounded-card border border-border bg-card px-5 py-4 font-medium">{t('easyReview.settled.none', 'This application has no notes')}</p>;
  }
  const named = settled.items.map((item) => {
    const title = localizedText(item.title, content.lang, 'en', '') || t('easyReview.asWhole', 'The application as a whole');
    return { ...item, parts: numbered(title) };
  });
  const status = (state: State) => (
    <span className={cn('flex shrink-0 items-baseline gap-2 font-semibold', states[state].tone)}>
      <Icon name={states[state].icon} size={20} className="self-center" />
      {states[state].words}
    </span>
  );
  return (
    <section data-slot="settled" className="grid gap-3 rounded-card border border-warning bg-warning-tint px-5 py-4 text-base">
      <h2 className="font-semibold text-heading">{titleOf(settled, decides)}</h2>
      {short ? (
        <ul className="grid gap-2">
          {(Object.keys(states) as State[]).flatMap((state) => {
            const about = named.filter((item) => item.state === state);
            return about.length === 0 ? [] : (
              <li key={state} className="flex flex-wrap items-baseline gap-x-3">
                {status(state)}
                <span className="min-w-0 break-words">{about.map(({ parts: [number, words] }) => number || words).join(comma)}</span>
              </li>
            );
          })}
        </ul>
      ) : (
        <ul className="grid gap-2">
          {named.map(({ parts: [number, words], state, field }, i) => (
            <li key={field ?? `whole.${i}`} className="flex flex-wrap items-baseline gap-x-3 sm:flex-nowrap">
              {number !== '' && <span className="min-w-10 shrink-0 font-semibold text-link">{number}</span>}
              <span dir="auto" className="min-w-0 flex-1 break-words">{words}</span>
              <span className="max-sm:w-full">{status(state)}</span>
            </li>
          ))}
        </ul>
      )}
      {undecided !== null && settled.items.some((item) => item.state === 'undecided') && <EasyLink href={undecided} label={t('easyReview.settled.decide', 'Go to the notes that are not decided')} />}
    </section>
  );
}

/** How many notes would still go to the applicant if it were sent back. */
export function unsentNotes(settled: Settled | null): number {
  return settled?.items.filter((item) => item.state === 'to_send').reduce((sum, item) => sum + item.notes, 0) ?? 0;
}
