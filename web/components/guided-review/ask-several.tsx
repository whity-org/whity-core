'use client';

/**
 * Sending several applications to reviewers together (WHIT-2173): choose the
 * applications, choose the reviewers, check, send. Each reviewer gets one
 * email. Nothing is sent before the last button.
 */
import { useState, type ReactNode } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import type { components } from '@whity/api-client';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { localizedText } from '@whity/ui/localized-text';
import { EasyButton, EasyCard, EasyFailed, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH, type GuidedReviewItem } from '@/lib/guided-reviews';
import { DAYS, later, MAX_MESSAGE, MOST, NOTHING_ASKED, useDaysWords, useReadingWords, type Asking } from './asking';
import { Buttons, EmailCard, Fact, PickOne, PickPerson, Quoted, SentMark, useNames } from './parts';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Item = components['schemas']['ReviewAskSeveralItem'];
type People = components['schemas']['ReviewAskSeveralPeopleResponse']['data'];
type Person = People['people'][number];
type Done = components['schemas']['ReviewAskSeveralDoneResponse']['data'];

/** The server's own limit. */
const MAX_APPLICATIONS = 50;

const at = (step: string) => `${REVIEWS_PATH}?at=${step}`;

/** Whether the list offers it: with one application there is "Ask a reviewer first". */
export function canSendTogether(items: GuidedReviewItem[]): boolean {
  return items.filter((item) => item.can_ask || ((item.state === 'asked' || item.state === 'opinions') && item.on_behalf_of === null)).length > 1;
}

/** On the list, where it starts. */
export function SendTogether() {
  const t = useTranslation('documents');
  return (
    <section className="grid items-center gap-5 rounded-card border border-border bg-card p-5 sm:flex sm:p-7">
      <div className="grid flex-1 gap-1">
        <h2 className="font-semibold">{t('easyReview.together', 'Send several to reviewers together')}</h2>
        <p>{t('easyReview.together.line', 'Choose the applications once. Each reviewer gets one email for all of them.')}</p>
      </div>
      <div className="grid shrink-0">
        <EasyButton label={t('easyReview.together.choose', 'Choose applications')} href={at('together')} />
      </div>
    </section>
  );
}

/** The step in the address, or null for the list. */
export function useTogetherStep(): string | null {
  const step = useSearchParams().get('at');
  return step !== null && ['together', 'reviewers', 'send', 'sent'].includes(step) ? step : null;
}

export function AskSeveral({ step }: { step: string }) {
  const items = useFetch<Item[]>(async () => {
    const { data, response } = await api.GET('/api/v1/me/reviews/ask');
    if (!response.ok || !data?.data) throw new Error('together');
    return data.data;
  }, []);
  const router = useRouter();
  const [chosen, setChosen] = useState<number[]>([]);
  const [asking, setAsking] = useState<Asking>(NOTHING_ASKED);
  const [done, setDone] = useState<Sent | null>(null);
  if (items.data === null) return items.error !== null ? <EasyFailed onRetry={() => void items.refetch()} /> : <EasyLoading />;

  const picked = items.data.filter((item) => item.can_ask && chosen.includes(item.route_id));
  // After a reload nothing is chosen any more, so it starts again.
  if (step === 'sent' && done !== null) return <SentTogether key="sent" done={done} />;
  if ((step === 'reviewers' || step === 'send') && picked.length > 0 && picked.length <= MAX_APPLICATIONS) {
    return step === 'send' && asking.people.length > 0 ? (
      <CheckTogether
        key="send"
        items={picked}
        asking={asking}
        onSent={(sent) => {
          setDone(sent);
          setChosen([]);
          setAsking(NOTHING_ASKED);
          router.replace(at('sent'));
        }}
      />
    ) : (
      <ChooseReviewers key="reviewers" items={picked} asking={asking} onAsking={setAsking} />
    );
  }
  return <ChooseApplications key="together" items={items.data} chosen={picked.map((item) => item.route_id)} onChoose={setChosen} />;
}

function useTitleOf(): (item: Item) => string {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  return (item) => item.headline ?? localizedText(item.form, language, 'en', t('subject.untitled', 'Request'));
}

