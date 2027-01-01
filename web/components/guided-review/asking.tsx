'use client';

/**
 * Asking reviewers for their opinion (WHIT-1863): whom and by when, the email
 * word for word, and the page after. The application stays with whoever asks.
 */
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import type { RouteOpinionsState } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyFailed, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import type { GuidedRoute } from './model';
import { Buttons, EmailCard, Fact, PickOne, PickPerson, Quoted, SentPage, useNames } from './parts';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type AskPage = components['schemas']['GuidedAskResponse']['data'];
type Invited = AskPage['invited'][number];

/** The server's own limits. */
export const MAX_MESSAGE = 4000;
export const MOST = 20;
export const DAYS = [3, 7, 14];

/** What is being asked, kept over the page that asks for it and the one that shows it. */
export interface Asking {
  people: number[];
  /** Null until somebody chose another number than the stage's own. */
  days: number | null;
  message: string;
}
export const NOTHING_ASKED: Asking = { people: [], days: null, message: '' };

function useAskPage(routeId: number, days: number | null, version: number) {
  return useFetch<AskPage>(async () => {
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/ask', { params: { path: { routeId }, query: days === null ? {} : { days } } });
    if (!response.ok || !data?.data) throw new Error('ask');
    return data.data;
  }, [routeId, days, version]);
}

/** The day `days` from now, from the one the server gave for `from` days. */
export function later(due: string, from: number, days: number): string {
  return new Date(Date.parse(`${due.replace(' ', 'T')}Z`) + (days - from) * 86_400_000).toISOString();
}

/** "7 days" */
export function useDaysWords(): (n: number) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  return (n) =>
    counted(n, {
      one: t('easyReview.days.one', '1 day'),
      two: t('easyReview.days.two', '2 days'),
      few: t('easyReview.days.few', '{n} days', { n }),
      other: t('easyReview.days.other', '{n} days', { n }),
    });
}

/** What else somebody still has to read. */
export function useReadingWords(): (n: number) => string {
  const t = useTranslation('documents');
  const counted = useCounted();
  return (n) =>
    n === 0
      ? t('easyReview.reading.none', 'Nothing else to read now')
      : counted(n, {
          one: t('easyReview.reading.one', '1 other application to read'),
          two: t('easyReview.reading.two', '2 other applications to read'),
          few: t('easyReview.reading.few', '{n} other applications to read', { n }),
          other: t('easyReview.reading.other', '{n} other applications to read', { n }),
        });
}

interface Props {
  route: GuidedRoute;
  page: (to: string) => string;
  version: number;
  asking: Asking;
}

export function Ask({ route, page, version, asking, opinions, onAsking, onChanged }: Props & { opinions: RouteOpinionsState['data']; onAsking: (asking: Asking) => void; onChanged: () => void }) {
  const t = useTranslation('documents');
  const reading = useReadingWords();
  const daysWords = useDaysWords();
  const router = useRouter();
  const { date } = useDateDisplay();
  const [missing, setMissing] = useState(false);
  const shown = useAskPage(route.id, null, version);
  if (shown.data === null) return shown.error ? <EasyFailed onRetry={() => void shown.refetch()} /> : <EasyLoading />;

  const { people, invited, default_days, due_at } = shown.data;
  const free = people.filter((one) => !one.asked);
  const picked = asking.people.filter((id) => free.some((one) => one.profile_id === id));
  const days = asking.days ?? default_days;
  const choices = [...new Set([...DAYS, default_days])].sort((a, b) => a - b);

  return (
    <EasyPage wide title={t('easyReview.whom', 'Who should read it first?')}>
      {people.length === 0 ? (
        <EasyNote icon="users">
          {invited.length > 0
            ? t('easyReview.whom.nobodyYet', 'Nobody can be asked yet. The people below were invited and have not joined.')
            : t('easyReview.whom.nobody', 'There is nobody to ask. Ask an administrator to add reviewers, or go on without an opinion.')}
        </EasyNote>
      ) : (
        <p>{t('easyReview.whom.line', 'They write notes on the answers. Only you see the notes.')}</p>
      )}
      {(people.length > 0 || invited.length > 0) && (
        <ul aria-label={t('easyReview.reviewers', 'Reviewers')} className="grid gap-3">
          {people.map((one) => {
            const name = one.name || t('record.person.former', 'A former member');
            if (one.asked) {
              const open = opinions?.opinions.find((opinion) => opinion.can_cancel && opinion.reviewer.profile_id === one.profile_id);
              return <Asked key={one.profile_id} name={name} opinionId={open?.id ?? null} onChanged={onChanged} />;
            }
            return (
              <li key={one.profile_id} className="grid">
                <PickPerson
                  name={name}
                  line={reading(one.reading)}
                  checked={picked.includes(one.profile_id)}
                  onChange={(checked) => {
                    setMissing(false);
                    onAsking({ ...asking, people: checked ? [...picked, one.profile_id] : picked.filter((id) => id !== one.profile_id) });
                  }}
                />
              </li>
            );
          })}
          {invited.map((one) => (
            <NotJoined key={`invited-${one.id}`} routeId={route.id} invited={one} />
          ))}
        </ul>
      )}
      {free.length > 0 && (
        <>
          <section className="grid gap-3">
            <h2 className="font-semibold">{t('easyReview.days', 'How long do they have?')}</h2>
            <PickOne
              label={t('easyReview.days', 'How long do they have?')}
              value={days}
              onChange={(n) => onAsking({ ...asking, days: n })}
              options={choices.map((n) => {
                const until = date(later(due_at, default_days, n));
                return {
                  value: n,
                  label: daysWords(n),
                  line: until === null ? undefined : t('easyReview.days.until', 'until {date}', { date: until }),
                };
              })}
            />
            <p>{t('easyReview.days.reminder', 'They get one reminder before the day, and one if it passes. You are told too if somebody is late.')}</p>
          </section>
          <EasyText
            label={t('easyReview.ask.message', 'What should they look at?')}
            hint={t('easyReview.mayBeEmpty', 'You can leave it empty.')}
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
            label={t('easyReview.final.check', 'Check before sending')}
            onClick={() => (picked.length === 0 || picked.length > MOST ? setMissing(true) : router.push(page('askcheck')))}
          />
        )}
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={page('read.1')} />
      </Buttons>
    </EasyPage>
  );
}

