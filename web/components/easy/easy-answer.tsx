'use client';

/**
 * Answering what waits (docs/design/53-easy-mode.md, job 1), at the Inbox's and
 * Approvals' own addresses: the list, then one request as one question.
 *
 * An agent's suggestion can be undone, so Yes happens at once and the next page
 * offers Undo; one this page can't show in full has no Yes here and is opened.
 * An answer on a document's route can't be taken back: the page says so before
 * the person answers, and No has a page of its own whose filled button is the
 * way back. A request that needs more than yes or no (a signature, a value to
 * fill in) opens on its ordinary page.
 */
import { useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { previewAgain, usePreviewFailedWords } from '@/components/agents/preview-failed';
import { changesInRow } from '@/components/agents/decide-in-row';
import { useDateWords } from '@/components/agents/date-words';
import { OtherLanguages } from '@/components/agents/other-languages';
import { proposalChanges } from '@/components/agents/proposal-changes';
import { SentInFull } from '@/components/agents/sent-in-full';
import type { AgentAction, AgentProposal } from '@/components/agents/proposals';
import { RouteNewsFor, useChangedSince } from '@/components/documents/route-where';
import { readDecided, routingHref, type DocumentRoute, type RouteVerdictName } from '@/components/documents/routing-wire';
import {
  EasyBack,
  EasyButton,
  EasyButtons,
  EasyCard,
  EasyChoices,
  EasyDone,
  EasyFacts,
  EasyFailed,
  EasyLink,
  EasyLoading,
  EasyNote,
  EasyPage,
  EasyProblem,
  EasyText,
  WHOLE_PAGE,
} from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useHomePath } from '@/lib/branding-context';
import { useCounted } from '@/lib/easy-words';
import { EASY_ANSWER_PATH, answersInOneStep, useEasyWaiting, type EasyWaiting } from '@/lib/easy-waiting';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { useProposalRefusal } from '@/components/agents/use-proposal-refusal';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

/** More than anybody answers in one sitting; the ordinary Inbox has the rest. */
const LIST_LIMIT = 50;
const NOTE_MAX = 500;

/** `key_facts` of a document: what matters in it, as it is printed. */
type KeyFacts = NonNullable<components['schemas']['Document']['key_facts']>;

/** What the answer did, kept while the list is read again without it. */
interface Answered {
  title: string;
  line?: string;
  undo?: AgentAction;
}

export function EasyAnswer() {
  const t = useTranslation('common');
  const params = useSearchParams();
  const pathname = usePathname() ?? EASY_ANSWER_PATH;
  const home = useHomePath();
  const key = params.get('answer');
  const waiting = useEasyWaiting(LIST_LIMIT);
  const counted = useCounted();
  const [answered, setAnswered] = useState<{ key: string | null; result: Answered } | null>(null);

  if (answered !== null && answered.key === key) return <Result result={answered.result} onUndone={(result) => setAnswered({ key, result })} />;
  if (waiting.loading) return <EasyLoading />;
  if (waiting.failed) return <EasyFailed onRetry={() => void waiting.refetch()} />;

  const chosen = key === null ? undefined : waiting.rows.find((row) => row.key === key);
  const done = (result: Answered) => {
    setAnswered({ key, result });
    window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    void waiting.refetch();
  };

  if (chosen?.proposal && answersInOneStep(chosen.proposal)) return <Suggestion row={chosen} proposal={chosen.proposal} onDone={done} onShown={() => void waiting.refetch()} />;
  if (chosen?.decision) return <Request row={chosen} decision={chosen.decision} onDone={done} />;

  if (key !== null && chosen === undefined) {
    return (
      <EasyPage key="gone" title={t('easy.answer.gone', 'This is not waiting for you any more.')}>
        <EasyButtons>
          <EasyButton main label={t('easy.toHome', 'Go to Home')} href={home} />
        </EasyButtons>
      </EasyPage>
    );
  }
  const whole = <EasyButton label={t('easy.answer.whole', 'See everything in the Inbox')} href={`${pathname}?${WHOLE_PAGE}`} />;
  if (waiting.rows.length === 0) {
    return (
      <EasyPage key="none" title={t('easy.next.nothing', 'Nothing is waiting for you.')}>
        <EasyButtons>
          <EasyButton main label={t('easy.toHome', 'Go to Home')} href={home} />
          {whole}
        </EasyButtons>
      </EasyPage>
    );
  }
  // All of them, as Home counts them: the one it shows and the "more" beside it.
  const n = Math.max(waiting.total, waiting.rows.length);
  const title = counted(n, {
    one: t('easy.answer.list.one', '1 thing is waiting for you'),
    two: t('easy.answer.list.two', '2 things are waiting for you'),
    few: t('easy.answer.list.few', '{n} things are waiting for you', { n }),
    other: t('easy.answer.list.other', '{n} things are waiting for you', { n }),
  });
  return (
    <EasyPage key="list" title={title} wide>
      <EasyChoices
        label={t('easy.answer.list', 'Waiting for you')}
        choices={waiting.rows.map((row) => ({
          key: row.key,
          icon: row.proposal || row.question ? ('robot' as const) : ('document' as const),
          title: row.title,
          line: [row.who, row.line].filter(Boolean).join(' · '),
          href: row.href,
        }))}
      />
      <EasyButtons>
        {whole}
        <EasyBack href={home} />
      </EasyButtons>
    </EasyPage>
  );
}

