'use client';

/**
 * Around a template's questions on a proposal's pages (WHIT-1488, design
 * section 44 §12 P6): those sent to customers and not answered yet, above the
 * list of proposals, and what was answered, on the proposal it started.
 */

import { useState } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { QuoteLinkDialog } from '@/components/sales/quote-dialogs';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { proposalDocumentsApi, type Proposal, type ProposalSetup } from '@/lib/proposals/documents';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

type Open = { kind: 'link'; link: string; emailed: boolean | null } | { kind: 'withdraw'; setup: ProposalSetup } | null;

/** Shows nothing while there are none. */
export function SentQuestions({ canWrite }: { canWrite: boolean }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const dates = useDateDisplay();
  const setups = useFetch(() => proposalDocumentsApi.setups(), []);
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const rows = setups.data ?? [];

  const act = async (id: number, work: () => Promise<Open>) => {
    setBusy(id);
    setProblem(null);
    try {
      setOpen(await work());
      await setups.refetchSilent();
    } catch (e) {
      setOpen(null);
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  if (rows.length === 0) return null;
  return (
    <section className="space-y-3" data-testid="sent-questions">
      <h2 className="text-lg font-semibold">{t('proposals.sentQuestions', 'Questions waiting for customers')}</h2>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <ul className="divide-y divide-dashed divide-border rounded-lg border border-dashed border-input">
        {rows.map((setup) => (
          <li key={setup.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-2">
            <span className="min-w-0">
              <span className="flex flex-wrap items-center gap-2">
                <UserText className="font-medium">{setup.title !== '' ? setup.title : name(setup.template_names as Record<string, string>, '')}</UserText>
                {setup.status === 'expired' && <Badge variant="warning">{t('proposals.sentQuestions.expired', 'Link expired')}</Badge>}
              </span>
              <span className="block text-sm text-muted-foreground">
                <UserText>{setup.contact_name}</UserText>
                {' · '}
                {setup.status === 'expired'
                  ? t('proposals.sentQuestions.until', 'The link worked until {date}', { date: dates.date(setup.expires_at) ?? '' })
                  : t('proposals.sentQuestions.worksUntil', 'The link works until {date}', { date: dates.date(setup.expires_at) ?? '' })}
              </span>
            </span>
            {canWrite && (
              <span className="flex flex-wrap gap-2">
                <Button
                  variant="outline"
                  size="sm"
                  loading={busy === setup.id}
                  disabled={busy !== null}
                  data-testid={`setup-link-${setup.id}`}
                  onClick={() => void act(setup.id, async () => ({ kind: 'link', link: (await proposalDocumentsApi.newSetupLink(setup.id)).link, emailed: null }))}
                >
                  {t('sales.newLink', 'New link')}
                </Button>
                <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => setOpen({ kind: 'withdraw', setup })} data-testid={`setup-withdraw-${setup.id}`}>
                  {t('sales.withdraw', 'Withdraw')}
                </Button>
              </span>
            )}
          </li>
        ))}
      </ul>
      {open?.kind === 'link' && <QuoteLinkDialog link={open.link} emailed={open.emailed} onOpenChange={(isOpen) => !isOpen && setOpen(null)} />}
      {open?.kind === 'withdraw' && (
        <ConfirmAction
          open
          onOpenChange={(isOpen) => !isOpen && setOpen(null)}
          title={t('proposals.sentQuestions.withdraw', 'Withdraw these questions?')}
          description={t('proposals.sentQuestions.withdrawHint', 'The link stops working and {customer} can no longer answer. You can send the questions again.', { customer: open.setup.contact_name })}
          confirmLabel={t('sales.withdraw', 'Withdraw')}
          cancelLabel={t('action.cancel', 'Cancel')}
          onConfirm={() =>
            act(open.setup.id, async () => {
              await proposalDocumentsApi.withdrawSetup(open.setup.id);
              return null;
            })
          }
        />
      )}
    </section>
  );
}

/** What was asked and answered before this proposal, as it was worded then. */
export function SetupAnswers({ setup }: { setup: NonNullable<Proposal['setup']> }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const words = (text: unknown) => name((text ?? {}) as Record<string, string>, '');

  return (
    <section className="space-y-4 rounded-lg border border-border p-5" data-testid="setup-answers">
      <div>
        <h2 className="text-lg font-semibold">{t('proposals.answers.title', 'What was answered')}</h2>
        <p className="text-sm text-muted-foreground">
          {setup.answered_by === null
            ? t('proposals.answers.byTeam', 'By the team, when the proposal was started.')
            : t('proposals.answers.byCustomer', 'By {name}, from the link. The options below were picked from these answers: check them before you send.', { name: setup.answered_by })}
        </p>
      </div>
      <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
        {setup.questions.map((question) => (
          <div key={question.key}>
            <dt className="text-sm text-muted-foreground">
              <UserText>{words(question.text)}</UserText>
            </dt>
            <dd data-private="" className="font-medium">
              {question.answers.length === 0 ? (
                <span className="font-normal text-muted-foreground">{t('proposals.answers.none', 'No answer')}</span>
              ) : (
                question.answers.map((answer) => (
                  <div key={answer.key}>
                    <UserText>{words(answer.text)}</UserText>
                  </div>
                ))
              )}
            </dd>
          </div>
        ))}
        {setup.note !== '' && (
          <div className="sm:col-span-2">
            <dt className="text-sm text-muted-foreground">{t('proposals.answers.note', 'They also wrote')}</dt>
            <dd data-private="">
              <UserText className="whitespace-pre-line">{setup.note}</UserText>
            </dd>
          </div>
        )}
      </dl>
      {setup.skipped.length > 0 && (
        <Alert>
          <AlertDescription>{t('proposals.answers.skipped', 'These could not be added, so add them yourself if they are needed: {options}', { options: setup.skipped.join(', ') })}</AlertDescription>
        </Alert>
      )}
    </section>
  );
}
