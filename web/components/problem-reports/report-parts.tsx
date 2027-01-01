'use client';

/** What the pages that read problem reports share (WHIT-2180). */

import { useState, type ReactNode } from 'react';
import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { Card } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { PageTitle } from '@whity/ui/page-title';
import { useTranslation } from '@whity/features/i18n';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

export type ReportStatus = 'new' | 'looking' | 'closed';

export function useStatusWords(): Record<ReportStatus, string> {
  const t = useTranslation('common');
  return {
    new: t('problemReport.status.new', 'New'),
    looking: t('problemReport.status.looking', 'Being looked at'),
    closed: t('problemReport.status.closed', 'Closed'),
  };
}

export function StatusBadge({ status }: { status: ReportStatus }) {
  const words = useStatusWords();
  return (
    <Badge variant={status === 'looking' ? 'warning' : status === 'closed' ? 'success' : 'info'} className={status === 'new' ? 'bg-primary-tint text-primary-tint-foreground' : undefined}>
      {words[status]}
    </Badge>
  );
}

export function BackLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <Link href={href} className="inline-flex min-h-10 items-center gap-1.5 text-link underline-offset-2 hover:underline max-sm:min-h-12">
      <Icon name="chevron-left" size={16} />
      {children}
    </Link>
  );
}

/** "Report P-1041", with its state beside it. */
export function ReportTitle({ title, number, status }: { title: string; number: number; status?: ReportStatus }) {
  return (
    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
      <h1 className="font-heading text-2xl font-semibold text-heading">
        <PageTitle>
          {title}{' '}
          <bdi dir="ltr" className="font-mono font-normal whitespace-nowrap">
            P-{number}
          </bdi>
        </PageTitle>
      </h1>
      {status !== undefined && <StatusBadge status={status} />}
    </div>
  );
}

export function ReportCard({ title, children, className }: { title?: string; children: ReactNode; className?: string }) {
  return (
    <Card className={cn('grid content-start gap-3 p-4 text-base sm:p-5', className)}>
      {title !== undefined && <h2 className="text-lg font-semibold">{title}</h2>}
      {children}
    </Card>
  );
}

/** What the person wrote, as a quotation in their own direction. */
export function ReportWords({ words }: { words: string }) {
  const t = useTranslation('common');
  return words === '' ? (
    <p className="text-lg text-muted-foreground">{t('problemReport.noWords', 'They wrote nothing.')}</p>
  ) : (
    <blockquote dir="auto" className="text-lg leading-normal break-words whitespace-pre-wrap">
      {words}
    </blockquote>
  );
}

/** The picture, small, and as large as the screen allows when it is pressed. */
export function ReportPicture({ src }: { src: string }) {
  const t = useTranslation('common');
  const [large, setLarge] = useState(false);
  const [broken, setBroken] = useState(false);
  const alt = t('problemReport.picture.alt', 'The picture of the page that came with the report');
  if (broken) return <p className="text-muted-foreground">{t('problemReport.picture.broken', 'The picture did not load. Load the page again.')}</p>;

  return (
    <>
      <button
        type="button"
        onClick={() => setLarge(true)}
        aria-label={t('problemReport.picture.larger', 'Show the picture larger')}
        className="justify-self-center overflow-hidden rounded-control border border-border focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      >
        {/* eslint-disable-next-line @next/next/no-img-element -- it comes from the API, for signed-in readers only */}
        <img src={src} alt={alt} onError={() => setBroken(true)} className="max-h-120 w-auto max-w-full" data-testid="report-picture" />
      </button>
      <p className="text-sm text-muted-foreground">{t('problemReport.picture.covered', 'Covered parts were removed before it was sent. Nobody can uncover them.')}</p>
      <Dialog open={large} onOpenChange={setLarge}>
        <DialogContent className="sm:max-w-[min(72rem,calc(100%-2rem))]">
          <DialogHeader>
            <DialogTitle>{t('problemReport.picture.title', 'Picture of the page')}</DialogTitle>
          </DialogHeader>
          {/* eslint-disable-next-line @next/next/no-img-element -- as above */}
          <img src={src} alt={alt} className="mx-auto h-auto max-w-full rounded-control border border-border" />
        </DialogContent>
      </Dialog>
    </>
  );
}
