'use client';

import { useEffect, useRef, useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { usePhoneWidth } from '@/app/(protected)/admin/settings/data-feed/feed-shared';
import { isOpen, kindText, stateText, type PrinterKind, type PrintJob } from '@/app/(protected)/admin/settings/printers/printers-shared';

/** A printer this person may use, as `GET /printing/printers` gives it. */
export interface UsablePrinter {
  id: number;
  name: string;
  kind: PrinterKind;
  online: boolean;
  max_copies: number;
}

const LOOK_AGAIN_MS = 2000;

/** The printers this person can print a document on; none when it can't be known. */
export async function printersForDocuments(): Promise<UsablePrinter[]> {
  try {
    const response = await apiFetch('/api/v1/printing/printers');
    if (!response.ok) return [];
    const body = (await response.json()) as { data?: UsablePrinter[] };
    return (body.data ?? []).filter((p) => p.kind !== 'label');
  } catch {
    return [];
  }
}

/**
 * Printing a finished document on one of the workspace's printers, from any
 * device (WHIT-2155). It stays open to say how it went. The browser's own print
 * window is always one press away.
 */
export function PrintSheet({ documentId, title, printers, onClose, onBrowserPrint }: {
  documentId: number;
  title: string;
  printers: UsablePrinter[];
  onClose: () => void;
  onBrowserPrint: () => void;
}) {
  const t = useTranslation('admin');
  const phone = usePhoneWidth();
  const [chosen, setChosen] = useState<number>((printers.find((p) => p.online) ?? printers[0]).id);
  const [copies, setCopies] = useState('1');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [job, setJob] = useState<PrintJob | null>(null);
  // One key for one print: pressing again after a lost answer finds the same one.
  const key = useRef<string | null>(null);

  const printer = printers.find((p) => p.id === chosen) ?? printers[0];
  const count = Number(copies);
  const copiesWrong = !/^\d{1,4}$/.test(copies) || count < 1 || count > printer.max_copies;
  const jobId = job?.id ?? null;
  const waiting = job !== null && isOpen(job);

  useEffect(() => {
    if (!waiting || jobId === null) return;
    const timer = setInterval(() => {
      void (async () => {
        try {
          const response = await apiFetch(`/api/v1/printing/jobs/${jobId}`);
          if (response.ok) setJob(((await response.json()) as { data: PrintJob }).data);
        } catch {
          // The next look may work; what is shown is still the last known.
        }
      })();
    }, LOOK_AGAIN_MS);
    return () => clearInterval(timer);
  }, [waiting, jobId]);

  const print = async () => {
    setSending(true);
    setError(null);
    const failed = t('printers.print.failed', 'It wasn’t sent. Try again.');
    key.current ??= crypto.randomUUID();
    try {
      const response = await apiFetch(`/api/v1/documents/${documentId}/print`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ printer_id: printer.id, copies: count, key: key.current }),
      });
      const body = (await response.json().catch(() => null)) as { data?: PrintJob; details?: { code?: string } } | null;
      if (response.ok && body?.data) {
        key.current = null;
        setJob(body.data);
        return;
      }
      setError(refusalText(body?.details?.code, t) ?? failed);
    } catch {
      setError(failed);
    } finally {
      setSending(false);
    }
  };

  const change = (apply: () => void) => {
    key.current = null;
    setError(null);
    apply();
  };

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={phone ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]' : 'w-full overflow-y-auto sm:max-w-xl'}
        data-testid="print-sheet"
      >
        <SheetHeader>
          <SheetTitle>{t('printers.print.title', 'Print')}</SheetTitle>
          <SheetDescription><bdi>{title}</bdi></SheetDescription>
        </SheetHeader>
        {job === null ? (
          <form
            className="space-y-6 px-4 pb-4"
            onSubmit={(e) => {
              e.preventDefault();
              void print();
            }}
          >
            <fieldset>
              <legend className="mb-1 text-sm font-medium">{t('printers.print.printer', 'Printer')}</legend>
              {printers.map((option) => (
                <label key={option.id} className="flex min-h-12 items-center gap-2.5 text-sm">
                  <input type="radio" name="print-printer" checked={option.id === printer.id} onChange={() => change(() => setChosen(option.id))} data-testid={`print-printer-${option.id}`} />
                  <span>
                    {option.name}
                    <span className="block text-sm text-muted-foreground">
                      {kindText(option.kind, t)}
                      {!option.online && ` · ${t('printers.print.offline', 'Its computer is offline')}`}
                    </span>
                  </span>
                </label>
              ))}
            </fieldset>
            <label className="block space-y-1.5">
              <span className="block text-sm font-medium">{t('printers.print.copies', 'Copies')}</span>
              <Input value={copies} dir="ltr" inputMode="numeric" className="w-28" aria-invalid={copiesWrong} onChange={(e) => change(() => setCopies(e.target.value))} data-testid="print-copies" />
              {copiesWrong && <span className="block text-sm text-destructive">{t('printers.print.copiesHint', 'From 1 to {most}.', { most: printer.max_copies })}</span>}
            </label>
            {!printer.online && (
              <p className="text-sm text-muted-foreground">{t('printers.print.offlineHint', 'It prints when the computer comes back, within 10 minutes. After that it is dropped.')}</p>
            )}
            {error !== null && (
              <Alert variant="destructive">
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}
            <SheetFooter className="px-0">
              <Button type="button" variant="outline" onClick={onBrowserPrint}>{t('printers.print.browser', 'Use another printer…')}</Button>
              <Button type="submit" loading={sending} disabled={copiesWrong} data-testid="print-send">{t('printers.print.send', 'Print')}</Button>
            </SheetFooter>
          </form>
        ) : (
          <div className="space-y-6 px-4 pb-4">
            <div role="status" className="text-sm" data-testid="print-state">
              <p className="font-medium">{stateText(job, t)}</p>
              <p className="text-muted-foreground">{job.printer}</p>
            </div>
            <SheetFooter className="px-0">
              {!waiting && <Button type="button" variant="outline" onClick={() => setJob(null)}>{t('printers.print.again', 'Print again')}</Button>}
              <Button type="button" onClick={onClose}>{t('printers.print.done', 'Done')}</Button>
            </SheetFooter>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}

/** Why it wasn't sent, when the person can do something about it. */
function refusalText(code: string | undefined, t: TranslateFn): string | null {
  switch (code) {
    case 'not_a_receipt':
      return t('printers.print.refused.notReceipt', 'This document is wider than a receipt. Choose an office printer.');
    case 'too_long':
      return t('printers.print.refused.tooLong', 'This document is too long for this. Download it and print it from your computer.');
    case 'no_pdf':
      return t('printers.print.refused.noPdf', 'This document has no PDF yet.');
    case 'renderer_outdated':
      return t('printers.print.refused.outdated', 'The print service needs an update. Ask an admin.');
    case 'renderer_away':
      return t('printers.print.refused.away', 'The print service isn’t answering. Try again in a minute.');
    case 'line_full':
      return t('printers.print.refused.full', 'Too many prints are waiting for this printer. Check the computer it is connected to.');
    case 'printing_off':
    case 'printer_off':
      return t('printers.print.refused.off', 'This printer was turned off.');
    case 'no_permission':
    case 'role_not_allowed':
      return t('printers.print.refused.role', 'Your role can’t use this printer. Ask an admin.');
    default:
      return null;
  }
}
