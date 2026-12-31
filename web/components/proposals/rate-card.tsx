'use client';

/**
 * A catalog's hourly rate (WHIT-1481, design section 44 §7.3, PQ.12): what an
 * hour costs in new proposals, who approved it and when, and the rates before
 * it. A person with `proposals:rates` types and approves a new one; proposals
 * already sent keep theirs. People who may also read the books can work it out
 * from costs and hours on its own page, where a suggested rate waits too.
 */

import { useState } from 'react';
import Link from 'next/link';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { ACCOUNTING_READ } from '@/lib/accounting/api';
import { type ProposalCatalog } from '@/lib/proposals/api';
import { PROPOSALS_RATES, proposalDocumentsApi, type ProposalRate } from '@/lib/proposals/documents';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

export function RateCard({ catalog }: { catalog: ProposalCatalog }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const toast = useToast();
  const { has } = useCapabilities();
  const rates = useFetch(() => proposalDocumentsApi.rates(catalog.id), [catalog.id]);
  const [changing, setChanging] = useState(false);
  const current = rates.data?.current ?? null;
  const earlier = (rates.data?.history ?? []).filter((r) => r.id !== current?.id);
  const approved = (rate: ProposalRate) =>
    rate.approved_by_name
      ? t('proposals.rate.approved', 'Approved by {name} on {date}', { name: rate.approved_by_name, date: dates.date(rate.approved_at) ?? '' })
      : t('proposals.rate.approvedOn', 'Approved on {date}', { date: dates.date(rate.approved_at) ?? '' });

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="catalog-rate">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-lg font-semibold">{t('proposals.rate.title', 'Hourly rate')}</h2>
          <p className="text-sm text-muted-foreground">{t('proposals.rate.hint', 'What an hour costs the customer. New proposals use it; ones already sent keep theirs.')}</p>
        </div>
        {has(PROPOSALS_RATES) && rates.data !== null && (
          <div className="flex flex-wrap gap-2">
            {has(ACCOUNTING_READ) && (
              <Button variant="outline" size="sm" asChild data-testid="rate-work-out">
                <Link href={`/sales/settings/rates/${catalog.id}`}>{t('proposals.rate.workOut', 'Work it out')}</Link>
              </Button>
            )}
            <Button variant="outline" size="sm" onClick={() => setChanging(true)} data-testid="rate-change">
              {current ? t('proposals.rate.change', 'Change the rate') : t('proposals.rate.set', 'Set the rate')}
            </Button>
          </div>
        )}
      </div>
      {rates.error ? (
        <Alert variant="destructive">
          <AlertDescription>{t('proposals.rate.error', 'The hourly rate could not be loaded.')}</AlertDescription>
        </Alert>
      ) : rates.data === null ? (
        <div className="h-10 animate-pulse rounded-md bg-muted" aria-busy="true" />
      ) : current === null ? (
        <p className="text-sm">{t('proposals.rate.none', 'Not set yet. A proposal with options priced by the hour can’t go out without it.')}</p>
      ) : (
        <div>
          <p className="text-xl font-semibold">
            <Money minor={current.rate_minor} currency={current.currency} />
          </p>
          <p className="text-sm text-muted-foreground">
            {approved(current)}
            {current.note !== '' && (
              <>
                {' · '}
                <UserText>{current.note}</UserText>
              </>
            )}
          </p>
        </div>
      )}
      {rates.data?.proposed && has(PROPOSALS_RATES) && has(ACCOUNTING_READ) && (
        <p className="rounded-md border border-dashed border-input p-3 text-sm" data-testid="rate-suggested">
          {t('proposals.rate.suggestedHere', 'A new rate is suggested from the latest costs and hours.')}{' '}
          <Link href={`/sales/settings/rates/${catalog.id}`} className="font-medium text-link hover:underline">
            {t('proposals.rate.lookAtIt', 'Look at it')}
          </Link>
        </p>
      )}
      {earlier.length > 0 && (
        <Collapsible>
          <CollapsibleTrigger asChild>
            <Button variant="ghost" size="sm">
              {t('proposals.rate.earlier', 'Earlier rates')}
            </Button>
          </CollapsibleTrigger>
          <CollapsibleContent>
            <ul className="divide-y divide-border text-sm">
              {earlier.map((rate) => (
                <li key={rate.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 py-2">
                  <Money minor={rate.rate_minor} currency={rate.currency} />
                  <span className="text-muted-foreground">{approved(rate)}</span>
                </li>
              ))}
            </ul>
          </CollapsibleContent>
        </Collapsible>
      )}
      {changing && (
        <RateDialog
          catalog={catalog}
          current={current}
          onClose={() => setChanging(false)}
          onSaved={() => {
            setChanging(false);
            toast.addToast(t('proposals.rate.saved', 'Approved. New proposals use it.'), 'success');
            void rates.refetchSilent();
          }}
        />
      )}
    </section>
  );
}

function RateDialog({ catalog, current, onClose, onSaved }: { catalog: ProposalCatalog; current: ProposalRate | null; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [rate, setRate] = useState(current ? toDecimalString(current.rate_minor, catalog.currency) : '');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    let minor: number | null = null;
    try {
      minor = parseMoney(rate, catalog.currency);
    } catch {
      minor = null;
    }
    if (minor === null || minor <= 0) {
      setProblem(t('proposals.rate.invalid', 'Write what an hour costs.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await proposalDocumentsApi.approveRate(catalog.id, { rate_minor: minor, note: note.trim() });
      onSaved();
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="rate-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.rate.title', 'Hourly rate')}</DialogTitle>
          <DialogDescription>{t('proposals.rate.dialogHint', 'Drafts keep their rate until someone moves them to this one.')}</DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-1">
          <label htmlFor="rate-amount" className="text-xs font-semibold text-foreground">
            {t('proposals.rate.amount', 'An hour costs')}
          </label>
          <MoneyInput id="rate-amount" currency={catalog.currency} value={rate} onValueChange={setRate} />
        </div>
        <Input
          id="rate-note"
          dir="auto"
          maxLength={500}
          label={t('proposals.rate.note', 'Where it comes from')}
          placeholder={t('proposals.rate.noteExample', 'Costs of the last six months and a 40% margin')}
          value={note}
          onChange={(e) => setNote(e.target.value)}
        />
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void save()} data-testid="rate-save">
            {t('proposals.rate.approve', 'Approve this rate')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
