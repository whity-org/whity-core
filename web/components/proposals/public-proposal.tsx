'use client';

/**
 * What the two public proposal pages share (WHIT-1482, design section 44
 * §10.1): opening a link and saying in plain words when it opens nothing,
 * starting in the customer's language, and an option with its scope.
 */

import { useEffect, useRef, useState, type ReactNode } from 'react';
import { OutcomeIcon, type OutcomeTone } from '@/components/auth/public-outcome';
import { UserText } from '@/components/ui/user-text';
import { useAuth } from '@/lib/auth-context';
import type { components } from '@whity/api-client';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { Icon, type IconName } from '@whity/ui/icon';
import { localizedText } from '@whity/ui/localized-text';
import { useCurrentLanguage, useLanguageCode, useTranslation } from '@whity/features/i18n';

type Names = Parameters<typeof localizedText>[0];

/** Text kept in both languages, in the reader's. */
export function usePublicText(): (text: Names) => string {
  const language = useLanguageCode();
  return (text) => localizedText(text, language);
}

export type LinkState<T> = { kind: 'loading' | 'gone' | 'busy' | 'failed' } | { kind: 'ready'; data: T };

interface Answer {
  data?: unknown;
  response: Response;
}

/** Opens a link once, and again on `retry`. `load` answers the public API's own result. */
export function usePublicLink<T>(token: string, load: (token: string) => Promise<Answer>) {
  const [state, setState] = useState<LinkState<T>>({ kind: 'loading' });
  const [attempt, setAttempt] = useState(0);
  const loader = useRef(load);

  useEffect(() => {
    let live = true;
    const show = (next: LinkState<T>) => live && setState(next);
    if (!/^[a-f0-9]{64}$/.test(token)) {
      queueMicrotask(() => show({ kind: 'gone' }));
    } else {
      loader
        .current(token)
        .then(({ data, response }) => {
          if (response.status === 404) show({ kind: 'gone' });
          else if (response.status === 429) show({ kind: 'busy' });
          else if (!response.ok || !data) show({ kind: 'failed' });
          else show({ kind: 'ready', data: (data as { data: T }).data });
        })
        .catch(() => show({ kind: 'failed' }));
    }
    return () => {
      live = false;
    };
  }, [token, attempt]);

  return { state, replace: (data: T) => setState({ kind: 'ready', data }), retry: () => setAttempt((n) => n + 1) };
}

function remembersLanguage(): boolean {
  try {
    return window.localStorage.getItem('i18n_language') !== null;
  } catch {
    return true;
  }
}

/**
 * A customer who never chose a language here starts in the proposal's own.
 * Their choice in the switcher wins from then on, and a signed-in person's
 * language is never touched.
 */
export function useStartInLanguage(language: string | null) {
  // Read before the app remembers the language it fell back to.
  const [chosen] = useState(() => typeof window === 'undefined' || remembersLanguage());
  const { user, isLoading: loading } = useAuth();
  const { currentLanguage, isLoading, setLanguage } = useCurrentLanguage();
  const done = useRef(false);

  useEffect(() => {
    if (done.current || chosen || loading || isLoading || language === null) return;
    done.current = true;
    if (user === null && (language === 'ar' || language === 'en') && language !== currentLanguage) {
      // When it can't be set, the page reads on in the language it has.
      setLanguage(language).catch(() => undefined);
    }
  }, [chosen, user, loading, isLoading, language, currentLanguage, setLanguage]);
}