/** The page after an answer, with Undo while the server allows it. */
function Result({ result, onUndone }: { result: Answered; onUndone: (result: Answered) => void }) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const action = result.undo;
  const until = action ? dates.time(action.undoableUntil) : null;

  const undo = async () => {
    if (!action) return;
    setBusy(true);
    setProblem(null);
    try {
      const { response } = await api.POST('/api/v1/me/agent-actions/{id}/undo', { params: { path: { id: action.id } }, body: {} as never });
      if (response.ok) onUndone({ title: t('easy.answer.undone', 'It is undone.') });
      else setProblem(t('easy.answer.undoFailed', 'That could not be undone any more.'));
    } catch {
      setProblem(t('easy.notSaved', 'That was not saved. Try again.'));
    } finally {
      setBusy(false);
    }
  };

  const undoLine = until
    ? t('easy.answer.undoUntil', 'Changed your mind? You can undo it until {time}.', { time: until })
    : t('easy.answer.undoLine', 'Changed your mind? You can undo it.');
  return <EasyDone key={result.title} title={result.title} line={action ? undoLine : result.line} undo={action ? { onClick: () => void undo(), busy, problem } : undefined} />;
}

/** Which page of a request is open: the question, or No. In the address, so the browser's Back works. */
function useStep() {
  const params = useSearchParams();
  const pathname = usePathname() ?? EASY_ANSWER_PATH;
  const router = useRouter();
  const answer = `${pathname}?answer=${encodeURIComponent(params.get('answer') ?? '')}`;
  return { no: params.get('step') === 'no', toNo: () => router.push(`${answer}&step=no`), toQuestion: () => router.replace(answer) };
}