/** Two are named with "and", as they are said. */
function useWho(): (people: { name: string }[]) => string {
  const t = useTranslation('documents');
  const names = useNames();
  return (people) => (people.length === 2 ? t('easyReview.together.and', '{a} and {b}', { a: names([people[0]], 1), b: names([people[1]], 1) }) : names(people, people.length));
}

function Step({ children }: { children: ReactNode }) {
  return <span className="font-semibold text-link">{children}</span>;
}

function ChooseApplications({ items, chosen, onChoose }: { items: Item[]; chosen: number[]; onChoose: (chosen: number[]) => void }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const router = useRouter();
  const titleOf = useTitleOf();
  const who = useWho();
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { date } = useDateDisplay();
  const free = items.filter((item) => item.can_ask);
  const others = items.filter((item) => !item.can_ask);
  const n = chosen.length;
  const tooMany = n > MAX_APPLICATIONS;
  const most = Math.min(free.length, MAX_APPLICATIONS);

  const by = (item: Item) => {
    if (item.asked.length > 0) return t('easyReview.together.asked', '{who} was asked, no answer yet', { who: who(item.asked.map((name) => ({ name }))) });
    const sent = date(item.sent_at);
    return [item.applicant, sent !== null && t('easyReview.list.sent', 'sent {date}', { date: sent })].filter(Boolean).join(comma);
  };
  const why: Record<string, string> = {
    decide: t('easyReview.together.why.decide', 'It waits for your decision, not for an opinion'),
    certificate: t('easyReview.together.why.certificate', 'It is approved. It waits for its certificate'),
    give_opinion: t('easyReview.together.why.give_opinion', 'It waits for your own opinion'),
    stage: t('easyReview.together.why.stage', 'No reviewer is asked at this stage'),
    nobody: t('easyReview.together.why.nobody', 'There is nobody to ask about it'),
    all_asked: t('easyReview.together.why.all_asked', 'Every reviewer was asked already'),
  };

  return (
    // One block, not a grid: the bar stays in view for as long as all of this is.
    <div className="mx-auto w-full max-w-[53.75rem]">
      <EasyPage
        wide
        above={<Step>{t('easyReview.together.step1', 'Step 1 of 3: choose the applications')}</Step>}
        title={free.length === 0 ? t('easyReview.together.none', 'There is nothing to send to reviewers now') : t('easyReview.together.which', 'Which applications do you want to send to reviewers?')}
      >
        {free.length > 0 && (
          <EasyNote>
            <span className="font-semibold">{t('easyReview.together.how', 'Press each application you want to send. A tick means it will be sent.')}</span>
            <span className="block">{t('easyReview.together.notYet', 'Nothing is sent yet. Next you choose the reviewers, then check everything.')}</span>
          </EasyNote>
        )}
        {free.length > 1 && (
          <Buttons>
            {n >= most ? (
              <EasyButton label={t('easyReview.together.chooseNone', 'Choose none')} onClick={() => onChoose([])} />
            ) : (
              <EasyButton
                label={most < free.length ? t('easyReview.together.chooseFirst', 'Choose the first {n}', { n: most }) : t('easyReview.together.chooseAll', 'Choose all {n}', { n: most })}
                onClick={() => onChoose(free.slice(0, most).map((item) => item.route_id))}
              />
            )}
          </Buttons>
        )}
        {free.length > 0 && (
          <section className="grid gap-3">
            <h2 className="font-semibold">{t('easyReview.together.can', 'You can send these')}</h2>
            <ul aria-label={t('easyReview.together.can', 'You can send these')} className="grid gap-3">
              {free.map((item) => (
                <li key={item.route_id} className="grid">
                  <PickPerson
                    strong
                    name={titleOf(item)}
                    line={by(item)}
                    state={t('easyReview.together.willBeSent', 'Will be sent')}
                    checked={chosen.includes(item.route_id)}
                    onChange={(checked) => onChoose(checked ? [...chosen, item.route_id] : chosen.filter((id) => id !== item.route_id))}
                  />
                </li>
              ))}
            </ul>
          </section>
        )}
        {others.length > 0 && (
          <section className="grid gap-3">
            <h2 className="font-semibold">
              {counted(others.length, {
                one: t('easyReview.together.cannot.one', 'You can’t send this one'),
                two: t('easyReview.together.cannot.two', 'You can’t send these two'),
                few: t('easyReview.together.cannot.few', 'You can’t send these'),
                other: t('easyReview.together.cannot.other', 'You can’t send these'),
              })}
            </h2>
            <ul className="grid overflow-hidden rounded-card border border-border bg-muted">
              {others.map((item) => (
                <li key={item.route_id} className="grid min-h-22 content-center gap-0.5 border-t border-border px-5 py-4 first:border-t-0 sm:px-7">
                  <bdi className="font-semibold break-words">{titleOf(item)}</bdi>
                  <span className="text-sm">{why[item.reason ?? 'stage']}</span>
                </li>
              ))}
            </ul>
          </section>
        )}
        {tooMany && <EasyProblem>{t('easyReview.together.tooMany', 'Choose at most {n} applications at once.', { n: MAX_APPLICATIONS })}</EasyProblem>}
        {free.length === 0 && (
          <Buttons>
            <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
          </Buttons>
        )}
      </EasyPage>
      {free.length > 0 && (
        <div
          role="group"
          aria-label={t('easyReview.bar', 'Next')}
          data-phone-dock=""
          className="sticky bottom-0 z-10 -mx-4 mt-6 flex flex-wrap items-center gap-3 border-t border-border bg-card px-4 py-3 text-base text-foreground sm:mx-0 sm:rounded-t-card sm:border-x sm:px-5"
        >
          <p role="status" className="flex-1 font-semibold max-sm:basis-full">
            {n === 0
              ? t('easyReview.together.nothing', 'Nothing chosen yet')
              : counted(n, {
                  one: t('easyReview.together.chosen.one', '1 application chosen'),
                  two: t('easyReview.together.chosen.two', '2 applications chosen'),
                  few: t('easyReview.together.chosen.few', '{n} applications chosen', { n }),
                  other: t('easyReview.together.chosen.other', '{n} applications chosen', { n }),
                })}
          </p>
          <Button className="mb-0 ml-0 h-auto min-h-12 px-5 py-2.5 text-base whitespace-normal max-sm:flex-1 max-sm:px-3" disabled={n === 0 || tooMany} onClick={() => router.push(at('reviewers'))}>
            {t('easyReview.together.toReviewers', 'Next: choose reviewers')}
          </Button>
          <Button variant="outline" className="h-auto min-h-12 px-5 py-2.5 text-base whitespace-normal max-sm:self-stretch" onClick={() => router.push(REVIEWS_PATH)}>
            {t('easyReview.together.cancel', 'Cancel')}
          </Button>
        </div>
      )}
    </div>
  );
}

