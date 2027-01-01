'use client';

/**
 * A proposal's dialogs (WHIT-1481, design section 44 §10):
 *
 * - Details: what it is for, its customer's language, how long it can be
 *   accepted, its terms, and whether accepting online needs a signature.
 * - Send: by email, or only the link. Provider prices checked long ago ask
 *   once (Q6).
 * - The customer's answer about one phase, given in person: accepted, signed
 *   on paper with the scan, or declined.
 * - A change to an accepted proposal: only what it is for; the rest is the same.
 * - What was kept when a phase was accepted, and whether it is unchanged.
 */

import { useState } from 'react';
import { BilingualField } from '@/components/proposals/bits';
import { NO_TAX, RateText, isNoTax, rateOf } from '@/components/inventory/item-tax';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { ProposalsRequestError, filled, parsePercent, percentText, type Bilingual } from '@/lib/proposals/api';
import { proposalDocumentsApi, type Proposal, type ProposalContract, type ProposalLanguage, type Sent } from '@/lib/proposals/documents';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

function dayOf(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

function Problem({ text }: { text: string | null }) {
  return text === null ? null : (
    <Alert variant="destructive">
      <AlertDescription>{text}</AlertDescription>
    </Alert>
  );
}

export function ProposalDetailsDialog({ proposal, onClose, onSaved }: { proposal: Proposal; onClose: () => void; onSaved: (proposal: Proposal) => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [title, setTitle] = useState(proposal.title);
  const [language, setLanguage] = useState<ProposalLanguage>(proposal.language);
  const [validUntil, setValidUntil] = useState<string>(proposal.valid_until.slice(0, 10));
  const [payment, setPayment] = useState<Bilingual>({ ...proposal.payment_terms });
  const [terms, setTerms] = useState<Bilingual>({ ...proposal.terms });
  const [deposit, setDeposit] = useState(percentText(proposal.deposit_bp));
  const [notes, setNotes] = useState(proposal.notes);
  const [tax, setTax] = useState('');
  const [signature, setSignature] = useState(proposal.ask_signature);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const share = parsePercent(deposit);
    if (share === null || Number.isNaN(share)) {
      setProblem(t('proposals.details.badDeposit', 'Write the share as a percentage from 0 to 100.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      onSaved(
        await proposalDocumentsApi.update(proposal.id, {
          title: title.trim(),
          language,
          valid_until: validUntil,
          ask_signature: signature,
          deposit_bp: share,
          payment_terms: filled(payment) as never,
          terms: filled(terms) as never,
          notes: notes.trim(),
          ...(tax !== '' && { tax_category: tax }),
        })
      );
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  const rates = proposal.tax_rates;
  const ownTax = isNoTax(rates, proposal.tax_category) ? NO_TAX : (rateOf(rates, proposal.tax_category)?.category ?? '');

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl" data-testid="proposal-details-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.details.title', 'The proposal’s details')}</DialogTitle>
          <DialogDescription>{t('proposals.details.hint', 'What the customer reads beside the options and the price.')}</DialogDescription>
        </DialogHeader>
        <Input id="details-title" dir="auto" maxLength={200} label={t('proposals.title', 'What it is for')} value={title} onChange={(e) => setTitle(e.target.value)} />
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="flex flex-col gap-1">
            <label htmlFor="details-language" className="text-xs font-semibold text-foreground">
              {t('proposals.language', 'The customer’s language')}
            </label>
            <Select value={language} onValueChange={(v) => setLanguage(v as ProposalLanguage)}>
              <SelectTrigger id="details-language" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="en">{t('proposals.field.english', 'English')}</SelectItem>
                <SelectItem value="ar">{t('proposals.field.arabic', 'Arabic')}</SelectItem>
                <SelectItem value="both">{t('proposals.language.both', 'Both, side by side')}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <DatePicker label={t('sales.form.validUntil', 'Valid until')} value={validUntil} onChange={(d) => d && setValidUntil(dayOf(d))} />
        </div>
        {rates.length > 0 && (
          <div className="flex flex-col gap-1">
            <label htmlFor="details-tax" className="text-xs font-semibold text-foreground">
              {t('proposals.details.tax', 'Sales tax')}
            </label>
            <Select value={tax !== '' ? tax : ownTax} onValueChange={setTax}>
              <SelectTrigger id="details-tax" className="w-full">
                <SelectValue placeholder={t('proposals.details.chooseTax', 'Choose a tax')} />
              </SelectTrigger>
              <SelectContent>
                {rates
                  .filter((rate) => !isNoTax(rates, rate.category))
                  .map((rate) => (
                    <SelectItem key={rate.category} value={rate.category}>
                      <RateText rate={rate} rates={rates} />
                    </SelectItem>
                  ))}
                {(rateOf(rates, NO_TAX)?.rate_bp ?? 0) === 0 && <SelectItem value={NO_TAX}>{t('inventory.tax.none', 'No tax')}</SelectItem>}
              </SelectContent>
            </Select>
            {proposal.tax_over && tax === '' && <p className="text-sm text-destructive">{t('proposals.problem.taxOver', 'Its sales tax can’t be used any more. Choose another tax in Details.')}</p>}
          </div>
        )}
        <Input
          id="details-deposit"
          dir="ltr"
          inputMode="decimal"
          label={t('proposals.details.deposit', 'Paid when a phase is accepted, %')}
          helperText={t('proposals.details.depositHint', 'The rest is paid when it is delivered. Each part gets its own invoice.')}
          value={deposit}
          onChange={(e) => setDeposit(e.target.value)}
        />
        <BilingualField
          id="details-payment"
          label={t('proposals.details.payment', 'How it is paid')}
          hint={t('proposals.details.paymentHint', 'Left empty, it is written from the share above.')}
          value={payment}
          onChange={setPayment}
          rows={2}
          maxLength={2000}
        />
        <BilingualField id="details-terms" label={t('proposals.details.terms', 'Terms of your own')} hint={t('proposals.details.termsHint', 'Printed after the terms every proposal has.')} value={terms} onChange={setTerms} rows={3} maxLength={5000} />
        <label className="flex items-start gap-2 text-sm">
          <Checkbox checked={signature} onCheckedChange={(v) => setSignature(v === true)} className="mt-0.5" data-testid="details-signature" />
          <span>
            {t('proposals.details.signature', 'Ask for a signature')}
            <span className="block text-muted-foreground">{t('proposals.details.signatureHint', 'The customer draws it on their page, as well as typing their name.')}</span>
          </span>
        </label>
        <div className="flex flex-col gap-1">
          <label htmlFor="details-notes" className="text-xs font-semibold text-foreground">
            {t('sales.form.notes', 'Notes for the team')}
          </label>
          <Textarea id="details-notes" dir="auto" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
          <p className="text-sm text-muted-foreground">{t('sales.form.notesHint', 'Never shown to the customer.')}</p>
        </div>
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} disabled={title.trim() === ''} onClick={() => void save()} data-testid="details-save">
            {t('sales.form.save', 'Save changes')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** A change to a proposal the customer accepted: a new draft with their deal and no options yet (PQ.23). */
export function ChangeRequestDialog({ proposal, onClose, onMade }: { proposal: Proposal; onClose: () => void; onMade: (draft: Proposal) => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [title, setTitle] = useState('');
  const [key] = useState(() => `web-${crypto.randomUUID()}`);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const start = async () => {
    setBusy(true);
    setProblem(null);
    try {
      onMade((await proposalDocumentsApi.create({ from_proposal_id: proposal.id, change_request: true, title: title.trim(), idempotency_key: key })).proposal);
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="proposal-change-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.change.title', 'Add a change to this proposal')}</DialogTitle>
          <DialogDescription>
            {t('proposals.change.hint', 'What was accepted stays as it is. The change is a proposal of its own, for the same customer and deal, and they accept it separately.')}
          </DialogDescription>
        </DialogHeader>
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            void start();
          }}
        >
          <Input id="change-title" dir="auto" maxLength={200} label={t('proposals.title', 'What it is for')} placeholder={t('proposals.change.example', 'Loyalty points')} value={title} onChange={(e) => setTitle(e.target.value)} />
          <Problem text={problem} />
          <DialogFooter>
            <Button type="button" variant="outline" disabled={busy} onClick={onClose}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={busy} disabled={title.trim() === ''} data-testid="change-start">
              {t('proposals.start.save', 'Start the proposal')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

export function SendProposalDialog({ proposal, onClose, onSent }: { proposal: Proposal; onClose: () => void; onSent: (sent: Sent, asked: boolean) => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const hasEmail = proposal.contact_email !== '';
  const [email, setEmail] = useState(hasEmail);
  const [stale, setStale] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const send = async () => {
    setBusy(true);
    setProblem(null);
    try {
      onSent(await proposalDocumentsApi.send(proposal.id, { email, confirmStale: stale }), email);
    } catch (e) {
      if (e instanceof ProposalsRequestError && e.code === 'stale_prices') {
        setStale(true);
      } else {
        setProblem(proposalsErrorText(e));
      }
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="proposal-send-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.send.title', 'Send the proposal')}</DialogTitle>
          <DialogDescription>
            {t('proposals.send.hint', '{customer} gets a page where they can read it, save it as a PDF, and accept or decline each phase. After this, its options and prices no longer change.', {
              customer: proposal.company_name ?? proposal.contact_name,
            })}
          </DialogDescription>
        </DialogHeader>
        <label className="flex items-start gap-2 text-sm">
          <Checkbox checked={email} disabled={!hasEmail} onCheckedChange={(v) => setEmail(v === true)} className="mt-0.5" data-testid="proposal-send-email" />
          <span>
            {hasEmail
              ? t('sales.send.email', 'Email it to {email}', { email: proposal.contact_email })
              : t('sales.send.noEmail', 'The customer has no email address: copy the link and send it yourself.')}
          </span>
        </label>
        {stale && (
          <Alert data-testid="proposal-stale">
            <AlertDescription>
              {t('proposals.send.stale', 'Some provider prices were checked more than 90 days ago. Check them in the price book first, or send it with the prices you have.')}
            </AlertDescription>
          </Alert>
        )}
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void send()} data-testid="proposal-send-confirm">
            <Icon name="send" />
            {stale ? t('proposals.send.anyway', 'Send it anyway') : email ? t('sales.send.sendEmail', 'Send') : t('sales.send.makeLink', 'Make the link')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

type Answer = 'accepted' | 'paper' | 'declined';

export function PhaseAnswerDialog({
  proposal,
  contract,
  phaseName,
  onClose,
  onSaved,
}: {
  proposal: Proposal;
  contract: ProposalContract;
  phaseName: string;
  onClose: () => void;
  onSaved: (proposal: Proposal, accepted: boolean) => void;
}) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [answer, setAnswer] = useState<Answer>('accepted');
  const [name, setName] = useState('');
  const [reason, setReason] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const answers: { id: Answer; label: string }[] = [
    { id: 'accepted', label: t('sales.answer.accepted', 'They accepted') },
    { id: 'paper', label: t('proposals.answer.paper', 'They signed on paper') },
    { id: 'declined', label: t('sales.answer.declined', 'They declined') },
  ];

  const save = async () => {
    const phaseId = contract.phase_id;
    if (phaseId === null) return;
    if (answer !== 'declined' && name.trim() === '') {
      setProblem(t('sales.answer.needName', 'Write the name of who accepted.'));
      return;
    }
    if (answer === 'paper' && file === null) {
      setProblem(t('proposals.answer.needScan', 'Add the scan of the signed copy.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const saved =
        answer === 'paper' && file !== null
          ? await proposalDocumentsApi.acceptOnPaper(proposal.id, phaseId, name.trim(), file)
          : await proposalDocumentsApi.decide(proposal.id, phaseId, answer === 'declined' ? { accepted: false, reason: reason.trim() } : { accepted: true, name: name.trim() });
      onSaved(saved, answer !== 'declined');
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="phase-answer-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.answer.title', 'Their answer about {phase}', { phase: phaseName })}</DialogTitle>
          <DialogDescription>
            {t('sales.answer.hint', 'For an answer {customer} gave by phone or in person. An answer given online is recorded on its own.', { customer: proposal.contact_name })}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-label={t('sales.answer.which', 'Their answer')}>
          {answers.map((a) => (
            <button
              key={a.id}
              type="button"
              role="radio"
              aria-checked={answer === a.id}
              onClick={() => setAnswer(a.id)}
              data-testid={`answer-${a.id}`}
              className={`min-h-12 rounded-md border px-3 text-sm font-medium focus-visible:outline-2 focus-visible:outline-ring ${
                answer === a.id ? 'border-primary bg-primary/5' : 'border-border hover:bg-muted'
              }`}
            >
              {a.label}
            </button>
          ))}
        </div>
        {answer === 'declined' ? (
          <div className="flex flex-col gap-1">
            <label htmlFor="phase-reason" className="text-xs font-semibold text-foreground">
              {t('sales.answer.reason', 'Why, if they said')}
            </label>
            <Textarea id="phase-reason" dir="auto" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </div>
        ) : (
          <Input
            id="phase-name"
            dir="auto"
            maxLength={200}
            label={answer === 'paper' ? t('proposals.answer.whoSigned', 'Who signed') : t('sales.answer.name', 'Who accepted')}
            value={name}
            onChange={(e) => setName(e.target.value)}
          />
        )}
        {answer === 'paper' && (
          <Input
            id="phase-scan"
            type="file"
            accept="application/pdf,image/jpeg,image/png"
            label={t('proposals.answer.scan', 'The signed copy')}
            helperText={t('proposals.answer.scanHint', 'A PDF, JPG or PNG of up to 20 MB.')}
            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          />
        )}
        <Problem text={problem} />
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void save()} data-testid="phase-answer-save">
            {t('sales.answer.save', 'Record the answer')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export function EvidenceDialog({ proposalId, contract, phaseName, onClose }: { proposalId: number; contract: ProposalContract; phaseName: string; onClose: () => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const dates = useDateDisplay();
  const [problem, setProblem] = useState<string | null>(null);
  const kept = useFetch(() => proposalDocumentsApi.evidence(proposalId, contract.phase_id ?? 0), [proposalId, contract.phase_id]);
  const e = (kept.data?.evidence ?? null) as { how?: string; name?: string; agreed?: string; accepted_at?: string; document_sha256?: string | null; signature?: unknown } | null;
  const facts: { label: string; value: React.ReactNode }[] =
    e === null
      ? []
      : [
          { label: e.how === 'paper' ? t('proposals.answer.whoSigned', 'Who signed') : t('sales.answer.name', 'Who accepted'), value: <UserText>{e.name ?? ''}</UserText> },
          { label: t('proposals.evidence.when', 'When'), value: e.accepted_at ? (dates.dateTime(e.accepted_at) ?? '') : '' },
          {
            label: t('proposals.evidence.how', 'How'),
            value:
              e.how === 'paper'
                ? t('proposals.evidence.paper', 'Signed on paper')
                : e.signature
                  ? t('proposals.evidence.signed', 'Online, with a drawn signature')
                  : t('proposals.evidence.online', 'Online, with their name typed'),
          },
          ...(e.agreed ? [{ label: t('proposals.evidence.agreed', 'What they ticked'), value: <UserText>{e.agreed}</UserText> }] : []),
        ];
  const sound = kept.data?.seal_valid === true && kept.data.content_unchanged !== false;

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="evidence-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.evidence.title', 'What was kept')}</DialogTitle>
          <DialogDescription>
            <UserText>{phaseName}</UserText>
          </DialogDescription>
        </DialogHeader>
        {kept.error ? (
          <Problem text={t('proposals.evidence.error', 'It could not be loaded.')} />
        ) : kept.data === null ? (
          <div className="h-24 animate-pulse rounded-lg bg-muted" aria-busy="true" />
        ) : e === null ? (
          <p className="text-sm">{t('proposals.evidence.none', 'The answer was recorded by someone on the team, with no paper or online record.')}</p>
        ) : (
          <>
            <dl className="divide-y divide-border text-sm">
              {facts.map((fact) => (
                <div key={fact.label} className="grid gap-1 py-2 sm:grid-cols-[10rem_1fr]">
                  <dt className="text-muted-foreground">{fact.label}</dt>
                  <dd>{fact.value}</dd>
                </div>
              ))}
            </dl>
            <Alert variant={sound ? 'default' : 'destructive'} data-testid="evidence-check">
              <AlertDescription>
                {sound
                  ? t('proposals.evidence.sound', 'Checked just now: this record and the phase are the same as when it was accepted.')
                  : kept.data.sealed
                    ? t('proposals.evidence.changed', 'This record or the phase has changed since it was accepted. Keep the PDF and ask your administrator to look into it.')
                    : t('proposals.evidence.unsealed', 'This record was kept without a seal, so a later change would not show.')}
              </AlertDescription>
            </Alert>
          </>
        )}
        <Problem text={problem} />
        <DialogFooter>
          {kept.data?.scan && (
            <Button
              variant="outline"
              onClick={() => {
                const fileName = kept.data?.scan?.filename ?? 'scan';
                proposalDocumentsApi
                  .scan(proposalId, contract.phase_id ?? 0)
                  .then((blob) => {
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = fileName;
                    a.click();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                  })
                  .catch((error: unknown) => setProblem(proposalsErrorText(error)));
              }}
            >
              <Icon name="download" />
              {t('proposals.evidence.scan', 'Save the signed copy')}
            </Button>
          )}
          <Button onClick={onClose}>{t('sales.link.done', 'Done')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
