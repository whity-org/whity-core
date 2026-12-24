'use client';

/**
 * What happens with an application once it was read (WHIT-1859): the choice,
 * the summary, the page that shows exactly what is sent, and the page after.
 * Nothing is sent before the last button.
 */
import { useCallback, useState, type ReactNode } from 'react';
import { useRouter } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import type { components } from '@whity/api-client';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { useRouteOpinions } from '@/components/documents/route-opinions';
import { useTakeBack, type RouteWhere } from '@/components/documents/route-where';
import { EasyButton, EasyButtons, EasyCard, EasyChoices, EasyFailed, EasyLink, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH, reviewHref, useGuidedReviews } from '@/lib/guided-reviews';
import type { GuidedRoute, GuidedView, TrailEvent } from './model';

type PassOn = components['schemas']['GuidedReviewPassOnResponse']['data'];

/** The server's own limit for a note. */
const MAX_SUMMARY = 4000;

interface Shared {
  view: GuidedView;
  route: GuidedRoute;
  pathname: string;
  page: (to: string) => string;
  nameOf: (id: number | null | undefined) => string;
  /** The return that brought it here, with its question. */
  returned: TrailEvent | null;
}

function useNames() {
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

export function Choose({ view, route, pathname, page, nameOf, returned, where, opinions, last }: Shared & { where: RouteWhere | null; opinions: ReturnType<typeof useRouteOpinions>['data']; last: string }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const names = useNames();
  const step = route.steps.find((one) => one.id === route.my_item?.step_id);
  const next = where?.next ?? null;
  const who = next === null || next.total === 0 ? (next?.stage ?? null) : names(next.people, next.total);
  const applicant = nameOf(view.subject.author_profile_id);
  const waiting = opinions?.opinions.filter((one) => one.status === 'waiting') ?? [];
  const undecided = opinions?.undecided ?? 0;
  const canSendBack = (route.can_send_back ?? view.subject.can_send_back) === true && step?.allow_send_back !== false;
  const whole = `${pathname}?${WHOLE_PAGE}`;
  const told = (line: string, hears: string) => (
    <span className="grid gap-1.5">
      <span>{line}</span>
      <span className="flex items-start gap-2 font-medium">
        <Icon name="mail" size={20} className="mt-0.5" />
        <span className="min-w-0">{hears}</span>
      </span>
    </span>
  );

  return (
    <EasyPage wide title={t('easyReview.whatNow', 'What should happen now?')}>
      <Question returned={returned} nameOf={nameOf} />
      {undecided > 0 && (
        <div className="grid">
          <EasyNote icon="comment">
            {counted(undecided, {
              one: t('easyReview.undecided.one', '1 opinion still needs you.'),
              two: t('easyReview.undecided.two', '2 opinions still need you.'),
              few: t('easyReview.undecided.few', '{n} opinions still need you.', { n: undecided }),
              other: t('easyReview.undecided.other', '{n} opinions still need you.', { n: undecided }),
            })}
          </EasyNote>
          <EasyLink href={whole} label={t('easyReview.undecided.read', 'Read them')} />
        </div>
      )}
      {waiting.length > 0 && (
        <EasyNote icon="clock">
          {t('easyReview.stillAsked', 'No answer yet from {names}. If you send the application on now, no answer is needed any more.', {
            names: names(waiting.map((one) => one.reviewer), waiting.length),
          })}
        </EasyNote>
      )}
      <EasyChoices
        label={t('easyReview.whatNow', 'What should happen now?')}
        choices={[
          ...(opinions?.can_ask === true
            ? [{
                key: 'ask',
                icon: 'users' as const,
                title: opinions.opinions.length > 0 ? t('easyReview.ask.again', 'Ask somebody else for an opinion') : t('easyReview.ask', 'Ask reviewers for their opinion'),
                line: told(t('easyReview.ask.line', 'They read it and answer only you. It stays with you.'), t('easyReview.ask.told', 'Told: the reviewers you choose')),
                href: whole,
              }]
            : []),
          ...(canSendBack
            ? [{
                key: 'back',
                icon: 'undo' as const,
                title: t('easyReview.sendBack', 'Send it back to the applicant for changes'),
                line: told(t('easyReview.sendBack.line', 'You write what to change. It then comes back to you.'), t('easyReview.told', 'Told: {who}', { who: applicant || t('easyReview.theApplicant', 'the applicant') })),
                href: whole,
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
            line: told(
              t('easyReview.sendOn.line', 'With a short summary from you.'),
              who === null ? t('easyReview.notApplicant', 'The applicant is not told yet') : t('easyReview.toldNotApplicant', 'Told: {who}. Not the applicant yet', { who }),
            ),
            href: page('final'),
          },
        ]}
      />
      <p>{t('easyReview.nothingSent', 'Nothing is sent until you check it on the next pages.')}</p>
      <EasyButtons>
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={last} />
      </EasyButtons>
    </EasyPage>
  );
}

export function Final({ page, nameOf, returned, where, summary, onSummary }: Shared & { where: RouteWhere | null; summary: string; onSummary: (text: string) => void }) {
  const t = useTranslation('documents');
  const names = useNames();
  const router = useRouter();
  const [empty, setEmpty] = useState(false);
  const next = where?.next ?? null;
  return (
    <EasyPage
      wide
      title={
        next === null || next.total === 0
          ? t('easyReview.final.titleNobody', 'What should they know?')
          : next.total === 1
            ? t('easyReview.final.title', 'What should {who} know?', { who: names(next.people, 1) })
            : t('easyReview.final.titleNobody', 'What should they know?')
      }
    >
      <p>{t('easyReview.final.line', 'Two or three sentences: what you checked, and what you suggest.')}</p>
      <Question returned={returned} nameOf={nameOf} />
      <EasyText label={t('easyReview.final.summary', 'Your summary')} value={summary} onChange={onSummary} maxLength={MAX_SUMMARY} rows={6} />
      {empty && summary.trim() === '' && <EasyProblem>{t('easyReview.final.empty', 'Write at least one sentence.')}</EasyProblem>}
      <EasyButtons>
        <EasyButton
          main
          label={t('easyReview.final.check', 'Check before sending')}
          onClick={() => (summary.trim() === '' ? setEmpty(true) : router.push(page('check')))}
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
export function Check({ route, page, summary, version, onSent, onRefused }: Pick<Shared, 'route' | 'page'> & { summary: string; version: number; onSent: (sent: Sent) => void; onRefused: () => void }) {
  const t = useTranslation('documents');
  const names = useNames();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const preview = useFetch<PassOn>(async () => {
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/pass-on', { params: { path: { routeId: route.id } } });
    if (!response.ok || !data?.data) throw new Error('pass-on');
    return data.data;
  }, [route.id, version]);

  if (preview.data === null) return preview.error ? <EasyFailed onRetry={() => void preview.refetch()} /> : <EasyLoading />;
  const { people, total, decides, email } = preview.data;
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
        body: { action: 'forwarded', note: text },
      });
      if (response.ok) {
        onSent({ who, decides });
        return;
      }
      // The server's own sentence says what is in the way.
      const said = (error as { error?: unknown } | null | undefined)?.error;
      setProblem(typeof said === 'string' && said !== '' ? said : failed);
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
        <section className="grid gap-2">
          <h2 className="font-semibold">{t('easyReview.check.email', 'The email to {who}', { who: names(emailed, emailed.length + total - people.length) })}</h2>
          <EasyCard>
            <div lang={email.language} dir={email.language === 'ar' ? 'rtl' : 'ltr'} data-slot="review-email" className="grid gap-4">
              <p className="border-b border-border pb-3 text-sm break-words">
                <bdi>{email.subject}</bdi>
              </p>
              <p className="font-semibold">{email.heading}</p>
              <p className="break-words">
                {email.before}
                <strong className="font-semibold">
                  <bdi>{email.title}</bdi>
                </strong>
                {email.after}
              </p>
              <blockquote dir="auto" className="border-s-4 border-input ps-4 break-words whitespace-pre-line">{text}</blockquote>
              <p className="justify-self-start rounded-control border border-input px-4 py-2 font-medium">{email.button}</p>
            </div>
          </EasyCard>
        </section>
      )}
      {(email === null || emailed.length === 0) && total > 0 && (
        <EasyCard>
          <h2 className="font-semibold">{t('easyReview.final.summary', 'Your summary')}</h2>
          <p dir="auto" className="break-words whitespace-pre-line">{text}</p>
        </EasyCard>
      )}
      <ul className="grid gap-3">
        {emailed.length < people.length && (
          <Fact icon="mail">{t('easyReview.check.noEmail', 'No email goes to {who}. It waits for them in Whity.', { who: names(people.filter((one) => !one.emailed), people.length - emailed.length) })}</Fact>
        )}
        <Fact icon="form">{t('easyReview.check.sees', 'They read the application, its files and your summary. Not the reviewers’ opinions.')}</Fact>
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

function Fact({ icon, children }: { icon: 'mail' | 'form' | 'user' | 'undo'; children: ReactNode }) {
  return (
    <li className="flex items-start gap-3.5">
      <Icon name={icon} size={24} className="mt-0.5" />
      <span className="min-w-0">{children}</span>
    </li>
  );
}

/** After it was sent: on to the next one, or take it back. */
export function SentOn({ route, sent, onTakenBack }: { route: GuidedRoute; sent: Sent; onTakenBack: (back: boolean) => void }) {
  const t = useTranslation('documents');
  const takeBack = useTakeBack();
  const [busy, setBusy] = useState(false);
  const next = useGuidedReviews().data?.find((one) => one.route_id !== route.id);

  async function run() {
    setBusy(true);
    const back = await takeBack(route.id);
    setBusy(false);
    onTakenBack(back);
  }

  return (
    <EasyPage
      wide
      title={t('where.sentTo', 'Sent to {who}', { who: sent.who })}
      above={
        <span aria-hidden="true" className="mb-2 grid size-16 place-items-center rounded-full bg-success-tint text-success-text">
          <Icon name="check" size={32} />
        </span>
      }
    >
      <p>{t('easyReview.sent.line', 'Is something wrong? You can take it back until somebody there works on it.')}</p>
      <EasyButtons>
        {next ? <EasyButton main label={t('easyReview.sent.next', 'Next application')} href={reviewHref(next)} /> : <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />}
        <EasyButton icon="undo" label={t('where.takeBack', 'Take it back')} loading={busy} disabled={busy} onClick={() => void run()} />
      </EasyButtons>
    </EasyPage>
  );
}

/** The first page for whoever got it with a summary. */
export function Summary({ written, page, nameOf, next }: Pick<Shared, 'page' | 'nameOf'> & { written: TrailEvent; next: { label: string; href: string } }) {
  const t = useTranslation('documents');
  const { dateTime } = useDateDisplay();
  const name = nameOf(written.actor_profile_id);
  return (
    <EasyPage wide title={t('easyReview.summary.title', '{name} sent you this application', { name })}>
      <EasyCard>
        <h2 className="font-semibold">{t('easyReview.summary.by', 'Summary by {name}', { name })}</h2>
        <p dir="auto" className="break-words whitespace-pre-line">{written.note}</p>
        {written.action === 'changed' && <p className="text-sm">{t('where.changedAt', 'Changed at {when}', { when: dateTime(written.occurred_at) ?? '' })}</p>}
      </EasyCard>
      <EasyButtons>
        <EasyButton main label={t('easyReview.summary.read', 'Read the application')} href={page('read.1')} />
        <EasyButton label={next.label} href={next.href} />
      </EasyButtons>
    </EasyPage>
  );
}
