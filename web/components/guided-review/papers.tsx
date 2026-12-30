'use client';

/**
 * Two papers of a review (WHIT-2156), made when somebody asks and kept nowhere:
 * the certificate before anybody approves, on the screen only, and the
 * application with the questions of the reader's own stage, to review with a pen.
 */
import { useEffect, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyProblem } from '@/components/easy/easy-parts';
import { api, apiFetch } from '@/lib/api/client';
import { useOpenedCopy } from './file-answer';
import { Buttons } from './parts';

const PDF = 'application/pdf';

/**
 * With what was typed for the stage so far. Give it a new `key` when that
 * changes. Pictures drawn on this page, with the word across them, and never a
 * PDF: somebody printed the PDF and took it for the certificate (WHIT-2257).
 */
export function CertificatePreview({ routeId, values }: { routeId: number; values: Record<string, string> }) {
  const t = useTranslation('documents');
  const [pages, setPages] = useState<ImageBitmap[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);

  async function open() {
    setBusy(true);
    setFailed(false);
    try {
      const { data, response } = await api.POST('/api/v1/routes/{routeId}/certificate/preview', { params: { path: { routeId } }, body: { values } });
      if (!response.ok || !data?.data) throw new Error('preview');
      setPages(await Promise.all(data.data.pages.map(asPicture)));
    } catch {
      setFailed(true);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div data-slot="certificate-preview" className="grid gap-3">
      {pages !== null && (
        <>
          <p className="hidden text-lg font-semibold print:block">{t('easyReview.preview.noPrint', 'A preview can’t be printed. Approve the application first, then print the certificate.')}</p>
          <section aria-label={t('easyReview.preview.title', 'The certificate, before it is issued')} className="grid gap-3 rounded-card border border-input bg-muted p-3 sm:p-5 print:hidden">
            <p className="flex items-start gap-3 font-medium">
              <Icon name="info" size={24} className="mt-0.5" />
              <span className="min-w-0">{t('easyReview.preview.only', 'This is only a preview, to read here. When you approve, the certificate is made with its number and code, and then you print it.')}</span>
            </p>
            {pages.map((page, i) => (
              <PreviewPage key={i} picture={page} mark={t('easyReview.preview.mark', 'PREVIEW')} label={`${t('easyReview.preview.title', 'The certificate, before it is issued')} ${i + 1}/${pages.length}`} />
            ))}
          </section>
        </>
      )}
      <Buttons>
        {pages === null ? (
          <EasyButton icon="document" label={t('easyReview.preview.open', 'See the certificate first')} loading={busy} onClick={() => void open()} />
        ) : (
          <EasyButton icon="close" label={t('easyReview.preview.close', 'Close the preview')} onClick={() => setPages(null)} />
        )}
      </Buttons>
      {failed && <EasyProblem>{t('easyReview.preview.failed', 'The preview did not open. Try again.')}</EasyProblem>}
    </div>
  );
}

function asPicture(png: string): Promise<ImageBitmap> {
  return createImageBitmap(new Blob([Uint8Array.from(atob(png), (c) => c.charCodeAt(0))], { type: 'image/png' }));
}

/** One page with the word drawn into the picture itself, so a saved copy has it too. */
function PreviewPage({ picture, mark, label }: { picture: ImageBitmap; mark: string; label: string }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    const at = canvas.current;
    const pen = at?.getContext('2d') ?? null;
    if (at === null || pen === null) return;
    const { width, height } = picture;
    pen.clearRect(0, 0, width, height);
    pen.drawImage(picture, 0, 0);
    const { color, fontFamily } = getComputedStyle(at);
    pen.save();
    pen.fillStyle = color;
    pen.globalAlpha = 0.22;
    pen.textAlign = 'center';
    pen.textBaseline = 'middle';
    // As wide in Arabic, a shorter word, as in English.
    pen.font = `600 100px ${fontFamily}`;
    pen.font = `600 ${Math.round(Math.min(width / 5, (width * 60) / pen.measureText(mark).width))}px ${fontFamily}`;
    for (const down of [0.2, 0.5, 0.8]) {
      pen.save();
      pen.translate(width / 2, height * down);
      pen.rotate(-Math.PI / 7);
      pen.fillText(mark, 0, 0);
      pen.restore();
    }
    pen.restore();
  }, [picture, mark]);
  return <canvas ref={canvas} width={picture.width} height={picture.height} role="img" aria-label={label} className="mx-auto h-auto w-full max-w-3xl rounded-sm border border-border text-destructive" />;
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