/** Every state but what the link opens, saying what to do next (SU.10). The words are a proposal's unless given. */
export function LinkOutcome({
  kind,
  onRetry,
  goneTitle,
  failedTitle,
  loadingLabel,
}: {
  kind: Exclude<LinkState<unknown>['kind'], 'ready'>;
  onRetry: () => void;
  goneTitle?: string;
  failedTitle?: string;
  loadingLabel?: string;
}) {
  const t = useTranslation('auth');
  switch (kind) {
    case 'loading':
      return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" aria-label={loadingLabel ?? t('proposal.loading', 'Opening the proposal…')} />;
    case 'gone':
      return (
        <Outcome
          icon="link"
          tone="muted"
          title={goneTitle ?? t('proposal.gone.title', 'This link doesn’t open a proposal')}
          body={t('quote.gone.body', 'It may have been replaced by a newer link. Ask the business that sent it for a new one.')}
        />
      );
    case 'busy':
      return <Outcome icon="clock" tone="warn" title={t('quote.busy.title', 'Too many tries from here')} body={t('quote.busy.body', 'Wait a minute, then open the link again.')} />;
    default:
      return (
        <Outcome
          icon="sync"
          tone="warn"
          title={failedTitle ?? t('proposal.failed.title', 'The proposal didn’t open')}
          body={t('quote.failed.body', 'Check your connection and try again.')}
          action={<Button onClick={onRetry}>{t('quote.failed.retry', 'Try again')}</Button>}
        />
      );
  }
}

export function Outcome({ icon, tone, title, body, action }: { icon: IconName; tone: OutcomeTone; title: string; body: string; action?: ReactNode }) {
  return (
    <Card>
      <CardContent className="space-y-4 py-8 text-center" data-testid="proposal-outcome">
        <OutcomeIcon name={icon} tone={tone} className="mx-auto" />
        <h1 className="text-xl font-semibold">{title}</h1>
        <p className="text-muted-foreground">{body}</p>
        {action}
      </CardContent>
    </Card>
  );
}

export function ProposalHeading({ business, number, title, children }: { business: string; number: string; title: string; children?: ReactNode }) {
  const t = useTranslation('auth');
  return (
    <header className="space-y-1 text-center">
      <p className="text-sm text-muted-foreground">
        <UserText>{business}</UserText>
        {' · '}
        {t('proposal.word', 'Proposal')}{' '}
        <bdi dir="ltr" className="font-mono">
          {number}
        </bdi>
      </p>
      <h1 className="text-2xl font-semibold">
        <UserText>{title}</UserText>
      </h1>
      {children}
    </header>
  );
}

type ScopeText = Pick<components['schemas']['PublicProposalScope']['phases'][number]['options'][number], 'includes' | 'excludes' | 'limits'>;

/** Includes, not included and accepted limits: what the customer agrees to. */
export function PublicScope({ option }: { option: ScopeText }) {
  const t = useTranslation('auth');
  const text = usePublicText();
  const parts = [
    { key: 'includes', label: t('proposal.includes', 'Includes'), body: text(option.includes) },
    { key: 'excludes', label: t('proposal.excludes', 'Not included'), body: text(option.excludes) },
    { key: 'limits', label: t('proposal.limits', 'Accepted limits'), body: text(option.limits) },
  ].filter((part) => part.body !== '');

  return (
    <dl className="space-y-3 text-sm">
      {parts.map((part) => (
        <div key={part.key}>
          <dt className="font-medium">{part.label}</dt>
          <dd>
            <UserText className="block whitespace-pre-line text-muted-foreground">{part.body}</UserText>
          </dd>
        </div>
      ))}
    </dl>
  );
}

/** The scope, opened by the customer when they want to read it. */
export function ScopeToggle({ option }: { option: ScopeText }) {
  const t = useTranslation('auth');
  const [open, setOpen] = useState(false);
  return (
    <Collapsible open={open} onOpenChange={setOpen}>
      <CollapsibleTrigger asChild>
        <Button variant="ghost" size="sm" className="-ms-3">
          <Icon name={open ? 'chevron-up' : 'chevron-down'} />
          {t('proposal.covers', 'What it covers')}
        </Button>
      </CollapsibleTrigger>
      <CollapsibleContent className="pt-2">
        <PublicScope option={option} />
      </CollapsibleContent>
    </Collapsible>
  );
}
