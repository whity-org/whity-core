'use client';

/**
 * What happens with an application once it was read (WHIT-1859): the choice,
 * the summary, the page that shows exactly what is sent, and the page after.
 * Nothing is sent before the last button.
 */
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import type { components } from '@whity/api-client';
import { useTranslation } from '@whity/features/i18n';
import type { useRouteOpinions } from '@/components/documents/route-opinions';
import { useChangedSince, useTakeBack, withoutNamed, type RouteWhere } from '@/components/documents/route-where';
import type { ContentLanguage } from '@whity/ui/localized-text';
import { EasyButton, EasyButtons, EasyCard, EasyChoices, EasyFailed, EasyLink, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import type { GuidedRoute, GuidedView, TrailEvent } from './model';
import { EmailCard, Fact, Quoted, SentPage, Told, useNames } from './parts';
import { SettledSummary, unsentNotes, type Settled } from './settled';
import { missingInput, SentValues, StepValues, valuesBody, type StepInputs } from './step-values';

type PassOn = components['schemas']['GuidedReviewPassOnResponse']['data'];

/** The server's own limit for a note. */
const MAX_SUMMARY = 4000;

interface Shared {
  view: GuidedView;
  route: GuidedRoute;
  page: (to: string) => string;
  nameOf: (id: number | null | undefined) => string;
  /** The return that brought it here, with its question. */
  returned: TrailEvent | null;
  settled: Settled | null;
  content: ContentLanguage;
}

/** What the stage the reader holds asks for before it goes on. */
export function inputsHere(route: GuidedRoute): StepInputs {
  return route.steps.find((one) => one.id === route.my_item?.step_id)?.inputs ?? [];
}

function usePassOn(routeId: number, version: number) {
  return useFetch<PassOn>(async () => {
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/pass-on', { params: { path: { routeId } } });
    if (!response.ok || !data?.data) throw new Error('pass-on');
    return data.data;
  }, [routeId, version]);
}

function Question({ returned, nameOf }: Pick<Shared, 'returned' | 'nameOf'>) {
  const t = useTranslation('documents');
  if (!returned?.note) return null;
  return (
    <EasyNote icon="undo">
      <span className="font-semibold">{t('easyReview.returnedBy', 'Returned by {name}:', { name: nameOf(returned.actor_profile_id) })}</span>{' '}
      <span dir="auto" className="whitespace-pre-line">{returned.note}</span>
    </EasyNote>
  );
}

interface ChooseProps extends Shared {
  where: RouteWhere | null;
  opinions: ReturnType<typeof useRouteOpinions>['data'];
  version: number;
  /** Whether the applicant gets an email; null while it isn't known. */
  emailed: boolean | null;
  last: string;
}

export function Choose({ view, route, page, nameOf, returned, settled, content, where, opinions, version, emailed, last }: ChooseProps) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const names = useNames();
  const plan = usePassOn(route.id, version).data;
  const step = route.steps.find((one) => one.id === route.my_item?.step_id);
  const next = where?.next ?? null;
  const who = next === null || next.total === 0 ? (next?.stage ?? null) : names(next.people, next.total);
  const applicant = nameOf(view.subject.author_profile_id) || t('easyReview.theApplicant', 'the applicant');
  const waiting = opinions?.opinions.filter((one) => one.status === 'waiting') ?? [];
  const late = waiting.filter((one) => one.late);
  const unsent = unsentNotes(settled);
  // Nobody sends it back for somebody who is away.
  const canSendBack = route.my_item?.on_behalf_of == null && (route.can_send_back ?? view.subject.can_send_back) === true && step?.allow_send_back !== false;
  const hears = (name: string, byEmail: boolean) => (byEmail ? t('easyReview.chat.emailed', '{who} gets an email.', { who: name }) : t('easyReview.hears', '{who} is told.', { who: name }));

  return (
    <EasyPage wide title={t('easyReview.whatNow', 'What should happen now?')}>
      <Question returned={returned} nameOf={nameOf} />
      <SettledSummary settled={settled} content={content} undecided={page('opinions')} />
      {waiting.length > 0 && (
        <div className="grid">
          <EasyNote icon="clock">
            {t('easyReview.stillAsked', 'No answer yet from {names}. If you send the application on now, no answer is needed any more.', {
              names: names(waiting.map((one) => one.reviewer), waiting.length),
            })}
            {late.length > 0 && <> {t('easyReview.stillAsked.late', 'The day has passed for {names}.', { names: names(late.map((one) => one.reviewer), late.length) })}</>}
          </EasyNote>
          <EasyLink href={page('ask')} label={t('easyReview.stillAsked.takeBack', 'Take a request back')} />
        </div>
      )}
      <EasyChoices
        label={t('easyReview.whatNow', 'What should happen now?')}
        choices={[
          ...(canSendBack
            ? [{
                key: 'back',
                icon: 'undo' as const,
                title: t('easyReview.sendBack', 'Send it back to the applicant'),
                line: (
                  <Told
                    line={
                      unsent > 0
                        ? counted(unsent, {
                            one: t('easyReview.sendBack.with.one', 'With the note you chose. When it is fixed, it comes back to you.'),
                            two: t('easyReview.sendBack.with.two', 'With the 2 notes you chose. When it is fixed, it comes back to you.'),
                            few: t('easyReview.sendBack.with.few', 'With the {n} notes you chose. When it is fixed, it comes back to you.', { n: unsent }),
                            other: t('easyReview.sendBack.with.other', 'With the {n} notes you chose. When it is fixed, it comes back to you.', { n: unsent }),
                          })
                        : t('easyReview.sendBack.line', 'You write what to change. When it is fixed, it comes back to you.')
                    }
                  >
                    {hears(applicant, emailed === true)}
                  </Told>
                ),
                href: page('back'),
              }]
            : []),
          {
            key: 'on',
            icon: 'send' as const,
            title:
              who === null
                ? t('easyReview.sendOn', 'Send it on')
                : next?.asks === 'decide'
                  ? t('easyReview.sendToDecide', 'Send it to {who} for the decision', { who })
                  : t('easyReview.sendTo', 'Send it to {who}', { who }),
            line: (
              <span className="grid gap-1.5">
                <Told line={t('easyReview.sendOn.line', 'You add a short summary.')}>
                  {who === null ? t('easyReview.notApplicant', 'The applicant is not told yet') : hears(who, plan !== null && plan.people.length > 0 && plan.people.every((one) => one.emailed))}
                </Told>
                {unsent > 0 && (
                  <span className="justify-self-start rounded-control bg-warning-tint px-3 py-1 font-medium">
                    {counted(unsent, {
                      one: t('easyReview.unsent.one', '1 note for the applicant is not sent yet.'),
                      two: t('easyReview.unsent.two', '2 notes for the applicant are not sent yet.'),
                      few: t('easyReview.unsent.few', '{n} notes for the applicant are not sent yet.', { n: unsent }),
                      other: t('easyReview.unsent.other', '{n} notes for the applicant are not sent yet.', { n: unsent }),
                    })}
                  </span>
                )}
              </span>
            ),
            href: page('final'),
          },
          ...(opinions?.can_ask === true
            ? [{
                key: 'ask',
                icon: 'users' as const,
                title: opinions.opinions.length > 0 ? t('easyReview.ask.again', 'Ask another reviewer') : t('easyReview.ask', 'Ask a reviewer first'),
                line: <Told line={t('easyReview.ask.line', 'They read it and answer only you. It stays with you.')}>{t('easyReview.ask.told', 'The reviewer you choose is told.')}</Told>,
                href: page('ask'),
              }]
            : []),
        ]}
      />
      <p>{t('easyReview.nothingSent', 'Nothing is sent when you press one of these. You check it first.')}</p>
      <EasyButtons>
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={last} />
      </EasyButtons>
    </EasyPage>
  );
}

