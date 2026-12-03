'use client';

/**
 * The PUBLIC page a customer answers a business's questions on, before their
 * proposal (WHIT-1488, design section 44 §12 P6).
 *
 * No sign-in, and it wears the workspace's logo and colour (SU.1, SU.10). It
 * shows no prices and orders nothing: the answers make a draft the business
 * checks and sends. It is answered once, and the link then says so.
 */

import { use, useState } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { GuidedQuestions, type GuidedAnswers } from '@/components/proposals/guided-questions';
import { LinkOutcome, Outcome, usePublicLink, useStartInLanguage } from '@/components/proposals/public-proposal';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { api } from '@/lib/api/client';
import type { WorkspaceBrand } from '@/lib/branding-context';
import type { components } from '@whity/api-client';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Card, CardContent } from '@whity/ui/card';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';

type Page = components['schemas']['PublicProposalQuestions'];

export default function ProposalQuestionsPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const t = useTranslation('auth');
  const { state, replace, retry } = usePublicLink<Page>(token, (tk) => api.GET('/api/v1/public/proposal-questions/{token}', { params: { path: { token: tk } } }));
  const page = state.kind === 'ready' ? state.data : null;
  useStartInLanguage(page?.language ?? null);
  const [changed, setChanged] = useState(false);

  return (
    <PublicShell brand={(page?.workspace.brand as WorkspaceBrand | null | undefined) ?? null} wide>
      {page === null ? (
        <LinkOutcome
          kind={state.kind === 'ready' ? 'loading' : state.kind}
          onRetry={retry}
          goneTitle={t('guided.gone', 'This link doesn’t open any questions')}
          failedTitle={t('guided.failed', 'The questions didn’t open')}
          loadingLabel={t('guided.loading', 'Opening the questions…')}
        />
      ) : page.status === 'answered' ? (
        <Outcome
          icon="check"
          tone="ok"
          title={t('guided.thanks', 'Thank you, your answers are in')}
          body={t('guided.thanksBody', '{business} will prepare your proposal from them and send it to you.', { business: page.workspace.name })}
        />
      ) : (
        <>
          <header className="space-y-1 text-center">
            <h1 className="text-2xl font-semibold">{page.title !== '' ? <UserText>{page.title}</UserText> : t('guided.title', 'What do you need?')}</h1>
            <p className="text-muted-foreground">{t('guided.intro', 'A few short questions, so your proposal fits what you need. Your answers don’t commit you to anything.')}</p>
          </header>
          {changed && (
            <Alert>
              <AlertDescription>{t('guided.changed', 'The questions changed while you were answering. Here they are as they are now.')}</AlertDescription>
            </Alert>
          )}
          <Answering
            key={page.version}
            page={page}
            token={token}
            onAnswered={replace}
            onChanged={() => {
              setChanged(true);
              retry();
            }}
          />
        </>
      )}
    </PublicShell>
  );
}

function Answering({ page, token, onAnswered, onChanged }: { page: Page; token: string; onAnswered: (page: Page) => void; onChanged: () => void }) {
  const t = useTranslation('auth');
  const [name, setName] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const send = async (answers: GuidedAnswers) => {
    if (name.trim() === '') {
      setProblem(t('guided.needName', 'Write your name.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/public/proposal-questions/{token}', {
        params: { path: { token } },
        body: { version: page.version, answers, name: name.trim(), note: note.trim() },
      });
      if (data) {
        onAnswered(data.data);
        return;
      }
      const code = (error as { details?: { code?: string } } | undefined)?.details?.code;
      if (response.status === 404 || code === 'answered' || code === 'questions_changed') {
        // Opening it again says which: closed, already answered, or the questions as they are now.
        setBusy(false);
        onChanged();
        return;
      }
      setProblem(response.status === 429 ? t('guided.busy', 'Too many tries from here. Wait a minute, then send them again.') : t('guided.notSent', 'Your answers weren’t sent. Try again.'));
    } catch {
      setProblem(t('guided.notSent', 'Your answers weren’t sent. Try again.'));
    }
    setBusy(false);
  };

  return (
    <Card>
      <CardContent>
        <GuidedQuestions
          questions={page.questions}
          doneLabel={t('guided.send', 'Send my answers')}
          busy={busy}
          problem={problem}
          onDone={(answers) => void send(answers)}
          last={{
            title: t('guided.who', 'Who is answering?'),
            body: (
              <div className="space-y-4">
                <Input id="guided-name" dir="auto" autoComplete="name" maxLength={200} label={t('guided.name', 'Your name')} value={name} onChange={(e) => setName(e.target.value)} />
                <div className="space-y-1.5">
                  <label htmlFor="guided-note" className="text-xs font-semibold">
                    {t('guided.note', 'Anything else we should know?')}
                  </label>
                  <Textarea id="guided-note" dir="auto" rows={3} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
                </div>
              </div>
            ),
          }}
        />
      </CardContent>
    </Card>
  );
}
