'use client';

/**
 * What waits for somebody on the easy review pages: the next one, then the
 * others (WHIT-1858); and beside it every application they have a part in, with
 * how far it is (WHIT-2156).
 */
import { useState, type ReactNode } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { localizedText } from '@whity/ui/localized-text';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useOverallWords } from '@/components/documents/route-opinions';
import { EasyAnchor, EasyButton, EasyCard, EasyFailed, EasyLink, EasyLoading, EasyPage } from '@/components/easy/easy-parts';
import { useHomePath } from '@/lib/branding-context';
import { reviewHref, reviewPage, useDays, useReviewLists, useReviewsTitle, useReviewWords, type GuidedReviewItem, type ReviewLists } from '@/lib/guided-reviews';
import { AllReviews } from './all-reviews';
import { AskSeveral, canSendTogether, SendTogether, useTogetherStep } from './ask-several';
import { useNotesCounted } from '@/lib/notes-counted';
import { matches } from '@/lib/plain-text';
import { Choices, Finder, NothingFound } from './list-finder';
import { Buttons } from './parts';

/** Beside the one that is next, before "Show the others". */
const SHOWN = 8;

/** In the order the server sends them: what came back is before what is new. */
const GROUPS = ['give_opinion', 'returned', 'changed', 'opinions', 'late', 'certificate', 'decide', 'new'] as const;
type Group = (typeof GROUPS)[number];

/** The ordinary Inbox, for everything that isn't an application. */
const INBOX = '/admin/inbox?tab=todo';

/** The list, or one of the steps of sending several together (WHIT-2173). */
export function ReviewsList() {
  const step = useTogetherStep();
  return step === null ? (
    <Lists />
  ) : (
    <div data-easy-sizes="">
      <AskSeveral step={step} />
    </div>
  );
}

function Lists() {
  const lists = useReviewLists();
  return (
    <div data-easy-sizes="">
      {lists.data !== null ? <ReviewsHome lists={lists.data} /> : lists.error !== null ? <EasyFailed onRetry={() => void lists.refetch()} /> : <EasyLoading />}
    </div>
  );
}

/** On a phone both stay in view, on two lines if they must: neither goes into the strip's More menu. */
const TAB = 'min-h-12 text-base focus-visible:ring-inset max-md:min-h-12 max-sm:shrink max-sm:text-sm max-sm:whitespace-normal';

export function ReviewsHome({ lists }: { lists: ReviewLists }) {
  const t = useTranslation('documents');
  const [tab, setTab] = useState('waiting');
  // Asked of a reviewer: theirs again once everybody has answered, or one is late (WHIT-2355).
  const waiting = lists.waiting.filter((item) => item.state !== 'asked');
  const asked = lists.waiting.filter((item) => item.state === 'asked');
  const { answered } = lists.all;
  const { language, wordsOf } = useSearched();
  const [words, setWords] = useState('');
  const found = waiting.filter((item) => matches(words, wordsOf(item)));
  const applications = lists.all.applications.filter((item) => matches(words, [...wordsOf(item), ...item.people]));
  const list = (
    <Waiting
      items={waiting}
      found={found}
      asked={asked.filter((item) => matches(words, [...wordsOf(item), ...(item.with_reviewers?.people ?? [])]))}
      words={words}
      together={canSendTogether(lists.waiting)}
      answered={answered.filter((item) => matches(words, [item.headline, localizedText(item.form, language, 'en', ''), item.to]))}
    />
  );
  const finder = waiting.length + asked.length + answered.length > 1 || lists.all.applications.length > 1 ? <Finder words={words} onWords={setWords} /> : null;
  if (lists.all.applications.length === 0) {
    return (
      <div className="mx-auto grid w-full max-w-[53.75rem] gap-6">
        {finder}
        {list}
      </div>
    );
  }
  return (
    <Tabs value={tab} onValueChange={setTab} className="mx-auto w-full max-w-[53.75rem] gap-6" data-easy-sizes="">
      {finder}
      <TabsList variant="page" aria-label={t('easyReview.lists', 'Applications')}>
        <TabsTrigger value="waiting" className={TAB}>
          {t('easyReview.lists.waiting', 'Waiting for you')}{' '}
          <span className="min-w-6 rounded-full bg-primary px-1.5 text-center text-sm leading-6 text-primary-foreground tabular-nums">{found.length}</span>
        </TabsTrigger>
        <TabsTrigger value="all" className={TAB}>
          {t('easyReview.lists.all', 'All applications')} <span className="text-sm font-normal tabular-nums">{applications.length}</span>
        </TabsTrigger>
      </TabsList>
      <TabsContent value="waiting">{list}</TabsContent>
      <TabsContent value="all">
        <AllReviews applications={applications} words={words} />
      </TabsContent>
    </Tabs>
  );
}