function usePeople(items: Item[], days: number | null) {
  const routes = items.map((item) => item.route_id).join(',');
  return useFetch<People>(async () => {
    const { data, response } = await api.GET('/api/v1/me/reviews/ask/people', { params: { query: { routes, ...(days === null ? {} : { days }) } } });
    if (!response.ok || !data?.data) throw new Error('reviewers');
    return data.data;
  }, [routes, days]);
}

function ChooseReviewers({ items, asking, onAsking }: { items: Item[]; asking: Asking; onAsking: (asking: Asking) => void }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const router = useRouter();
  const reading = useReadingWords();
  const daysWords = useDaysWords();
  const { date } = useDateDisplay();
  const [missing, setMissing] = useState(false);
  const shown = usePeople(items, null);
  if (shown.data === null) return shown.error !== null ? <EasyFailed onRetry={() => void shown.refetch()} /> : <EasyLoading />;

  const { people, default_days, due_at } = shown.data;
  const free = people.filter((one) => one.applications.length > 0);
  const picked = asking.people.filter((id) => free.some((one) => one.profile_id === id));
  const days = asking.days ?? default_days;
  const n = items.length;

  const lineOf = (one: Person) => {
    const parts = [
      one.asked.length > 0 &&
        counted(one.asked.length, {
          one: t('easyReview.together.already.one', 'Already asked about 1 of these. Only the others are sent.'),
          two: t('easyReview.together.already.two', 'Already asked about 2 of these. Only the others are sent.'),
          few: t('easyReview.together.already.few', 'Already asked about {n} of these. Only the others are sent.', { n: one.asked.length }),
          other: t('easyReview.together.already.other', 'Already asked about {n} of these. Only the others are sent.', { n: one.asked.length }),
        }),
      one.left_out.length > 0 &&
        counted(one.left_out.length, {
          one: t('easyReview.together.leftOut.one', 'Can’t be asked about 1 of these.'),
          two: t('easyReview.together.leftOut.two', 'Can’t be asked about 2 of these.'),
          few: t('easyReview.together.leftOut.few', 'Can’t be asked about {n} of these.', { n: one.left_out.length }),
          other: t('easyReview.together.leftOut.other', 'Can’t be asked about {n} of these.', { n: one.left_out.length }),
        }),
    ].filter(Boolean);
    return parts.length > 0 ? parts.join(' ') : reading(one.reading);
  };

  return (
    <EasyPage
      wide
      above={<Step>{t('easyReview.together.step2', 'Step 2 of 3: choose the reviewers')}</Step>}
      title={counted(n, {
        one: t('easyReview.together.whom.one', 'Who should read this application?'),
        two: t('easyReview.together.whom.two', 'Who should read the 2 applications?'),
        few: t('easyReview.together.whom.few', 'Who should read the {n} applications?', { n }),
        other: t('easyReview.together.whom.other', 'Who should read the {n} applications?', { n }),
      })}
    >
      {free.length === 0 ? (
        <EasyNote icon="users">{t('easyReview.together.nobody', 'Nobody is left to ask about these. Choose other applications.')}</EasyNote>
      ) : (
        <p>{t('easyReview.whom.line', 'They write notes on the answers. Only you see the notes.')}</p>
      )}
      {people.length > 0 && (
        <ul aria-label={t('easyReview.reviewers', 'Reviewers')} className="grid gap-3">
          {people.map((one) => {
            const name = one.name || t('record.person.former', 'A former member');
            return one.applications.length === 0 ? (
              <li key={one.profile_id} className="grid gap-0.5 rounded-card border border-border bg-muted px-5 py-3.5">
                <bdi className="font-semibold break-words">{name}</bdi>
                <span className="text-sm">{one.asked.length > 0 ? t('easyReview.ask.already', 'Already asked. No answer yet.') : t('easyReview.together.cannotRead', 'Can’t be asked about these.')}</span>
              </li>
            ) : (
              <li key={one.profile_id} className="grid">
                <PickPerson
                  name={name}
                  line={lineOf(one)}
                  checked={picked.includes(one.profile_id)}
                  onChange={(checked) => {
                    setMissing(false);
                    onAsking({ ...asking, people: checked ? [...picked, one.profile_id] : picked.filter((id) => id !== one.profile_id) });
                  }}
                />
              </li>
            );
          })}
        </ul>
      )}
      {free.length > 0 && (
        <>
          <section className="grid gap-3">
            <h2 className="font-semibold">{t('easyReview.days', 'How long do they have?')}</h2>
            <PickOne
              label={t('easyReview.days', 'How long do they have?')}
              value={days}
              onChange={(chosen) => onAsking({ ...asking, days: chosen })}
              options={[...new Set([...DAYS, default_days])].sort((a, b) => a - b).map((value) => {
                const until = date(later(due_at, shown.data?.days ?? default_days, value));
                return { value, label: daysWords(value), line: until === null ? undefined : t('easyReview.days.until', 'until {date}', { date: until }) };
              })}
            />
          </section>
          <EasyText
            label={t('easyReview.ask.message', 'What should they look at?')}
            hint={t('easyReview.together.sameWords', 'You can leave it empty. The same words go with every application.')}
            value={asking.message}
            onChange={(message) => onAsking({ ...asking, message })}
            maxLength={MAX_MESSAGE}
          />
          {missing && picked.length === 0 && <EasyProblem>{t('easyReview.whom.missing', 'Choose at least one person.')}</EasyProblem>}
          {picked.length > MOST && <EasyProblem>{t('easyReview.whom.tooMany', 'Choose at most {n} people at once.', { n: MOST })}</EasyProblem>}
        </>
      )}
      <Buttons>
        {free.length > 0 && (
          <EasyButton
            main
            label={t('easyReview.together.toCheck', 'Next: check before sending')}
            onClick={() => {
              if (picked.length === 0 || picked.length > MOST) return setMissing(true);
              onAsking({ ...asking, people: picked });
              router.push(at('send'));
            }}
          />
        )}
        <EasyButton icon="chevron-left" label={t('easyReview.together.otherApplications', 'Choose other applications')} href={at('together')} />
      </Buttons>
    </EasyPage>
  );
}

