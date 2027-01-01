'use client';

/**
 * Whether the certificate is printed and signed (WHIT-2156). It has to be
 * answered: nothing closes it but an answer, and an answer that isn't "signed"
 * says why, so everybody who follows the application knows what it waits for.
 */
import { useState } from 'react';
import { AlertDialog, AlertDialogContent, AlertDialogDescription, AlertDialogHeader, AlertDialogTitle } from '@whity/ui/alert-dialog';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { EasyButton, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { Buttons, PickOne } from './parts';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

export type PaperState = components['schemas']['CertificatePaper'];
export type Stands = 'signed' | 'printed' | 'neither';
type Reason = NonNullable<PaperState['reason']>;

/** The server's own limit. */
const MAX_NOTE = 300;

interface Props {
  open: boolean;
  routeId: number;
  paper: PaperState;
  /** The answer it opens with, from the button that opened it; without it, what was said last. */
  start?: Stands | null;
  /** Null when there is nothing to print here. */
  print: { busy: boolean; problem: string | null; onPrint: () => void } | null;
  onAnswered: (now: PaperState) => void;
  onRefused: () => void;
}

export function AskAboutPaper({ open, ...props }: Props) {
  return (
    <AlertDialog open={open}>
      <AlertDialogContent data-easy-sizes="" data-slot="ask-about-paper" className="gap-5 p-5 text-base sm:max-w-xl sm:p-7" onEscapeKeyDown={(event) => event.preventDefault()}>
        <Questions {...props} />
      </AlertDialogContent>
    </AlertDialog>
  );
}

/** Mounted with the popup, so each time starts anew. */
function Questions({ routeId, paper, start, print, onAnswered, onRefused }: Omit<Props, 'open'>) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const said = paper.at === null ? null : paper.signed ? 'signed' : paper.printed ? 'printed' : 'neither';
  const [stands, setStands] = useState<Stands | null>(start === undefined ? said : start);
  const [reason, setReason] = useState<Reason | null>(paper.reason ?? null);
  const [note, setNote] = useState(paper.note ?? '');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const why = t('easyReview.paperAsk.why', 'Why not yet?');

  async function save() {
    if (stands === null) {
      setProblem(t('easyReview.paperAsk.missing', 'Choose one first.'));
      return;
    }
    if (stands !== 'signed' && reason === null) {
      setProblem(t('easyReview.paperAsk.missingWhy', 'Choose why first.'));
      return;
    }
    if (stands !== 'signed' && reason === 'other' && note.trim() === '') {
      setProblem(t('easyReview.paperAsk.missingNote', 'Write the reason first.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.decide.failed', 'It was not saved. Try again.');
    try {
      const { data, error, response } = await api.POST('/api/v1/routes/{routeId}/certificate/paper', {
        params: { path: { routeId } },
        body: {
          printed: stands !== 'neither',
          signed: stands === 'signed',
          ...(stands === 'signed' || reason === null ? {} : { reason, ...(reason === 'other' ? { note: note.trim() } : {}) }),
        },
      });
      if (response.ok && data?.data) {
        onAnswered(data.data);
        return;
      }
      setProblem(whyRefused(error, failed));
      if (response.status === 409 || response.status === 404) onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <AlertDialogHeader className="gap-2">
        <AlertDialogTitle className="text-xl font-semibold">{t('easyReview.paperAsk.title', 'Is the certificate printed and signed?')}</AlertDialogTitle>
        <AlertDialogDescription className="text-base text-foreground">{t('easyReview.paperAsk.line', 'Your answer shows in the list of applications. The applicant doesn’t see it.')}</AlertDialogDescription>
      </AlertDialogHeader>
      <PickOne<Stands>
        stacked
        label={t('easyReview.paperAsk.title', 'Is the certificate printed and signed?')}
        value={stands}
        onChange={(value) => {
          setProblem(null);
          setStands(value);
        }}
        options={[
          { value: 'signed', label: t('easyReview.paperAsk.signed', 'Yes, printed and signed') },
          { value: 'printed', label: t('easyReview.paperAsk.printed', 'Printed, not signed yet') },
          { value: 'neither', label: t('easyReview.paperAsk.neither', 'Not printed yet') },
        ]}
      />
      {stands !== null && stands !== 'signed' && (
        <div className="grid gap-3">
          <h3 className="font-semibold">{why}</h3>
          <PickOne<Reason>
            stacked
            label={why}
            value={reason}
            onChange={(value) => {
              setProblem(null);
              setReason(value);
            }}
            options={[
              { value: 'printing', label: t('easyReview.paperAsk.printing', 'A printing problem') },
              { value: 'away', label: t('easyReview.paperAsk.away', 'I’m not at the office now') },
              { value: 'other', label: t('easyReview.paperAsk.other', 'Another reason') },
            ]}
          />
          {reason === 'other' && <EasyText label={t('easyReview.paperAsk.note', 'What is the reason?')} value={note} onChange={setNote} maxLength={MAX_NOTE} rows={2} />}
        </div>
      )}
      {(problem ?? print?.problem ?? null) !== null && <EasyProblem>{problem ?? print?.problem}</EasyProblem>}
      <Buttons>
        <EasyButton main label={t('easyReview.paperAsk.save', 'Save')} loading={busy} disabled={busy} onClick={() => void save()} />
        {print !== null && <EasyButton icon="print" label={paper.printed ? t('easyReview.paper.again', 'Print it again') : t('easyReview.paper.print', 'Print the certificate')} loading={print.busy} disabled={busy || print.busy} onClick={print.onPrint} />}
      </Buttons>
    </>
  );
}