/** What of an application a search looks in. */
function useSearched() {
  const language = useLanguageCode();
  const wordsOf = (item: Pick<GuidedReviewItem, 'headline' | 'form' | 'reference' | 'applicant'>) => [item.headline, localizedText(item.form, language, 'en', ''), item.reference, item.applicant];
  return { language, wordsOf };
}

function useGroupWords(): Record<Group, string> {
  const t = useTranslation('documents');
  return {
    give_opinion: t('easyReview.group.opinion', 'Your opinion'),
    returned: t('easyReview.group.returned', 'Returned to you'),
    changed: t('easyReview.group.changed', 'Changed by the applicant'),
    opinions: t('easyReview.group.answered', 'Reviewers answered'),
    late: t('easyReview.group.late', 'A reviewer is late'),
    certificate: t('easyReview.group.certificate', 'Certificates to sign'),
    decide: t('easyReview.group.decide', 'Your decision'),
    new: t('easyReview.group.new', 'New'),
  };
}

function useBy(): (item: GuidedReviewItem) => string {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { date } = useDateDisplay();
  return (item) => {
    const sent = date(item.sent_at);
    return [item.applicant, sent !== null && t('easyReview.list.sent', 'sent {date}', { date: sent }), item.on_behalf_of && t('easyReview.list.standIn', 'instead of {name}', { name: item.on_behalf_of.name })]
      .filter(Boolean)
      .join(comma);
  };
}

/** `found` are the ones that match what was searched for, and all of them without a search. */
function Waiting({ items, found, asked, words: searched, together, answered }: { items: GuidedReviewItem[]; found: GuidedReviewItem[]; asked: GuidedReviewItem[]; words: string; together: boolean; answered: ReviewLists['all']['answered'] }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const { date } = useDateDisplay();
  const home = useHomePath();
  const words = useReviewWords();
  const titleOf = useReviewsTitle();
  const by = useBy();
  const [all, setAll] = useState(false);
  const [chosen, setChosen] = useState<Group | null>(null);
  const groupWords = useGroupWords();
  const count = (one: Group) => found.filter((item) => item.state === one).length;
  // A search can leave the chosen one empty: then all that match show.
  const group = chosen !== null && count(chosen) > 0 ? chosen : null;
  const finding = searched.trim() !== '' || group !== null;
  const [next] = items;
  const rest = !finding ? found.slice(1) : group === null ? found : found.filter((item) => item.state === group);
  const shown = all ? rest : rest.slice(0, SHOWN);
  const grouped = GROUPS.filter((one) => count(one) > 0).length > 1;
  const others = finding ? t('easyReview.list.found', 'What you are looking for') : t('easyReview.list.others', 'Or choose another');
  const row = (item: GuidedReviewItem) => {
    const { title, line } = words(item);
    return {
      key: String(item.route_id),
      title,
      line: (
        <>
          <span className="block">{by(item)}</span>
          <span className="block font-semibold">{line}</span>
        </>
      ),
      href: reviewHref(item),
    };
  };
  return (
    <EasyPage title={next === undefined ? t('easyReview.list.none', 'No application is waiting for you') : titleOf(items)} wide>
      {items.length > 1 && grouped && (
        <Choices
          value={group}
          onChange={(one) => {
            setChosen(one);
            setAll(false);
          }}
          total={found.length}
          choices={GROUPS.map((one) => ({ key: one, label: groupWords[one], n: count(one) }))}
        />
      )}
      {finding ? (
        rest.length === 0 && asked.length === 0 && answered.length === 0 && <NothingFound words={searched} />
      ) : next === undefined ? (
        <Buttons>
          <EasyButton main label={t('easyReview.list.home', 'Go to Home')} href={home} />
        </Buttons>
      ) : (
        <Next item={next} />
      )}
      {together && !finding && <SendTogether />}
      {rest.length > 0 && (
        <section className="grid gap-4">
          <h2 className={finding ? 'sr-only' : 'text-lg font-semibold'}>{others}</h2>
          {grouped ? (
            GROUPS.filter((one) => shown.some((item) => item.state === one)).map((one) => (
              <section key={one} className="grid gap-2">
                <h3 className="font-semibold">{groupWords[one]}</h3>
                <Rows label={groupWords[one]} rows={shown.filter((item) => item.state === one).map(row)} />
              </section>
            ))
          ) : (
            <Rows label={others} rows={shown.map(row)} />
          )}
          {shown.length < rest.length && (
            <Button variant="outline" className="h-auto min-h-14 px-6 py-3.5 text-base whitespace-normal sm:justify-self-start" onClick={() => setAll(true)}>
              {t('easyReview.list.more', 'Show the other {n}', { n: rest.length - shown.length })}
            </Button>
          )}
        </section>
      )}
      {group === null && asked.length > 0 && (
        <section className="grid gap-4" data-testid="reviews-with-reviewer">
          <h2 className="text-lg font-semibold">{t('withReviewer.group', 'With a reviewer')}</h2>
          <Rows label={t('withReviewer.group', 'With a reviewer')} rows={asked.map(row)} />
        </section>
      )}
      {answered.length > 0 && (
        <section className="grid gap-4">
          <h2 className="text-lg font-semibold">{t('easyReview.list.answered', 'You answered')}</h2>
          <Rows
            label={t('easyReview.list.answered', 'You answered')}
            rows={answered.map((one) => {
              const on = date(one.answered_at);
              const who = one.to ?? t('where.somebody', 'Somebody');
              return {
                key: String(one.route_id),
                title: one.headline ?? localizedText(one.form, language, 'en', t('subject.untitled', 'Request')),
                line: on === null ? t('where.sentTo', 'Sent to {who}', { who }) : t('easyReview.list.answeredOn', 'Sent to {who} on {date}', { who, date: on }),
                href: `/admin/routes/${encodeURIComponent(one.subject_type)}/${one.subject_id}`,
              };
            })}
          />
        </section>
      )}
      <EasyLink label={t('easyReview.list.else', 'See everything else in the Inbox')} href={INBOX} />
    </EasyPage>
  );
}

