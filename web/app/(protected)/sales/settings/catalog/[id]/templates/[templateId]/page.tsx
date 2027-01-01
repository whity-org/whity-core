'use client';

/**
 * /sales/settings/catalog/[id]/templates/[templateId] (WHIT-1488, design
 * section 44 §12 P6): the questions a template asks before a proposal, in
 * their order, each with its answers and what they add or take out. The team
 * answers them when starting a proposal, or sends them to the customer.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { QuestionDialog, useOptionName, type TemplateQuestion } from '@/components/proposals/question-dialog';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PROPOSALS_CATALOG, PROPOSALS_READ, proposalsApi, type ProposalCatalog, type ProposalTemplate } from '@/lib/proposals/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

const MAX_QUESTIONS = 20;

type Open = { index: number | null } | null;

export default function TemplateQuestionsPage({ params }: { params: Promise<{ id: string; templateId: string }> }) {
  const { id, templateId } = use(params);
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const catalog = useFetch(() => proposalsApi.catalog(Number(id)), [id]);
  const template = (catalog.data?.templates ?? []).find((x) => x.id === Number(templateId));
  const area = t('proposals.catalogArea', 'the proposal catalog');

  if (!loading && !has(PROPOSALS_READ)) return <NoAccess area={area} permission={PROPOSALS_READ} />;
  if (catalog.error || (catalog.data !== null && !template)) {
    return <LoadProblem forbidden={catalog.forbidden} message={t('proposals.error.template', 'The template could not be loaded.')} onRetry={catalog.refetch} area={area} />;
  }
  if (catalog.data === null || !template) return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  return <Questions key={template.id} catalog={catalog.data} template={template} canWrite={has(PROPOSALS_CATALOG)} />;
}

function Questions({ catalog, template, canWrite }: { catalog: ProposalCatalog; template: ProposalTemplate; canWrite: boolean }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const optionName = useOptionName(catalog);
  const [questions, setQuestions] = useState(template.questions);
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const words = (text: unknown) => name((text ?? {}) as Record<string, string>, '');

  const store = async (next: TemplateQuestion[]) => setQuestions((await proposalsApi.updateTemplate(template.id, { questions: next })).questions);
  const move = async (from: number, to: number) => {
    const next = [...questions];
    next.splice(to, 0, ...next.splice(from, 1));
    setBusy(true);
    setProblem(null);
    try {
      await store(next);
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(false);
    }
  };
  const effects = (answer: TemplateQuestion['answers'][number]) =>
    [
      (answer.add ?? []).length > 0 ? t('proposals.question.addsList', 'Adds {options}', { options: (answer.add ?? []).map(optionName).join(', ') }) : null,
      (answer.remove ?? []).length > 0 ? t('proposals.question.removesList', 'Takes out {options}', { options: (answer.remove ?? []).map(optionName).join(', ') }) : null,
    ]
      .filter((x) => x !== null)
      .join(' · ') || t('proposals.question.noEffect', 'Changes nothing');

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('proposals.catalogs', 'Proposal catalog'), href: '/sales/settings/catalog' },
              { label: name(catalog.names as Record<string, string>, catalog.name), href: `/sales/settings/catalog/${catalog.id}` },
              { label: name(template.names as Record<string, string>, template.name) },
            ]}
          />
        }
        title={t('proposals.questions.title', 'Questions: {template}', { template: name(template.names as Record<string, string>, template.name) })}
        description={t('proposals.questions.hint', 'Asked before a proposal starts from this template. Answer them yourself, or send them to the customer. A later answer wins over an earlier one.')}
        action={
          canWrite &&
          questions.length < MAX_QUESTIONS && (
            <Button onClick={() => setOpen({ index: null })} data-testid="question-new">
              <Icon name="plus" />
              {t('proposals.question.new', 'New question')}
            </Button>
          )
        }
      />
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {questions.length === 0 ? (
        <div className="rounded-lg border border-border p-8 text-center">
          <p className="font-medium">{t('proposals.questions.empty', 'This template asks nothing yet')}</p>
          <p className="mt-1 text-sm text-muted-foreground">{t('proposals.questions.emptyHint', 'Ask in the customer’s words, such as “How do customers get their order?”, and choose what each answer adds.')}</p>
        </div>
      ) : (
        <ol className="space-y-4">
          {questions.map((question, index) => (
            <li key={question.key} className="space-y-3 rounded-lg border border-border p-4" data-testid={`question-${index}`}>
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                  <h2 className="font-semibold">
                    {index + 1}. <UserText>{words(question.text)}</UserText>
                  </h2>
                  <p className="text-sm text-muted-foreground">
                    {[
                      question.kind === 'several' ? t('proposals.question.several', 'Several answers') : t('proposals.question.one', 'One answer'),
                      question.required ? t('proposals.question.required', 'It needs an answer') : t('proposals.question.optional', 'It can be left out'),
                    ].join(' · ')}
                  </p>
                </div>
                {canWrite && (
                  <div className="flex flex-wrap gap-2">
                    <Button variant="outline" size="icon-sm" disabled={busy || index === 0} aria-label={t('proposals.question.up', 'Move up: {question}', { question: words(question.text) })} onClick={() => void move(index, index - 1)}>
                      <Icon name="chevron-up" />
                    </Button>
                    <Button
                      variant="outline"
                      size="icon-sm"
                      disabled={busy || index === questions.length - 1}
                      aria-label={t('proposals.question.down', 'Move down: {question}', { question: words(question.text) })}
                      onClick={() => void move(index, index + 1)}
                    >
                      <Icon name="chevron-down" />
                    </Button>
                    <Button variant="outline" size="sm" onClick={() => setOpen({ index })}>
                      {t('proposals.change', 'Change')}
                    </Button>
                  </div>
                )}
              </div>
              <ul className="divide-y divide-border rounded-md border border-border">
                {question.answers.map((answer) => (
                  <li key={answer.key} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 px-4 py-2">
                    <UserText className="font-medium">{words(answer.text)}</UserText>
                    <span className="text-sm text-muted-foreground">{effects(answer)}</span>
                  </li>
                ))}
              </ul>
            </li>
          ))}
        </ol>
      )}
      {open && (
        <QuestionDialog
          catalog={catalog}
          question={open.index === null ? undefined : questions[open.index]}
          onClose={() => setOpen(null)}
          onSave={async (saved) => {
            await store(open.index === null ? [...questions, saved] : questions.map((q, i) => (i === open.index ? saved : q)));
            setOpen(null);
          }}
          onRemove={
            open.index === null
              ? undefined
              : async () => {
                  await store(questions.filter((_, i) => i !== open.index));
                  setOpen(null);
                }
          }
        />
      )}
    </div>
  );
}
