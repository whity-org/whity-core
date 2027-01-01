'use client';

/**
 * The facts of a problem report in plain words (WHIT-2180): the last steps, and
 * the page and device. The sender's "See everything", the workspace's admins
 * and the platform administrators all read them here, from the report itself,
 * so nobody is shown something other than what is sent.
 */

import { Icon, type IconName } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { nameInSentence } from '@/lib/chat-format';
import { useOwnWords, usePageName } from '@/lib/problem-reports/names';
import { cn } from '@/lib/utils';

export type ReportStep = components['schemas']['ProblemReportStep'];

export interface ReportFacts {
  page: string | null;
  doing: string | null;
  language: 'en' | 'ar';
  browser: string | null;
  device: string | null;
  screen: { width: number; height: number } | null;
  version: string | null;
  /** Missing until it is sent. */
  sent_at?: string;
}

const ICON: Record<ReportStep['kind'], IconName> = { opened: 'document', pressed: 'gesture', failed: 'alert' };

/** What one step says, without its time and its numbers. */
function useStepWords(steps: readonly ReportStep[]): (step: ReportStep) => string {
  const t = useTranslation('common');
  const refs = steps.map((step) => step.label);
  const ownWords = useOwnWords(refs);
  const pageName = usePageName(refs);

  return (step) => {
    const what = (() => {
      if (step.kind === 'opened') return t('problemReport.step.opened', 'Opened: {page}', { page: pageName(step.label) });
      if (step.kind === 'pressed') {
        const words = ownWords(step.label);
        return words === null ? t('problemReport.step.pressedButton', 'Pressed a button') : t('problemReport.step.pressed', 'Pressed “{button}”', { button: nameInSentence(words) });
      }
      if (step.status === null) return t('problemReport.step.noAnswer', 'No answer came back');
      if (step.status >= 500) return t('problemReport.step.fault', 'This failed on {product}’s side');
      if (step.status === 401) return t('problemReport.step.signedOut', 'This needed signing in again');
      if (step.status === 403) return t('problemReport.step.notAllowed', 'This was not allowed');
      if (step.status === 404) return t('problemReport.step.notFound', 'This was not found');
      if (step.status === 429) return t('problemReport.step.tooMany', 'There were too many tries');
      return t('problemReport.step.refused', 'This was refused');
    })();
    return step.count > 1 ? t('problemReport.step.times', '{what}, {count} times', { what, count: step.count }) : what;
  };
}

export function ReportSteps({ steps }: { steps: readonly ReportStep[] }) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const words = useStepWords(steps);
  if (steps.length === 0) return <p className="text-muted-foreground">{t('problemReport.steps.none', 'No steps were kept.')}</p>;

  return (
    <ol className="divide-y divide-border" data-testid="report-steps">
      {steps.map((step, index) => {
        const at = dates.time(step.at);
        return (
          <li key={index} className="flex items-start gap-2.5 py-2" data-kind={step.kind}>
            {at !== null && (
              <span dir="ltr" className="w-18 shrink-0 text-start text-muted-foreground rtl:text-end">
                {at}
              </span>
            )}
            <Icon name={ICON[step.kind]} size={20} className={cn('mt-0.5', step.kind === 'failed' ? 'text-error-text' : 'text-muted-foreground')} />
            <span className="min-w-0">
              {words(step)}
              {step.kind === 'failed' && step.status !== null && (
                <>
                  {' · '}
                  {t('problemReport.step.error', 'error')} <bdi dir="ltr">{step.status}</bdi>
                </>
              )}
              {step.reference !== null && (
                <>
                  {' · '}
                  <bdi dir="ltr" className="font-mono">
                    {step.reference}
                  </bdi>
                </>
              )}
            </span>
          </li>
        );
      })}
    </ol>
  );
}

/** The page and the device. `who` is how the reader knows the sender, in words. */
export function ReportFactsList({ facts, who }: { facts: ReportFacts; who?: string | null }) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const refs = [facts.page, facts.doing];
  const pageName = usePageName(refs);
  const ownWords = useOwnWords(refs);
  const device = facts.device === null ? null : facts.device === 'Windows' || facts.device === 'Linux' ? t('problemReport.fact.computer', '{system} computer', { system: facts.device }) : facts.device;

  const rows: [string, React.ReactNode][] = [
    [t('problemReport.fact.page', 'Page'), pageName(facts.page)],
    [t('problemReport.fact.doing', 'Doing'), ownWords(facts.doing)],
    [t('problemReport.fact.who', 'Who'), who],
    [t('problemReport.fact.language', 'Language'), facts.language === 'ar' ? t('problemReport.language.ar', 'Arabic') : t('problemReport.language.en', 'English')],
    [t('problemReport.fact.browser', 'Browser'), facts.browser === null ? null : <bdi dir="ltr">{facts.browser}</bdi>],
    [
      t('problemReport.fact.device', 'Device'),
      device === null && facts.screen === null ? null : (
        <>
          {device !== null && <bdi>{device}</bdi>}
          {device !== null && facts.screen !== null && ' · '}
          {facts.screen !== null && (
            <>
              {t('problemReport.fact.screen', 'screen')}{' '}
              <bdi dir="ltr" className="whitespace-nowrap">
                {facts.screen.width} × {facts.screen.height}
              </bdi>
            </>
          )}
        </>
      ),
    ],
    [t('problemReport.fact.version', 'Version'), facts.version === null ? null : <bdi dir="ltr">{t('problemReport.fact.productVersion', '{product} {version}', { version: facts.version })}</bdi>],
    [t('problemReport.fact.time', 'Time'), facts.sent_at === undefined ? t('problemReport.fact.onSend', 'When you press Send') : dates.dateTime(facts.sent_at)],
  ];

  return (
    <dl className="grid gap-x-4.5 gap-y-1.5 sm:grid-cols-[max-content_1fr]" data-testid="report-facts">
      {rows.map(([name, value]) =>
        value === null || value === undefined || value === '' ? null : (
          <div key={name} className="contents">
            <dt className="text-muted-foreground max-sm:text-sm">{name}</dt>
            <dd className="min-w-0 max-sm:mb-2">{value}</dd>
          </div>
        )
      )}
    </dl>
  );
}
