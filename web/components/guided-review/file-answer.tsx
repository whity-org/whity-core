'use client';

/**
 * A file in an answer, read on the page (WHIT-1858). The server only ever sends
 * it as a download, so the browser shows a copy it fetched: a picture, or a PDF
 * in its own reader. A phone has no reader inside a page, so there it opens by
 * itself. Anything else is downloaded.
 */
import { useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { EasyProblem } from '@/components/easy/easy-parts';
import { apiFetch } from '@/lib/api/client';
import { readsPdfHere } from '@/lib/print-pdf';
import type { GuidedFile } from './model';

/** Only what a browser draws without running anything in it. */
export const SHOWN = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif'];

/** As tall as a thumb needs, and a long file name wraps. */
const BUTTON = 'h-auto min-h-12 max-w-full px-5 py-2.5 text-sm break-all whitespace-normal';

/**
 * A copy of what the server sends as a download, for the browser to show: `url`
 * inside this page, or a window of its own, always there when `beside`. With `saveAs`
 * it is saved under that name instead.
 */
export function useOpenedCopy(read: () => Promise<Response>, type: string, beside = false, saveAs?: string) {
  const [url, setUrl] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => () => {
    if (url !== null) URL.revokeObjectURL(url);
  }, [url]);

  async function open() {
    // Opened by the press itself, or the browser would stop it as a pop-up.
    const other = beside || (type === 'application/pdf' && !readsPdfHere()) ? window.open('', '_blank') : null;
    setBusy(true);
    setFailed(false);
    try {
      const response = await read();
      if (!response.ok) throw new Error('file');
      const copy = URL.createObjectURL(new Blob([await response.arrayBuffer()], { type }));
      if (other !== null) {
        other.location.href = copy;
        // Long enough for the other window to have read it.
        window.setTimeout(() => URL.revokeObjectURL(copy), 60_000);
      } else if (saveAs !== undefined) {
        const link = document.createElement('a');
        link.href = copy;
        link.download = saveAs;
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(copy), 60_000);
      } else setUrl(copy);
    } catch {
      other?.close();
      setFailed(true);
    } finally {
      setBusy(false);
    }
  }

  return { url, busy, failed, open, close: () => setUrl(null) };
}

export function FileAnswer({ address, file }: { address: string; file: GuidedFile }) {
  const t = useTranslation('documents');
  const name = file.filename ?? t('subject.attachedFile', 'attached file');
  const type = file.content_type ?? '';
  const shows = SHOWN.includes(type);

  const { url, busy, failed, open, close } = useOpenedCopy(() => apiFetch(address), type);

  const download = (
    <Button asChild variant="outline" className={BUTTON}>
      <a href={address} download aria-label={`${t('easyReview.file.download', 'Download')} ${name}`}>
        <Icon name="download" size={24} />
        {t('easyReview.file.download', 'Download')}
      </a>
    </Button>
  );

  if (url !== null) {
    return (
      <div data-slot="review-file" className="overflow-hidden rounded-card border border-input bg-muted">
        <div className="flex flex-wrap items-center justify-between gap-3 bg-card px-4 py-2.5">
          <bdi className="min-w-0 font-semibold break-all">{name}</bdi>
          <span className="flex flex-wrap gap-3">
            {download}
            <Button variant="outline" className={BUTTON} onClick={close}>
              <Icon name="close" size={24} />
              {t('easyReview.file.close', 'Close')}
            </Button>
          </span>
        </div>
        {type === 'application/pdf' ? (
          <iframe src={url} title={name} className="h-[80dvh] w-full border-0 bg-card" />
        ) : (
          // eslint-disable-next-line @next/next/no-img-element -- a copy in this browser's memory, which Next can't resize
          <img src={url} alt={name} className="mx-auto h-auto max-w-full" />
        )}
      </div>
    );
  }

  return (
    <div data-slot="review-file" className="grid justify-items-start gap-3">
      <div className="flex max-w-full flex-wrap items-center gap-3">
        {shows ? (
          <Button variant="outline" className={BUTTON} loading={busy} onClick={() => void open()}>
            {!busy && <Icon name="document" size={24} />}
            <span className="min-w-0">{t('easyReview.file.open', 'Open {name}', { name })}</span>
          </Button>
        ) : (
          <bdi className="min-w-0 font-semibold break-all">{name}</bdi>
        )}
        {download}
      </div>
      {failed && <EasyProblem>{t('easyReview.file.failed', 'The file did not open. Try again, or download it.')}</EasyProblem>}
    </div>
  );
}
