'use client';

/**
 * Two papers of a review (WHIT-2156), made when somebody asks and kept nowhere:
 * the certificate before anybody approves, and the application with the
 * questions of the reader's own stage, to review with a pen.
 */
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyProblem } from '@/components/easy/easy-parts';
import { apiFetch } from '@/lib/api/client';
import { useOpenedCopy } from './file-answer';
import { Buttons } from './parts';

const PDF = 'application/pdf';

/** With what was typed for the stage so far. Give it a new `key` when that changes. */
export function CertificatePreview({ routeId, values }: { routeId: number; values: Record<string, string> }) {
  const t = useTranslation('documents');
  const preview = useOpenedCopy(
    () => apiFetch(`/api/v1/routes/${routeId}/certificate/preview`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ values }) }),
    PDF,
  );
  return (
    <div data-slot="certificate-preview" className="grid gap-3">
      {preview.url !== null && (
        <iframe src={preview.url} title={t('easyReview.preview.title', 'The certificate, before it is issued')} className="h-[80dvh] w-full rounded-card border border-input bg-card" />
      )}
      <Buttons>
        {preview.url === null ? (
          <EasyButton icon="document" label={t('easyReview.preview.open', 'See the certificate first')} loading={preview.busy} onClick={() => void preview.open()} />
        ) : (
          <EasyButton icon="close" label={t('easyReview.preview.close', 'Close the preview')} onClick={preview.close} />
        )}
      </Buttons>
      {preview.failed && <EasyProblem>{t('easyReview.paper.printFailed', 'The certificate did not open. Try again.')}</EasyProblem>}
    </div>
  );
}

/** A quiet link among the others at the foot of the page. */
export function OnPaper({ routeId }: { routeId: number }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const paper = useOpenedCopy(() => apiFetch(`/api/v1/routes/${routeId}/paper?lang=${language === 'ar' ? 'ar' : 'en'}`), PDF, true);
  return (
    <>
      <Button type="button" variant="link" className="h-auto min-h-12 px-0 text-base font-normal whitespace-normal text-foreground underline underline-offset-4" loading={paper.busy} onClick={() => void paper.open()}>
        {!paper.busy && <Icon name="print" size={24} className="size-6" />}
        {t('easyReview.onPaper', 'Review on paper (PDF)')}
      </Button>
      {paper.failed && (
        <div className="w-full pb-3">
          <EasyProblem>{t('easyReview.onPaper.failed', 'The paper did not open. Try again.')}</EasyProblem>
        </div>
      )}
    </>
  );
}
