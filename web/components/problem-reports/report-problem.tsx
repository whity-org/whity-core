'use client';

/**
 * "Report a problem" (WHIT-2180): the button, wherever it stands. The report
 * itself loads when it is pressed, and nothing is sent before Send.
 */

import { useContext, useRef, useState } from 'react';
import dynamic from 'next/dynamic';
import { usePathname } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { LanguageContext, useTranslation } from '@whity/features/i18n';
import { localizedText } from '@whity/ui/localized-text';
import { useAuth } from '@/lib/auth-context';
import { useBranding } from '@/lib/branding-context';
import type { Drawing } from '@/lib/problem-reports/picture';
import type { ReportFacts, ReportTo } from '@/lib/problem-reports/report';
import { usePageWorkspace } from '@/lib/problem-reports/page-workspace';
import { publicPageOf } from '@/lib/problem-reports/where';
import { cn } from '@/lib/utils';

const ReportDialog = dynamic(() => import('./report-dialog').then((module) => module.ReportDialog), { ssr: false });

/** Where a report goes, and the workspace whose people read it; `readers` is null when its name isn't known for sure. */
interface Where {
  to: ReportTo;
  readers: string | null;
}

/** Who would read a report from a page that needs no sign-in, or null on one that belongs to no workspace. */
function usePublicReportTo(): Where | null {
  const pathname = usePathname() ?? '';
  const { workspaceSite, workspaceSiteName } = useBranding();
  const workspace = usePageWorkspace();
  const page = publicPageOf(pathname);
  if (page !== null) return { to: { kind: 'page', ...page }, readers: workspace };
  return workspaceSite === true ? { to: { kind: 'site' }, readers: workspaceSiteName ?? null } : null;
}

/** The same where somebody may be signed in: their own workspace, unless the page is another's. */
function useReportTo(): Where | null {
  const outside = usePublicReportTo();
  const { user, memberships } = useAuth();
  const language = useContext(LanguageContext)?.currentLanguage ?? 'en';
  if (outside?.to.kind !== 'page' && user !== null) {
    const mine = memberships.find((each) => each.tenant_id === user.tenant_id);
    return { to: { kind: 'own' }, readers: mine === undefined ? null : localizedText(mine.tenant_names, language, mine.tenant_name_language, mine.tenant_name) || null };
  }
  return outside;
}

const isText = (value: unknown): value is string => typeof value === 'string';

interface Opened {
  drawing: Drawing | null;
  facts: ReportFacts;
}

const FRAME = {
  /** The end of the top bar: an icon over one word on a phone. */
  bar: 'max-sm:h-auto max-sm:min-h-12 max-sm:min-w-14 max-sm:flex-col max-sm:gap-0 max-sm:border-0 max-sm:bg-transparent max-sm:px-2.5 max-sm:py-0.5 max-sm:text-sm max-sm:shadow-none',
  easy: 'min-h-14 text-sm max-sm:min-w-14 max-sm:flex-col max-sm:gap-0.5 max-sm:border-0 max-sm:bg-transparent max-sm:px-1 max-sm:shadow-none',
  page: '',
  editor: '',
};