const ROW = 'grid gap-3 rounded-card border border-border bg-card px-5 py-3.5';

/** Asked already: nothing more to choose, but it can be taken back. */
function Asked({ name, opinionId, onChanged }: { name: string; opinionId: number | null; onChanged: () => void }) {
  const t = useTranslation('documents');
  const refused = useRoutingRefusal();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  async function run(id: number) {
    setBusy(true);
    setProblem(await cancelAsk(id, refused, t('easyReview.ask.takeBackFailed', 'It could not be taken back. Try again.')));
    setBusy(false);
    onChanged();
  }

  return (
    <li className={ROW}>
      <span className="grid gap-0.5">
        <bdi className="font-semibold break-words">{name}</bdi>
        <span className="text-sm">{t('easyReview.ask.already', 'Already asked. No answer yet.')}</span>
      </span>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        {opinionId !== null && <EasyButton icon="undo" label={t('easyReview.ask.takeBackFrom', 'Take it back from {name}', { name })} loading={busy} disabled={busy} onClick={() => void run(opinionId)} />}
      </Buttons>
    </li>
  );
}

type Refused = ReturnType<typeof useRoutingRefusal>;

/** What went wrong, or null when nobody has to answer any more. */
async function cancelAsk(id: number, refused: Refused, otherwise: string): Promise<string | null> {
  try {
    const { response, error } = await api.POST('/api/v1/route-opinions/{id}/cancel', { params: { path: { id } } });
    return response.ok ? null : refused(error, otherwise);
  } catch {
    return otherwise;
  }
}

/** Invited to be a reviewer, and not here yet. */
function NotJoined({ routeId, invited }: { routeId: number; invited: Invited }) {
  const t = useTranslation('documents');
  const refused = useRoutingRefusal();
  const { date } = useDateDisplay();
  const [state, setState] = useState<'idle' | 'busy' | 'done'>('idle');
  const [problem, setProblem] = useState<string | null>(null);

  async function remind() {
    setState('busy');
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/ask/invitations/{id}/remind', { params: { path: { routeId, id: invited.id } } });
      setState(response.ok ? 'done' : 'idle');
      if (!response.ok) setProblem(refused(error, failed));
    } catch {
      setState('idle');
      setProblem(failed);
    }
  }

  const sent = date(invited.sent_at);
  const today = state === 'done' || !invited.can_remind;
  return (
    <li className={ROW}>
      <span className="grid gap-0.5">
        <bdi className="font-semibold break-words">{invited.address}</bdi>
        <span role="status" className="text-sm">
          {today
            ? t('easyReview.remind.done', 'Emailed today. You can choose this person once the invitation is accepted.')
            : [t('easyReview.invited', 'Hasn’t accepted the invitation yet.'), sent !== null && t('easyReview.invited.sent', 'Last emailed on {date}.', { date: sent })].filter(Boolean).join(' ')}
        </span>
      </span>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        {!today && <EasyButton icon="mail" label={t('easyReview.remind', 'Remind them')} loading={state === 'busy'} disabled={state === 'busy'} onClick={() => void remind()} />}
      </Buttons>
    </li>
  );
}

export interface AskedOf {
  who: string;
  /** The requests just made, to take them back. */
  ids: number[];
}