/** One card, a line between each. */
function Rows({ label, rows }: { label: string; rows: { key: string; title: string; line: ReactNode; href: string }[] }) {
  return (
    <ul aria-label={label} className="grid overflow-hidden rounded-card border border-border bg-card">
      {rows.map((row) => (
        <li key={row.key} className="border-t border-border first:border-t-0">
          <EasyAnchor href={row.href} className="flex min-h-22 items-center gap-4 px-5 py-4 outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-7">
            <span className="grid min-w-0 flex-1 gap-0.5">
              <span className="font-semibold break-words">
                <bdi>{row.title}</bdi>
              </span>
              <span className="text-sm break-words">{row.line}</span>
            </span>
            <Icon name="chevron-right" size={24} />
          </EasyAnchor>
        </li>
      ))}
    </ul>
  );
}

/** The one to start with. */
function Next({ item }: { item: GuidedReviewItem }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const words = useReviewWords();
  const by = useBy();
  const days = useDays();
  const notes = useNotesCounted();
  const overall = useOverallWords();
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { title, line, button } = words(item);
  const { answers } = item;
  const asked = item.state === 'give_opinion';
  return (
    <EasyCard>
      <p className="text-sm font-medium text-link">{answers === null ? t('easyReview.list.next', 'Next for you') : t('easyReview.list.answer', 'A reviewer answered')}</p>
      <div className="grid gap-2">
        <h2 className="text-xl leading-snug font-semibold break-words">
          <bdi>{title}</bdi>
        </h2>
        {!asked && <p>{by(item)}</p>}
        {answers === null ? (
          <p className="font-semibold">{line}</p>
        ) : (
          answers.people.map((one, i) => {
            const name = one.name || t('record.person.former', 'A former member');
            const said = [one.overall === null ? null : overall[one.overall], one.notes > 0 && notes(one.notes)].filter(Boolean).join(comma);
            return <p key={i} className="font-semibold">{said === '' ? name : t('easyReview.list.said', '{name}: {opinion}', { name, opinion: said })}</p>;
          })
        )}
        {answers !== null && answers.sections.length > 0 && (
          <ul className="grid gap-0.5">
            {answers.sections.map((one, i) => (
              <li key={i}>
                {t('easyReview.list.said', '{name}: {opinion}', { name: localizedText(one.title, language, 'en', '') || t('easyReview.asWhole', 'The application as a whole'), opinion: notes(one.notes) })}
              </li>
            ))}
          </ul>
        )}
        {asked && item.due_at !== null && <p className="font-semibold">{days.answerBy(item.due_at)}</p>}
        {item.message && <blockquote dir="auto" className="rounded-card border border-primary/40 bg-primary-tint px-4 py-3 break-words whitespace-pre-line">{item.message}</blockquote>}
      </div>
      <Buttons>
        <EasyButton main label={button} href={reviewHref(item)} />
        {answers !== null ? (
          <EasyButton label={t('easyReview.list.readAll', 'Read it all')} href={reviewPage(item, 'read.1')} />
        ) : (
          item.can_ask && <EasyButton label={t('easyReview.ask', 'Ask a reviewer first')} href={reviewPage(item, 'ask')} />
        )}
      </Buttons>
    </EasyCard>
  );
}
