'use client';

/**
 * The final decision (WHIT-1866), for whoever decides: approve, return it to
 * the person who passed it on, or refuse with a reason. Each is checked on a
 * page of its own first, with the exact email where one goes out.
 */
import { useState, type ReactNode } from 'react';
import { useRouter } from 'next/navigation';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyChoices, EasyFailed, EasyLoading, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import type { ContentLanguage } from '@whity/ui/localized-text';
import { CertificatePreview } from './papers';
import type { GuidedRoute } from './model';
import { Buttons, EmailCard, Fact, Quoted, Told } from './parts';
import { inputsHere } from './passing-on';
import { SettledSummary, type Settled } from './settled';
import { missingInput, StepValues, valuesBody } from './step-values';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Decision = components['schemas']['GuidedReviewDecisionResponse']['data'];
type Email = components['schemas']['GuidedDecisionEmail'];

/** The server's own limit for a note. */
const MAX_NOTE = 4000;

/** What each choice sends, read again whenever the route changed. */
export function useDecision(routeId: number, version: number, wanted: boolean) {
  return useFetch<Decision | null>(async () => {
    if (!wanted) return null;
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/decide', { params: { path: { routeId } } });
    if (!response.ok || !data?.data) throw new Error('decide');
    return data.data;
  }, [routeId, version, wanted]);
}

export type DecisionPage = 'decide' | 'approve' | 'return' | 'refuse' | 'refusecheck';
export const isDecisionPage = (at: string): at is DecisionPage => ['decide', 'approve', 'return', 'refuse', 'refusecheck'].includes(at);

export type Decided = 'approved' | 'rejected' | 'returned';

interface Props {
  at: DecisionPage;
  route: GuidedRoute;
  page: (to: string) => string;
  decision: ReturnType<typeof useDecision>;
  title: string;
  applicant: string;
  /** Kept over the pages that ask for it and show it. */
  question: string;
  reason: string;
  onQuestion: (text: string) => void;
  onReason: (text: string) => void;
  settled: Settled | null;
  content: ContentLanguage;
  /** The application, to read it again. */
  last: string;
  onDecided: (what: Decided, coordinator: string | null) => void;
  /** With why, when that is known: the page may be gone once the route is read again. */
  onRefused: (why: string | null) => void;
}