function ReportButton({ to, readers, place, className }: Where & { place: keyof typeof FRAME; className?: string }) {
  const t = useTranslation('common');
  const branding = useBranding();
  const language = useContext(LanguageContext)?.currentLanguage ?? 'en';
  const pathname = usePathname() ?? '/';
  const button = useRef<HTMLButtonElement>(null);
  const [busy, setBusy] = useState(false);
  const [opened, setOpened] = useState<Opened | null>(null);
  const name = t('reportProblem.button', 'Report a problem');

  const look = async (): Promise<Opened> => {
    const [{ drawPage }, { makeReport }] = await Promise.all([import('@/lib/problem-reports/picture'), import('@/lib/problem-reports/report')]);
    const logos = [branding.logoWideUrl, branding.logoSquareUrl, branding.logoWideDarkUrl, branding.logoSquareDarkUrl];
    return {
      facts: makeReport(pathname, language.startsWith('ar') ? 'ar' : 'en'),
      drawing: drawPage({ names: [readers, branding.siteName].filter(isText), logos: logos.filter(isText) }),
    };
  };

  const open = async () => {
    if (busy) return;
    setBusy(true);
    try {
      setOpened(await look());
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <Button ref={button} type="button" variant="outline" size={place === 'editor' ? 'sm' : 'default'} onClick={() => void open()} aria-label={name} aria-busy={busy || undefined} data-report-problem="" data-testid="report-problem" className={cn(FRAME[place], className)}>
        <Icon name="flag" size={FRAME[place] === '' ? 16 : 20} />
        {FRAME[place] === '' ? (
          name
        ) : (
          <>
            <span className="sm:hidden">{t('reportProblem.button.short', 'Report')}</span>
            <span className="max-sm:hidden">{name}</span>
          </>
        )}
      </Button>
      {opened !== null && (
        <ReportDialog
          to={to}
          readers={readers}
          facts={opened.facts}
          drawing={opened.drawing}
          takeAgain={async () => (await look()).drawing}
          onClose={() => {
            setOpened(null);
            // Given back after the dialog has gone, also where pressing a button doesn't focus it.
            requestAnimationFrame(() => button.current?.focus());
          }}
        />
      )}
    </>
  );
}

/** At the end of a signed-in frame's bar. */
export function ReportInBar({ easy = false, className }: { easy?: boolean; className?: string }) {
  const where = useReportTo();
  return where === null ? null : <ReportButton {...where} place={easy ? 'easy' : 'bar'} className={className} />;
}

/** In the document editor's own header, which takes the place of the bar. */
export function ReportInEditor() {
  const where = useReportTo();
  return where === null ? null : <ReportButton {...where} place="editor" />;
}

/**
 * At the foot of a page that needs no sign-in. Nothing on a page that belongs
 * to no workspace. `known`: the page found the workspace its address names.
 */
export function ReportAtFoot({ known, className }: { known: boolean; className?: string }) {
  const { workspaceSite, workspaceSiteName } = useBranding();
  if (known) return <AtFoot className={className} />;
  return workspaceSite === true ? <ReportButton to={{ kind: 'site' }} readers={workspaceSiteName ?? null} place="page" className={className} /> : null;
}

function AtFoot({ className }: { className?: string }) {
  const where = usePublicReportTo();
  return where === null ? null : <ReportButton {...where} place="page" className={className} />;
}

/** Beside a page that failed. */
export function ReportBeside() {
  const where = useReportTo();
  return where === null ? null : <ReportButton {...where} place="page" />;
}

/** Counts refusals: how often `message` appeared after there was none, or changed to another. */
export function useTimesRefused(message: string | null): number {
  const [last, setLast] = useState<string | null>(null);
  const [times, setTimes] = useState(0);
  if (message !== last) {
    setLast(message);
    if (message !== null && message !== '') setTimes(times + 1);
  }
  return times;
}

/** Beside a message that something was refused, from the second time on. */
export function ReportOffer({ message, className }: { message: string | null; className?: string }) {
  const times = useTimesRefused(message);
  return times < 2 ? null : <Offer className={className} />;
}

function Offer({ className }: { className?: string }) {
  const t = useTranslation('common');
  const where = useReportTo();
  if (where === null) return null;

  return (
    <div className={cn('grid justify-items-start gap-1.5 rounded-control bg-muted px-3.5 py-3 text-base', className)} data-testid="report-offer">
      <p>
        {where.readers === null
          ? t('reportProblem.offer.page', 'Still not working? Tell the people who run this page.')
          : t('reportProblem.offer.to', 'Still not working? Tell the people who run {workspace}.', { workspace: where.readers })}
      </p>
      <ReportButton {...where} place="page" />
    </div>
  );
}