/** Who is asked, the email word for word, and what they can and can't see. */
export function AskCheck({ route, page, version, asking, onSent, onRefused }: Props & { onSent: (asked: AskedOf) => void; onRefused: () => void }) {
  const t = useTranslation('documents');
  const refused = useRoutingRefusal();
  const names = useNames();
  const { date } = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const changedSince = useChangedSince();
  const shown = useAskPage(route.id, asking.days, version);
  if (shown.data === null) return shown.error ? <EasyFailed onRetry={() => void shown.refetch()} /> : <EasyLoading />;

  const { days, due_at, emails } = shown.data;
  const free = shown.data.people.filter((one) => !one.asked && asking.people.includes(one.profile_id));
  const who = names(free, free.length);
  const emailed = free.filter((one) => one.emailed);
  const message = asking.message.trim();
  const due = date(due_at);

  async function send() {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const ids = free.map((one) => one.profile_id);
      const { data, response, error } = await api.POST('/api/v1/routes/{routeId}/opinions', {
        params: { path: { routeId: route.id } },
        // What it was read as: if its sender changed it since, that is shown first.
        body: { reviewers: ids, days, message: message === '' ? null : message, ...(route.state === undefined ? {} : { seen: route.state }) },
      });
      if (response.ok) {
        onSent({ who, ids: (data?.data.opinions ?? []).filter((one) => one.can_cancel && ids.includes(one.reviewer.profile_id)).map((one) => one.id) });
        return;
      }
      setProblem(changedSince(response.status, error) ?? refused(error, failed));
      onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={free.length === 0 ? t('easyReview.askcheck.nobody', 'Nobody is left to ask') : t('easyReview.askcheck.title', 'Ask {who}?', { who })}>
      {free.length === 0 && <EasyNote icon="users">{t('easyReview.askcheck.nobodyLine', 'The people you chose were asked already, or can’t be asked any more. Choose somebody else.')}</EasyNote>}
      {free.length > 3 && (
        <ul aria-label={t('where.confirm.who', 'Who gets it')} className="grid gap-1 rounded-card border border-border bg-card p-5 font-semibold sm:p-6">
          {free.map((one) => (
            <li key={one.profile_id}>
              <bdi>{one.name || t('record.person.former', 'A former member')}</bdi>
            </li>
          ))}
        </ul>
      )}
      {emails.map((email) => {
        const readers = emailed.filter((one) => one.language === email.language);
        return readers.length === 0 ? null : (
          <EmailCard key={email.language} to={names(readers, readers.length)} language={email.language} subject={email.subject} button={email.button}>
            <p className="break-words">{email.body}</p>
          </EmailCard>
        );
      })}
      {free.length > 0 && message !== '' && (
        <section className="grid gap-2">
          <h2 className="font-semibold">{t('easyReview.ask.yourWords', 'What you wrote to them')}</h2>
          <Quoted>{message}</Quoted>
          {emailed.length > 0 && <p className="text-sm">{t('easyReview.ask.yourWords.where', 'They read this on the page the email opens, not in the email.')}</p>}
        </section>
      )}
      {free.length > 0 && (
        <ul className="grid gap-3">
          {emailed.length < free.length && (
            <Fact icon="mail">{t('easyReview.check.noEmail', 'No email goes to {who}. It waits for them in Whity.', { who: names(free.filter((one) => !one.emailed), free.length - emailed.length) })}</Fact>
          )}
          {due !== null && <Fact icon="clock">{t('easyReview.askcheck.due', 'They have until {date}. They get one reminder before that, and one if it passes.', { date: due })}</Fact>}
          <Fact icon="form">{t('easyReview.askcheck.sees', 'They read the whole application with its files. Not your notes.')}</Fact>
          <Fact icon="user">{t('easyReview.askcheck.applicant', 'The applicant is told nothing.')}</Fact>
          <Fact icon="undo">{t('easyReview.askcheck.undo', 'You can take it back until they answer.')}</Fact>
        </ul>
      )}
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        {free.length > 0 && <EasyButton main icon="send" label={t('where.send', 'Send to {who}', { who })} loading={busy} disabled={busy} onClick={() => void send()} />}
        <EasyButton icon="chevron-left" label={t('easyReview.ask.others', 'Choose others')} href={page('ask')} />
      </Buttons>
    </EasyPage>
  );
}

/** After asking: it stays with whoever asked, who may still take it back. */
export function AskSent({ route, page, asked, onTakenBack }: Pick<Props, 'route' | 'page'> & { asked: AskedOf; onTakenBack: () => void }) {
  const t = useTranslation('documents');
  const refused = useRoutingRefusal();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  async function run() {
    setBusy(true);
    const failed = t('easyReview.ask.takeBackFailed', 'It could not be taken back. Try again.');
    let wrong: string | null = null;
    for (const id of asked.ids) wrong = (await cancelAsk(id, refused, failed)) ?? wrong;
    setBusy(false);
    if (wrong === null) onTakenBack();
    else setProblem(wrong);
  }

  return (
    <SentPage routeId={route.id} title={t('where.sentTo', 'Sent to {who}', { who: asked.who })} line={t('easyReview.askSent', 'The application stays with you. You are told when an opinion arrives.')}>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButton label={t('easyReview.askSent.on', 'Go on with this application')} href={page('choose')} />
      {asked.ids.length > 0 && <EasyButton icon="undo" label={t('where.takeBack', 'Take it back')} loading={busy} disabled={busy} onClick={() => void run()} />}
    </SentPage>
  );
}