interface Sent {
  people: Person[];
  items: Item[];
  result: Done;
}

/** "5 applications" */
function useApplications(): (n: number) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  return (n) =>
    counted(n, {
      one: t('easyReview.together.n.one', '1 application'),
      two: t('easyReview.together.n.two', '2 applications'),
      few: t('easyReview.together.n.few', '{n} applications', { n }),
      other: t('easyReview.together.n.other', '{n} applications', { n }),
    });
}

function CheckTogether({ items, asking, onSent }: { items: Item[]; asking: Asking; onSent: (sent: Sent) => void }) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const counted = useCounted();
  const applications = useApplications();
  const titleOf = useTitleOf();
  const who = useWho();
  const { date } = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const shown = usePeople(items, asking.days);
  if (shown.data === null) return shown.error !== null ? <EasyFailed onRetry={() => void shown.refetch()} /> : <EasyLoading />;

  const { days } = shown.data;
  const people = shown.data.people.filter((one) => asking.people.includes(one.profile_id) && one.applications.length > 0);
  const n = people.length;
  const going = items.filter((item) => people.some((one) => one.applications.includes(item.route_id)));
  const gone = items.filter((item) => !shown.data?.applications.includes(item.route_id));
  const titles = (ids: number[]) => items.filter((item) => ids.includes(item.route_id)).map((item) => t('easyReview.together.quoted', '“{title}”', { title: titleOf(item) })).join(' ');
  const due = date(shown.data.due_at);
  const message = asking.message.trim();
  const silent = people.filter((one) => one.email === null);
  // The same words in the same language are shown once.
  const emails = new Map<string, Person[]>();
  for (const one of people) {
    if (one.email === null) continue;
    const key = JSON.stringify(one.email);
    emails.set(key, [...(emails.get(key) ?? []), one]);
  }

  async function send() {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { data, response, error } = await api.POST('/api/v1/me/reviews/ask', {
        body: { routes: items.map((item) => item.route_id), reviewers: people.map((one) => one.profile_id), days, message: message === '' ? null : message },
      });
      if (response.ok && data?.data) return onSent({ people, items, result: data.data });
      setProblem(whyRefused(error, failed));
    } catch {
      setProblem(failed);
    }
    setBusy(false);
  }

  return (
    <EasyPage
      wide
      above={<Step>{t('easyReview.together.step3', 'Step 3 of 3: check, then send')}</Step>}
      title={n === 0 ? t('easyReview.askcheck.nobody', 'Nobody is left to ask') : t('easyReview.together.check', 'Send to {who}?', { who: who(people) })}
    >
      {n === 0 && <EasyNote icon="users">{t('easyReview.askcheck.nobodyLine', 'The people you chose were asked already, or can’t be asked any more. Choose somebody else.')}</EasyNote>}
      {n > 0 && (
        <>
          <section className="grid gap-3">
            <h2 className="font-semibold">
              {counted(n, {
                one: t('easyReview.together.gets.one', 'What this reviewer gets'),
                two: t('easyReview.together.gets.two', 'What each of them gets'),
                few: t('easyReview.together.gets.few', 'What each of them gets'),
                other: t('easyReview.together.gets.other', 'What each of them gets'),
              })}
            </h2>
            <ul className="grid overflow-hidden rounded-card border border-border bg-card">
              {people.map((one) => (
                <li key={one.profile_id} className="grid min-h-22 content-center gap-0.5 border-t border-border px-5 py-4 first:border-t-0 sm:px-7">
                  <bdi className="font-semibold break-words">{one.name || t('record.person.former', 'A former member')}</bdi>
                  <span>{one.email === null ? applications(one.applications.length) : t('easyReview.together.oneEmail', '{applications}, one email', { applications: applications(one.applications.length) })}</span>
                  {one.asked.length > 0 && <span className="text-sm break-words">{t('easyReview.together.not.asked', 'Not {titles}: already asked, no answer yet.', { titles: titles(one.asked) })}</span>}
                  {one.left_out.length > 0 && <span className="text-sm break-words">{t('easyReview.together.not.leftOut', 'Not {titles}: this person can’t be asked.', { titles: titles(one.left_out) })}</span>}
                </li>
              ))}
            </ul>
          </section>
          <section className="grid gap-3">
            <h2 className="font-semibold">{t('easyReview.together.sending', 'What is sent')}</h2>
            <EasyCard>
              <ul className="grid gap-1.5 font-semibold">
                {going.map((item) => (
                  <li key={item.route_id} className="break-words">
                    <bdi>{titleOf(item)}</bdi>
                  </li>
                ))}
              </ul>
            </EasyCard>
          </section>
          {gone.length > 0 && <EasyNote>{t('easyReview.together.gone', 'Left out, because it can’t be sent any more: {titles}.', { titles: titles(gone.map((item) => item.route_id)) })}</EasyNote>}
          {[...emails.entries()].map(([key, readers]) => {
            const email = readers[0].email;
            return email === null ? null : (
              <EmailCard key={key} to={who(readers)} language={email.language} subject={email.subject} button={email.button}>
                <p className="break-words">{email.body}</p>
              </EmailCard>
            );
          })}
          {message !== '' && (
            <section className="grid gap-2">
              <h2 className="font-semibold">
                {counted(n, {
                  one: t('easyReview.together.words.one', 'What you wrote to them'),
                  two: t('easyReview.together.words.two', 'What you wrote to them'),
                  few: t('easyReview.together.words.few', 'What you wrote to them'),
                  other: t('easyReview.together.words.other', 'What you wrote to them'),
                })}
              </h2>
              <Quoted>{message}</Quoted>
              <p className="text-sm">
                {counted(n, {
                  one: t('easyReview.together.wordsWhere.one', 'They read this on each application’s page, not in the email.'),
                  two: t('easyReview.together.wordsWhere.two', 'They read this on each application’s page, not in the email.'),
                  few: t('easyReview.together.wordsWhere.few', 'They read this on each application’s page, not in the email.'),
                  other: t('easyReview.together.wordsWhere.other', 'They read this on each application’s page, not in the email.'),
                })}
              </p>
            </section>
          )}
          <ul className="grid gap-3">
            {silent.length > 0 && <Fact icon="mail">{t('easyReview.check.noEmail', 'No email goes to {who}. It waits for them in Whity.', { who: who(silent) })}</Fact>}
            {due !== null && (
              <Fact icon="clock">
                {counted(n, {
                  one: t('easyReview.together.due.one', 'They have until {date}. They get one reminder for all of them before that, and one if the day passes.', { date: due }),
                  two: t('easyReview.together.due.two', 'They have until {date}. Each gets one reminder for all of them before that, and one if the day passes.', { date: due }),
                  few: t('easyReview.together.due.few', 'They have until {date}. Each gets one reminder for all of them before that, and one if the day passes.', { date: due }),
                  other: t('easyReview.together.due.other', 'They have until {date}. Each gets one reminder for all of them before that, and one if the day passes.', { date: due }),
                })}
              </Fact>
            )}
            <Fact icon="user">{t('easyReview.together.applicants', 'The applicants are told nothing.')}</Fact>
            <Fact icon="undo">{t('easyReview.together.undo', 'You can take it back until they answer.')}</Fact>
          </ul>
        </>
      )}
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        {n > 0 && <EasyButton main icon="send" label={t('easyReview.together.send', 'Send')} loading={busy} disabled={busy} onClick={() => void send()} />}
        <EasyButton icon="chevron-left" label={t('easyReview.together.change', 'Change it')} href={at('reviewers')} />
      </Buttons>
    </EasyPage>
  );
}