interface Writing {
  summary: string;
  values: Record<string, string>;
}

export function Final({ route, page, nameOf, returned, settled, content, where, summary, values, onSummary, onValue }: Shared & Writing & { where: RouteWhere | null; onSummary: (text: string) => void; onValue: (key: string, value: string) => void }) {
  const t = useTranslation('documents');
  const names = useNames();
  const router = useRouter();
  const [tried, setTried] = useState(false);
  const next = where?.next == null ? null : withoutNamed(where.next, values);
  const inputs = inputsHere(route);
  const missing = missingInput(inputs, values);
  const who = next === null || next.total === 0 ? null : names(next.people, next.total);
  return (
    <EasyPage
      wide
      title={
        who === null
          ? t('easyReview.final.titleNobody', 'Send it on')
          : next?.asks === 'decide'
            ? t('easyReview.sendToDecide', 'Send it to {who} for the decision', { who })
            : t('easyReview.sendTo', 'Send it to {who}', { who })
      }
    >
      <Question returned={returned} nameOf={nameOf} />
      <SettledSummary settled={settled} content={content} undecided={page('opinions')} />
      <EasyText label={t('easyReview.final.summary', 'Your summary')} hint={t('easyReview.final.line', 'Two or three sentences: what you checked, and what you suggest.')} value={summary} onChange={onSummary} maxLength={MAX_SUMMARY} rows={5} />
      {tried && summary.trim() === '' && <EasyProblem>{t('easyReview.final.empty', 'Write at least one sentence.')}</EasyProblem>}
      <StepValues inputs={inputs} values={values} missing={tried ? missing : null} onChange={onValue} />
      <EasyButtons>
        <EasyButton
          main
          label={t('easyReview.final.check', 'Check before sending')}
          onClick={() => (summary.trim() === '' || missing !== null ? setTried(true) : router.push(page('check')))}
        />
        <EasyButton icon="chevron-left" label={t('easyReview.toChoices', 'Back to the choices')} href={page('choose')} />
      </EasyButtons>
    </EasyPage>
  );
}