/** An agent's suggestion: Yes runs it at once and can be undone. */
function Suggestion({ row, proposal, onDone, onShown }: { row: EasyWaiting; proposal: AgentProposal; onDone: (result: Answered) => void; onShown: () => void }) {
  const t = useTranslation('common');
  const whyRefused = useProposalRefusal();
  const step = useStep();
  const words = usePreviewFailedWords();
  const language = useFormattingLocale();
  const dates = useDateWords();
  const [busy, setBusy] = useState<'approve' | 'decline' | 'preview' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const who = row.who ?? t('easy.agent', 'An agent');
  // The record it acts on is named above by its subject, not by its number.
  const { id, ...args } = (proposal.arguments ?? {}) as Record<string, unknown>;
  // Every one of them, whether it is answered here or on its own page (WHIT-2008).
  const changes = proposal.previewFailed ? [] : proposalChanges({ ...proposal, arguments: id !== undefined && !row.line ? { id, ...args } : args }, language, dates);
  // Yes is here only for what may be approved from a row of the Inbox: small, undoable and shown in full (WHIT-2039).
  const opens = !proposal.previewFailed && changesInRow(proposal) === null;

  const again = async () => {
    setBusy('preview');
    setProblem(null);
    if (await previewAgain(proposal)) onShown();
    else setProblem(words.stillFailed);
    setBusy(null);
  };

  const decide = async (verdict: 'approve' | 'decline') => {
    setBusy(verdict);
    setProblem(null);
    const failed = t('easy.notSaved', 'That was not saved. Try again.');
    try {
      const { data, error, response } = await api.POST(
        verdict === 'approve' ? '/api/v1/me/agent-proposals/{id}/approve' : '/api/v1/me/agent-proposals/{id}/decline',
        { params: { path: { id: proposal.id } }, body: {} as never },
      );
      if (!response.ok) {
        setProblem(whyRefused(error, failed));
        return;
      }
      const action = (data as { data?: { action?: AgentAction | null } } | undefined)?.data?.action;
      onDone(
        verdict === 'approve'
          ? { title: t('easy.answer.agentYes', 'Done: {what}', { what: row.title }), undo: action?.undoableUntil ? action : undefined }
          : { title: t('easy.answer.rejected', 'You said no.'), line: t('easy.answer.agentNoLine', 'Nothing was changed.') },
      );
    } catch {
      setProblem(failed);
    } finally {
      setBusy(null);
    }
  };

  if (step.no) {
    return (
      <EasyPage key="no" title={t('easy.answer.rejectAsk', 'Say no to “{title}”?', { title: row.title })}>
        <EasyNote>{t('easy.answer.agentNoHint', 'Nothing will be changed. You can’t take the no back, but the agent can ask you again.')}</EasyNote>
        {problem && <EasyProblem>{problem}</EasyProblem>}
        <EasyButtons>
          <EasyButton main label={t('easy.answer.backToRequest', 'Back to the request')} onClick={step.toQuestion} />
          <EasyButton label={t('easy.answer.sayNo', 'Say no')} onClick={() => void decide('decline')} loading={busy === 'decline'} />
        </EasyButtons>
      </EasyPage>
    );
  }
  return (
    <EasyPage
      key="ask"
      title={t('easy.answer.question', '{what}?', { what: row.title })}
      above={
        <>
          <Icon name="robot" size={24} className="text-link" />
          {t('easy.next.agentAsks', '{name} asks you first.', { name: who })}
        </>
      }
    >
      <EasyCard dashed>
        <EasyFacts
          facts={[
            { label: t('easy.answer.about', 'About'), value: row.line ? <bdi>{row.line}</bdi> : null },
            ...changes.map((change) => ({ label: change.label, value: (
                <>
                  <bdi>{change.after}</bdi>
                  <OtherLanguages others={change.others} />
                </>
              ),
            })),
          ]}
        />
        {!proposal.previewFailed && <SentInFull call={proposal} />}
        {!opens && <EasyLink href={`/admin/approvals?${WHOLE_PAGE}`} label={t('easy.answer.wholeRequest', 'See the whole request')} />}
      </EasyCard>
      {proposal.previewFailed && problem === null && <EasyNote>{words.failed}</EasyNote>}
      {opens && <EasyNote>{t('easy.answer.readWhole', 'Read the whole request before you say yes.')}</EasyNote>}
      {problem && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        {proposal.previewFailed ? (
          <EasyButton main label={words.tryAgain} onClick={() => void again()} loading={busy === 'preview'} />
        ) : opens ? (
          <EasyButton main label={t('easy.answer.openRequest', 'Open the request')} href={`/admin/approvals?${WHOLE_PAGE}`} />
        ) : (
          <EasyButton main label={t('easy.answer.yesDo', 'Yes, do it')} onClick={() => void decide('approve')} loading={busy === 'approve'} />
        )}
        <EasyButton label={t('easy.answer.noDont', 'No, don’t do it')} onClick={step.toNo} disabled={busy !== null} />
        <EasyBack href={EASY_ANSWER_PATH} />
      </EasyButtons>
    </EasyPage>
  );
}

/** A document that waits for a yes or a no on its route. */
function Request({ row, decision, onDone }: { row: EasyWaiting; decision: NonNullable<EasyWaiting['decision']>; onDone: (result: Answered) => void }) {
  const t = useTranslation('common');
  const whyRefused = useRoutingRefusal();
  const dates = useDateDisplay();
  const router = useRouter();
  const step = useStep();
  const ordinary = routingHref(decision);
  const [busy, setBusy] = useState<RouteVerdictName | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [note, setNote] = useState('');
  const changedSince = useChangedSince();

  const route = useFetch<DocumentRoute | null>(async () => {
    const { data, response } = await api.GET('/api/v1/documents/{id}/routes', { params: { path: { id: decision.document_id } } });
    if (!response.ok) throw new Error('route');
    return ((data as unknown as { data: DocumentRoute[] }).data ?? []).find((one) => one.id === decision.route_id) ?? null;
  }, [decision.document_id, decision.route_id]);
  // What the paper itself says matters: its amount and main fields. The server gives only what this person may read on it.
  const paper = useFetch<KeyFacts | null>(async () => {
    const { data, response } = await api.GET('/api/v1/documents/{id}', { params: { path: { id: decision.document_id } } });
    if (!response.ok) throw new Error('document');
    return (data as unknown as { data: { key_facts?: KeyFacts } }).data.key_facts ?? null;
  }, [decision.document_id]);
  const asked = route.data?.steps.find((one) => one.id === decision.step_id);
  const plain = asked !== undefined && asked.decision && (asked.inputs ?? []).length === 0 && (asked.kind === undefined || asked.kind === 'decide' || asked.kind === 'review');
  // Anything more than yes or no, or a step that couldn't be read, is answered on its ordinary page.
  const elsewhere = route.error !== null || (!route.loading && !plain);
  useEffect(() => {
    if (elsewhere) router.replace(ordinary);
  }, [elsewhere, ordinary, router]);
  // Never a question whose amount comes in after it.
  if (!plain || route.data === null || (paper.loading && paper.data === null)) return <EasyLoading />;

  const decide = async (verdict: RouteVerdictName) => {
    setBusy(verdict);
    setProblem(null);
    const failed = t('easy.notSaved', 'That was not saved. Try again.');
    try {
      const { data, error, response } = await api.POST('/api/v1/documents/{id}/routes/{routeId}/actions', {
        params: { path: { id: decision.document_id, routeId: decision.route_id } },
        body: { action: 'acknowledged', verdict, ...(route.data?.state === undefined ? {} : { seen: route.data.state }), ...(verdict === 'rejected' && note.trim() !== '' ? { note: note.trim() } : {}) } as never,
      });
      const changed = changedSince(response.status, error);
      if (changed !== null) {
        // The question shows what changed; a note already written stays.
        setProblem(changed);
        await route.refetchSilent();
        return;
      }
      if (!response.ok) {
        setProblem(whyRefused(error, failed));
        return;
      }
      // What the step came to, which is not always what this person answered.
      const settled = readDecided(data) !== null;
      onDone({
        title: verdict === 'approved' ? t('easy.answer.approved', 'You approved it.') : t('easy.answer.rejected', 'You said no.'),
        line: settled ? row.title : t('easy.answer.others', 'Other people still have to answer it.'),
      });
    } catch {
      setProblem(failed);
    } finally {
      setBusy(null);
    }
  };
  const final = <EasyNote>{t('easy.answer.final', 'You can’t change your answer afterwards.')}</EasyNote>;

  if (step.no) {
    return (
      <EasyPage key="no" title={t('easy.answer.rejectAsk', 'Say no to “{title}”?', { title: row.title })}>
        <RouteNewsFor route={route.data} />
        {final}
        <EasyText
          label={t('easy.answer.why', 'Why not?')}
          hint={t('easy.answer.whyHint', 'It is kept with your answer. You can leave this empty.')}
          value={note}
          onChange={setNote}
          maxLength={NOTE_MAX}
        />
        {problem && <EasyProblem>{problem}</EasyProblem>}
        <EasyButtons>
          <EasyButton main label={t('easy.answer.backToRequest', 'Back to the request')} onClick={step.toQuestion} />
          <EasyButton label={t('easy.answer.sayNo', 'Say no')} onClick={() => void decide('rejected')} loading={busy === 'rejected'} />
        </EasyButtons>
      </EasyPage>
    );
  }
  return (
    <EasyPage key="ask" title={t('easy.answer.approveAsk', 'Do you approve “{title}”?', { title: row.title })}>
      <EasyCard>
        <EasyFacts
          facts={[
            ...(paper.data?.amounts.length
              ? paper.data.amounts.map((amount) => ({ label: amount.label, value: <bdi className="text-lg">{amount.value}</bdi> }))
              : [
                  {
                    label: t('easy.answer.amount', 'Amount'),
                    value: paper.data
                      ? t('easy.answer.noAmount', 'No amount is given. Read the whole document to be sure.')
                      : t('easy.answer.amountFailed', 'It did not load. Read the whole document before you answer.'),
                  },
                ]),
            ...(paper.data?.facts ?? []).map((fact) => ({ label: fact.label, value: <bdi>{fact.value}</bdi> })),
            { label: t('easy.answer.askedBy', 'Asked by'), value: row.who },
            { label: t('easy.answer.what', 'What it is'), value: row.line },
            { label: t('easy.answer.asked', 'Asked'), value: dates.date(row.at) },
          ]}
        />
        <EasyLink href={`/admin/document-library/${decision.document_id}`} label={t('easy.answer.wholeDocument', 'See the whole document')} />
      </EasyCard>
      <RouteNewsFor route={route.data} />
      {final}
      {problem && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        <EasyButton main label={t('easy.answer.yesApprove', 'Yes, approve')} onClick={() => void decide('approved')} loading={busy === 'approved'} />
        <EasyButton label={t('easy.answer.noApprove', 'No, don’t approve')} onClick={step.toNo} disabled={busy !== null} />
        <EasyBack href={EASY_ANSWER_PATH} />
      </EasyButtons>
    </EasyPage>
  );
}