export function Deciding({ at, route, page, decision, title, applicant, question, reason, onQuestion, onReason, settled, content, last, onDecided, onRefused }: Props) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const router = useRouter();
  const changedSince = useChangedSince();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [tried, setTried] = useState(false);
  const [values, setValues] = useState<Record<string, string>>({});
  const inputs = inputsHere(route);
  const missing = missingInput(inputs, values);
  if (decision.data === null) return decision.error ? <EasyFailed onRetry={() => void decision.refetch()} /> : <EasyLoading />;
  const { certificate, passed_on_by: coordinator, return_to: returnTo, emailed, approved, refused, preview } = decision.data;
  const both = coordinator === null || coordinator === applicant
    ? t('easyReview.told', 'Told: {who}', { who: applicant })
    : t('easyReview.decide.toldBoth', 'Told: {who} and {other}', { who: applicant, other: coordinator });
  const choices = <EasyButton icon="chevron-left" label={t('easyReview.toChoices', 'Back to the choices')} href={page('decide')} />;

  async function act(what: Decided, note: string) {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.decide.failed', 'It was not saved. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', {
        params: { path: { routeId: route.id } },
        // What it was read as: if somebody changed it since, that is shown first.
        body: {
          ...(what === 'returned' ? { action: 'returned' as const } : { action: 'acknowledged' as const, verdict: what }),
          ...(note === '' ? {} : { note }),
          ...(what === 'approved' ? valuesBody(inputs, values) : {}),
          ...(route.state === undefined ? {} : { seen: route.state }),
        },
      });
      if (response.ok) {
        onDecided(what, what === 'returned' ? returnTo : coordinator);
        return;
      }
      const why = changedSince(response.status, error);
      setProblem(why ?? whyRefused(error, failed));
      onRefused(why);
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  const wrong = problem === null ? null : <EasyProblem>{problem}</EasyProblem>;
  const noEmail = !emailed && <Fact icon="mail">{t('easyReview.backcheck.noEmail', 'No email goes to {who}. They find it when they open Whity.', { who: applicant })}</Fact>;

  if (at === 'approve') {
    return (
      <EasyPage wide title={t('easyReview.approve.title', 'Approve this application?')}>
        <StepValues inputs={inputs} values={values} missing={tried ? missing : null} onChange={(key, value) => setValues((now) => ({ ...now, [key]: value }))} />
        {preview && <CertificatePreview key={JSON.stringify(values)} routeId={route.id} values={valuesBody(inputs, values).values ?? {}} />}
        {!certificate && emailed && approved !== null && <DecisionEmail to={applicant} email={approved} />}
        <ul className="grid gap-3 rounded-card border border-border bg-card px-5 py-4">
          {certificate ? (
            <>
              <Fact icon="print">{t('easyReview.approve.sign', 'Next, you print the certificate and sign it by hand.')}</Fact>
              <Fact icon="mail">{t('easyReview.approve.told', 'The applicant is told when you say the certificate is ready.')}</Fact>
            </>
          ) : (
            noEmail
          )}
          <Fact icon="alert">{t('easyReview.approve.once', 'An approval can’t be taken back.')}</Fact>
        </ul>
        {wrong}
        <Buttons>
          <EasyButton main icon="check" label={t('easyReview.approve.yes', 'Yes, approve')} loading={busy} disabled={busy} onClick={() => (missing !== null ? setTried(true) : void act('approved', ''))} />
          {choices}
        </Buttons>
      </EasyPage>
    );
  }

  if (at === 'return' && returnTo !== null) {
    const empty = question.trim() === '';
    return (
      <EasyPage wide title={t('easyReview.return.title', 'What do you need from {who}?', { who: returnTo })}>
        <EasyText label={t('easyReview.return.question', 'Your question or request')} hint={t('easyReview.return.reads', 'The applicant doesn’t see it.')} value={question} onChange={onQuestion} maxLength={MAX_NOTE} />
        {tried && empty && <EasyProblem>{t('easyReview.return.missing', 'Write what you need first.')}</EasyProblem>}
        {wrong}
        <Buttons>
          <EasyButton
            main
            icon="undo"
            label={t('easyReview.return.send', 'Return to {who}', { who: returnTo })}
            loading={busy}
            disabled={busy}
            onClick={() => (empty ? setTried(true) : void act('returned', question.trim()))}
          />
          {choices}
        </Buttons>
      </EasyPage>
    );
  }

  if (at === 'refuse' || (at === 'refusecheck' && reason.trim() === '')) {
    return (
      <EasyPage wide title={t('easyReview.refuse.title', 'Why do you refuse it?')}>
        <EasyText label={t('easyReview.refuse.reason', 'The reason')} hint={t('easyReview.refuse.reads', 'The applicant reads these words.')} value={reason} onChange={onReason} maxLength={MAX_NOTE} />
        {tried && reason.trim() === '' && <EasyProblem>{t('easyReview.refuse.missing', 'Give a reason first.')}</EasyProblem>}
        <Buttons>
          <EasyButton main label={t('easyReview.refuse.check', 'Check before refusing')} onClick={() => (reason.trim() === '' ? setTried(true) : router.push(page('refusecheck')))} />
          {choices}
        </Buttons>
      </EasyPage>
    );
  }

  if (at === 'refusecheck') {
    return (
      <EasyPage wide title={t('easyReview.refusecheck.title', 'Refuse “{title}” for good?', { title })}>
        {emailed && refused !== null ? <DecisionEmail to={applicant} email={refused} quote={reason.trim()} /> : <Quoted>{reason.trim()}</Quoted>}
        <ul className="grid gap-3">
          {noEmail}
          <Fact icon="alert">{t('easyReview.refusecheck.once', 'This ends the application. It can’t be undone.')}</Fact>
        </ul>
        {wrong}
        <Buttons>
          <EasyButton main label={t('easyReview.refusecheck.no', 'Don’t refuse, go back')} href={page('decide')} />
          <EasyButton label={t('easyReview.refusecheck.yes', 'Refuse for good')} loading={busy} disabled={busy} onClick={() => void act('rejected', reason.trim())} />
          <EasyButton icon="chevron-left" label={t('easyReview.refusecheck.change', 'Change the reason')} href={page('refuse')} />
        </Buttons>
      </EasyPage>
    );
  }

  const told = (line: string, hears: string): ReactNode => <Told line={line}>{hears}</Told>;
  return (
    <EasyPage wide title={t('easyReview.decide.title', 'What is your decision?')}>
      <SettledSummary decides short settled={settled} content={content} />
      <EasyChoices
        label={t('easyReview.decide.title', 'What is your decision?')}
        choices={[
          {
            key: 'approve',
            icon: 'check',
            title: t('easyReview.decide.approve', 'Approve'),
            line: told(
              certificate ? t('easyReview.decide.approve.sign', 'Then you print the certificate and sign it by hand.') : t('easyReview.decide.approve.line', 'The application is then finished.'),
              certificate ? t('easyReview.decide.approve.told', 'The applicant is told only when the certificate is ready') : both,
            ),
            href: page('approve'),
          },
          ...(returnTo === null
            ? []
            : [{
                key: 'return',
                icon: 'undo' as const,
                title: t('easyReview.decide.return', 'Return it to {who}', { who: returnTo }),
                line: told(t('easyReview.decide.return.line', 'With a question, or something to put right first.'), t('easyReview.toldNotApplicant', 'Told: {who}. Not the applicant yet', { who: returnTo })),
                href: page('return'),
              }]),
          {
            key: 'refuse',
            icon: 'close',
            title: t('easyReview.decide.refuse', 'Refuse'),
            line: told(t('easyReview.decide.refuse.line', 'You give a reason. It ends the application for good.'), both),
            href: page('refuse'),
          },
        ]}
      />
      <p>{t('easyReview.decide.nothingSent', 'Nothing is sent until you check it on the next pages.')}</p>
      <Buttons>
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={last} />
      </Buttons>
    </EasyPage>
  );
}

/** The email word for word: what was decided, why, and its few facts. */
function DecisionEmail({ to, email, quote }: { to: string; email: Email; quote?: string }) {
  return (
    <EmailCard to={to} language={email.language} subject={email.subject} button={email.button} footnote={email.footnote}>
      <p className="font-semibold">{email.heading}</p>
      {email.lines.slice(0, 1).map((line) => <p key={line} className="break-words">{line}</p>)}
      {quote && <Quoted>{quote}</Quoted>}
      {email.lines.slice(1).map((line, n) => <p key={n} className="break-words whitespace-pre-line">{line}</p>)}
      <dl className="grid gap-2">
        {email.rows.map((row) => (
          <div key={row.label} className="flex flex-wrap justify-between gap-x-6">
            <dt className="text-sm">{row.label}</dt>
            <dd dir="auto" className="min-w-0 font-medium break-words">{row.value}</dd>
          </div>
        ))}
      </dl>
    </EmailCard>
  );
}