export interface Sent {
  who: string;
  decides: boolean;
}

/** Who gets it, the email word for word, and what they can and can't see. */
export function Check({ route, page, where, summary, values, version, onSent, onRefused }: Pick<Shared, 'route' | 'page'> & Writing & { where: RouteWhere | null; version: number; onSent: (sent: Sent) => void; onRefused: () => void }) {
  const t = useTranslation('documents');
  const names = useNames();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const changedSince = useChangedSince();
  const preview = usePassOn(route.id, version);
  const inputs = inputsHere(route);

  if (preview.data === null) return preview.error ? <EasyFailed onRetry={() => void preview.refetch()} /> : <EasyLoading />;
  const { decides, email } = preview.data;
  // Somebody just named here, such as the supervisor, is not asked at the next stage.
  const named = new Set((where?.next?.leaves_out ?? []).map((key) => values[key]).filter(Boolean));
  const people = preview.data.people.filter((one) => !named.has(String(one.profile_id)));
  const total = preview.data.total - (preview.data.people.length - people.length);
  const who = names(people, total);
  const blocked = preview.data.problem ?? (total === 0 ? t('where.nobodyNext', 'Nobody is at the next stage yet, so nobody would get it. Ask an administrator to add somebody first.') : null);
  const emailed = people.filter((one) => one.emailed);
  const text = summary.trim();

  async function send() {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', {
        params: { path: { routeId: route.id } },
        // What it was read as: if its sender changed it since, it is shown first.
        body: { action: 'forwarded', note: text, ...valuesBody(inputs, values), ...(route.state === undefined ? {} : { seen: route.state }) },
      });
      if (response.ok) {
        onSent({ who, decides });
        return;
      }
      // The server's own sentence says what is in the way.
      const said = (error as { error?: unknown } | null | undefined)?.error;
      setProblem(changedSince(response.status, error) ?? (typeof said === 'string' && said !== '' ? said : failed));
      onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={total === 0 ? t('easyReview.check.titleNobody', 'It can’t be sent yet') : t('easyReview.check.title', 'Send it to {who}?', { who })}>
      {blocked !== null && <EasyProblem>{blocked}</EasyProblem>}
      {people.length > 1 && (
        <ul aria-label={t('where.confirm.who', 'Who gets it')} className="grid gap-1 rounded-card border border-border bg-card p-5 font-semibold sm:p-6">
          {people.map((one) => (
            <li key={one.profile_id}>
              <bdi>{one.name || t('record.person.former', 'A former member')}</bdi>
            </li>
          ))}
          {total > people.length && <li>{t('where.confirm.more', 'and {count} more', { count: total - people.length })}</li>}
        </ul>
      )}
      {email !== null && emailed.length > 0 && (
        <EmailCard to={names(emailed, emailed.length + total - people.length)} language={email.language} subject={email.subject} button={email.button}>
          <p className="font-semibold">{email.heading}</p>
          <p className="break-words">
            {email.before}
            <strong className="font-semibold">
              <bdi>{email.title}</bdi>
            </strong>
            {email.after}
          </p>
          <Quoted>{text}</Quoted>
        </EmailCard>
      )}
      {(email === null || emailed.length === 0) && total > 0 && (
        <EasyCard>
          <h2 className="font-semibold">{t('easyReview.final.summary', 'Your summary')}</h2>
          <p dir="auto" className="break-words whitespace-pre-line">{text}</p>
        </EasyCard>
      )}
      <SentValues inputs={inputs} values={values} />
      <ul className="grid gap-3">
        {emailed.length < people.length && (
          <Fact icon="mail">{t('easyReview.check.noEmail', 'No email goes to {who}. It waits for them in Whity.', { who: names(people.filter((one) => !one.emailed), people.length - emailed.length) })}</Fact>
        )}
        <Fact icon="form">{t('easyReview.check.sees', 'They read the application, its files and your summary. Not the reviewers’ notes.')}</Fact>
        <Fact icon="user">{t('easyReview.check.applicant', 'The applicant is told nothing yet.')}</Fact>
        <Fact icon="undo">{t('where.canTakeBack', 'You can take it back until somebody there works on it.')}</Fact>
      </ul>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        {blocked === null && <EasyButton main icon="send" label={t('where.send', 'Send to {who}', { who })} loading={busy} disabled={busy} onClick={() => void send()} />}
        <EasyButton icon="chevron-left" label={t('easyReview.check.change', 'Change the summary')} href={page('final')} />
      </EasyButtons>
    </EasyPage>
  );
}