/** Who was asked, and what was left out and why. All of it can be taken back. */
function SentTogether({ done: { people, items, result } }: { done: Sent }) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const counted = useCounted();
  const titleOf = useTitleOf();
  const who = useWho();
  const [state, setState] = useState<'idle' | 'busy' | 'back'>('idle');
  const [problem, setProblem] = useState<string | null>(null);
  const [left, setLeft] = useState(0);
  const asked = people.filter((one) => result.asked.some((request) => request.reviewer_profile_id === one.profile_id));

  const title = (routeId: number) => {
    const item = items.find((one) => one.route_id === routeId);
    return item === undefined ? '' : titleOf(item);
  };
  const skipped = result.skipped.filter((one) => one.reviewer_profile_id === null);
  const lines = result.skipped.map((one) => {
    const about = { title: title(one.route_id), who: who(people.filter((person) => person.profile_id === one.reviewer_profile_id)) };
    switch (one.reason) {
      case 'withdrawn':
        return t('easyReview.together.skipped.withdrawn', '“{title}” was taken back by the person who sent it, so nobody was asked about it.', about);
      case 'asked':
        return t('easyReview.together.skipped.asked', '{who} was not asked about “{title}” again: already asked, no answer yet.', about);
      case 'left_out':
        return t('easyReview.together.skipped.left_out', '{who} can’t be asked about “{title}”.', about);
      case 'failed':
        return t('easyReview.together.skipped.failed', '“{title}” could not be sent. Try it again.', about);
      default:
        return t('easyReview.together.skipped.gone', '“{title}” is no longer with you, so nobody was asked about it.', about);
    }
  });

  async function takeBack() {
    setState('busy');
    setProblem(null);
    const failed = t('easyReview.ask.takeBackFailed', 'It could not be taken back. Try again.');
    try {
      const { data, response, error } = await api.POST('/api/v1/me/reviews/ask/take-back', { body: { opinions: result.asked.map((one) => one.id) } });
      if (response.ok && data?.data) {
        setLeft(data.data.left.length);
        setState('back');
        return;
      }
      setProblem(whyRefused(error, failed));
    } catch {
      setProblem(failed);
    }
    setState('idle');
  }

  const toList = <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />;
  if (state === 'back') {
    return (
      <EasyPage key="back" wide above={left < result.asked.length ? <SentMark /> : undefined} title={left < result.asked.length ? t('easyReview.together.back', 'Taken back') : t('easyReview.together.backNone', 'Nothing was taken back')}>
        {left < result.asked.length && <p>{t('easyReview.together.backLine', 'The reviewers are told that their opinion is no longer needed.')}</p>}
        {left > 0 && (
          <EasyNote>
            {counted(left, {
              one: t('easyReview.together.backLeft.one', '1 request stays: it was answered, or it ended.'),
              two: t('easyReview.together.backLeft.two', '2 requests stay: they were answered, or they ended.'),
              few: t('easyReview.together.backLeft.few', '{n} requests stay: they were answered, or they ended.', { n: left }),
              other: t('easyReview.together.backLeft.other', '{n} requests stay: they were answered, or they ended.', { n: left }),
            })}
          </EasyNote>
        )}
        <Buttons>{toList}</Buttons>
      </EasyPage>
    );
  }
  return (
    <EasyPage key="sent" wide above={asked.length > 0 ? <SentMark /> : undefined} title={asked.length > 0 ? t('where.sentTo', 'Sent to {who}', { who: who(asked) }) : t('easyReview.together.nothingSent', 'Nothing was sent')}>
      {asked.length > 0 && <p>{t('easyReview.together.stay', 'The applications stay with you. You are told when an opinion arrives.')}</p>}
      {lines.length > 0 && (
        <EasyNote>
          {skipped.length > 0 && (
            <span className="block font-semibold">
              {counted(skipped.length, {
                one: t('easyReview.together.skipped.one', '1 application was skipped'),
                two: t('easyReview.together.skipped.two', '2 applications were skipped'),
                few: t('easyReview.together.skipped.few', '{n} applications were skipped', { n: skipped.length }),
                other: t('easyReview.together.skipped.other', '{n} applications were skipped', { n: skipped.length }),
              })}
            </span>
          )}
          {lines.map((line, i) => (
            <span key={i} className="block break-words">{line}</span>
          ))}
        </EasyNote>
      )}
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        {toList}
        {result.asked.length > 0 && <EasyButton icon="undo" label={t('easyReview.together.takeBack', 'Take it back')} loading={state === 'busy'} disabled={state === 'busy'} onClick={() => void takeBack()} />}
      </Buttons>
    </EasyPage>
  );
}
