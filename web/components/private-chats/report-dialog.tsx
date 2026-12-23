'use client';

/**
 * Reporting a message (design section 51 §8): a reason, and a sentence if they
 * want. When nobody here could read the report it says so before it is sent.
 */

import { useEffect, useRef, useState } from 'react';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { nameInSentence } from '@/lib/chat-format';
import type { ReportReason, WhoHandles } from './private-chat-api';
import { privateErrorText, reasonLabel } from './words';

const REASONS: ReportReason[] = ['unkind', 'threat', 'sexual', 'spam', 'private_details', 'other'];

export function ReportDialog({ group, name, whoHandles, onReport, onClose }: { group: boolean; name: string; whoHandles: () => Promise<WhoHandles>; onReport: (reason: ReportReason, note: string) => Promise<unknown>; onClose: () => void }) {
  const t = useTranslation('chat');
  const [reason, setReason] = useState<ReportReason | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState(false);
  const [error, setError] = useState<string | null>(null);
  /** Null while it is asked. */
  const [who, setWho] = useState<WhoHandles | 'unknown' | null>(null);
  const ask = useRef(whoHandles);
  useEffect(() => {
    let here = true;
    ask.current().then(
      (answer) => here && setWho(answer),
      () => here && setWho('unknown')
    );
    return () => {
      here = false;
    };
  }, []);
  const nobody = who !== null && who !== 'unknown' && !who.somebody;

  const send = async () => {
    if (reason === null) return;
    setBusy(true);
    setError(null);
    try {
      await onReport(reason, note.trim());
      setDone(true);
    } catch (e) {
      setError(privateErrorText(t, e, t('private.report.failed', 'Your report wasn’t sent. Check your connection and try again.')));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{done ? t('private.report.sent', 'Your report was sent') : t('private.report.title', 'Report this message')}</DialogTitle>
          <DialogDescription>
            {done
              ? nobody
                ? t('private.report.keptBody', 'Nobody else here can read it yet. We keep it, and whoever is chosen to handle reports finds it waiting.')
                : t('private.report.sentBody', 'Somebody who isn’t part of it will look. The message says so once it was handled.')
              : nobody
                ? t('private.report.whoNobody', 'It would hold this message and up to five before it. {name} isn’t told.', { name: nameInSentence(name) })
                : group
                ? t('private.report.whoGroup', 'The people who handle reports see this message and up to five before it. {name} isn’t told. If it is about a manager, the managers don’t get it.', { name: nameInSentence(name) })
                : t('private.report.whoDirect', 'The people who handle reports see this message and up to five before it. {name} isn’t told.', { name: nameInSentence(name) })}
          </DialogDescription>
        </DialogHeader>
        {nobody && (!done || who.outside_contact !== null) && (
          <Alert variant="warning" role="alert" data-testid="private-report-nobody">
            <AlertDescription className="grid gap-1">
              {!done && <p>{t('private.report.nobody', 'Nobody else in this workspace can read this report now. You can send it: we keep it for whoever is chosen to handle reports.')}</p>}
              {who.outside_contact !== null && (
                <p>
                  {t('private.report.outside', 'You can also turn to somebody outside this workspace:')} <bdi className="font-medium break-words">{who.outside_contact}</bdi>
                </p>
              )}
            </AlertDescription>
          </Alert>
        )}
        {!done && (
          <div className="grid gap-4">
            {who === 'unknown' && <p className="text-sm text-muted-foreground">{t('private.report.unknown', 'We couldn’t check who can read your report. You can still send it.')}</p>}
            <RadioGroup value={reason ?? ''} onValueChange={(v) => setReason(v as ReportReason)} aria-label={t('private.report.why', 'What is wrong with it?')} className="grid gap-1">
              {REASONS.map((r) => (
                <label key={r} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm max-sm:min-h-12 max-sm:text-lg">
                  <RadioGroupItem value={r} />
                  {reasonLabel(t, r)}
                </label>
              ))}
            </RadioGroup>
            <label className="grid gap-1.5 text-sm font-medium">
              {t('private.report.note', 'Anything to add? (optional)')}
              <Textarea value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} rows={2} dir="auto" />
            </label>
            {error !== null && (
              <p role="alert" className="text-sm text-error-text">
                {error}
              </p>
            )}
          </div>
        )}
        <DialogFooter>
          {done ? (
            <Button onClick={onClose}>{t('action.close', 'Close')}</Button>
          ) : (
            <>
              <Button variant="outline" onClick={onClose}>
                {t('action.cancel', 'Cancel')}
              </Button>
              <Button disabled={reason === null || who === null} loading={busy} onClick={() => void send()}>
                {t('private.report.send', 'Send report')}
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