/** After it was sent: on to the next one, or take it back. */
export function SentOn({ route, sent, onTakenBack }: { route: GuidedRoute; sent: Sent; onTakenBack: (back: boolean) => void }) {
  const t = useTranslation('documents');
  const takeBack = useTakeBack();
  const [busy, setBusy] = useState(false);

  async function run() {
    setBusy(true);
    const back = await takeBack(route.id);
    setBusy(false);
    onTakenBack(back);
  }

  return (
    <SentPage routeId={route.id} title={t('where.sentTo', 'Sent to {who}', { who: sent.who })} line={t('easyReview.sent.line', 'Is something wrong? You can take it back until somebody there works on it.')}>
      <EasyButton icon="undo" label={t('where.takeBack', 'Take it back')} loading={busy} disabled={busy} onClick={() => void run()} />
    </SentPage>
  );
}

/** The first page for whoever got it with a summary. */
export function Summary({ written, page, nameOf, settled, content, next }: Pick<Shared, 'page' | 'nameOf' | 'settled' | 'content'> & { written: TrailEvent; next: { label: string; href: string } }) {
  const t = useTranslation('documents');
  const name = nameOf(written.actor_profile_id);
  return (
    <EasyPage wide title={t('easyReview.summary.title', '{name} sent you this application', { name })}>
      <EasyCard>
        <h2 className="font-semibold">{t('easyReview.summary.by', 'Summary by {name}', { name })}</h2>
        <p dir="auto" className="break-words whitespace-pre-line">{written.note}</p>
      </EasyCard>
      <SettledSummary decides settled={settled} content={content} />
      <EasyButtons>
        <EasyButton main label={next.label} href={next.href} />
        <EasyButton label={t('easyReview.summary.read', 'Read the application')} href={page('read.1')} />
      </EasyButtons>
    </EasyPage>
  );
}
