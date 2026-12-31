'use client';

/**
 * The deal's dialogs (design section 42 §6.2-§6.3, CR.9, CR.12):
 *
 * - New deal / Change details: only a title is needed. The pipeline's first
 *   stage, the pipeline's or the workspace's currency, and you as the owner
 *   fill in when left alone. A person's company is where they work.
 * - Won: confirm the value, which may have changed.
 * - Lost: one of the workspace's reasons, and a note if it helps.
 */

import { useMemo, useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { contactsApi } from '@/lib/contacts/api';
import { crmApi, type CrmDeal, type CrmDealRequest, type CrmPipeline } from '@/lib/crm/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { isoDay, useDealPeople, useLocalName } from './deal-bits';
import { useCrmErrorText } from './use-crm-refusal';

const NONE = '__none';

/** Adds a deal, or changes an open one's details. */
export function DealFormDialog({
  deal,
  pipelines,
  defaultPipelineId,
  onOpenChange,
  onSaved,
}: {
  deal?: CrmDeal;
  pipelines: CrmPipeline[];
  defaultPipelineId?: number | null;
  onOpenChange: (open: boolean) => void;
  onSaved: (deal: CrmDeal) => void;
}) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const name = useLocalName();
  const workspaceCurrency = useWorkspaceCurrency();
  const people = useDealPeople();
  const contacts = useFetch(() => contactsApi.list({ perPage: 200 }), []);
  const fallbackPipeline = pipelines.find((p) => p.is_default) ?? pipelines[0];
  const [title, setTitle] = useState(deal?.title ?? '');
  const [pipelineId, setPipelineId] = useState<number | null>(deal?.pipeline_id ?? defaultPipelineId ?? fallbackPipeline?.id ?? null);
  const pipeline = pipelines.find((p) => p.id === pipelineId) ?? fallbackPipeline;
  const [stageId, setStageId] = useState<number | null>(deal?.stage_id ?? null);
  const currency = deal?.currency ?? pipeline?.currency ?? workspaceCurrency;
  const [value, setValue] = useState(deal && deal.value_minor > 0 ? toDecimalString(deal.value_minor, deal.currency) : '');
  const [close, setClose] = useState<string | null>(deal?.expected_close_on ?? null);
  const [contactId, setContactId] = useState<number | null>(deal?.contact_id ?? null);
  const [ownerId, setOwnerId] = useState<number | null>(deal?.owner_profile_id ?? null);
  const [probability, setProbability] = useState(deal?.probability_set ? String(deal.probability) : '');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const contactList = useMemo(() => (contacts.data?.data ?? []).filter((c) => !c.archived), [contacts.data]);

  const save = async () => {
    setProblem(null);
    if (title.trim() === '') {
      setProblem(t('deals.form.needTitle', 'Give the deal a title, such as "Wedding catering".'));
      return;
    }
    let valueMinor = 0;
    if (value.trim() !== '') {
      try {
        valueMinor = parseMoney(value, currency);
      } catch {
        setProblem(t('deals.form.badValue', 'The value doesn’t look right. Type it like 4800 or 4800.50.'));
        return;
      }
    }
    let chance: number | null = null;
    if (probability.trim() !== '') {
      chance = Number(probability.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/%/g, '').trim());
      if (!Number.isInteger(chance) || chance < 0 || chance > 100) {
        setProblem(t('deals.form.badChance', 'The chance is a whole percentage from 0 to 100, or empty to follow the stage.'));
        return;
      }
    }
    setBusy(true);
    try {
      const body: CrmDealRequest = {
        title: title.trim(),
        value_minor: valueMinor,
        expected_close_on: close,
        contact_id: contactId,
        probability: chance,
        ...(ownerId !== null ? { owner_profile_id: ownerId } : {}),
      };
      const saved = deal
        ? await crmApi.update(deal.id, { ...body, ...(deal.contact_id !== contactId ? { company_id: null } : {}) })
        : await crmApi.create({ ...body, pipeline_id: pipelineId, stage_id: stageId });
      onSaved(saved);
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="deal-form-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{deal ? t('deals.form.editTitle', 'Change the deal') : t('deals.form.newTitle', 'New deal')}</DialogTitle>
          <DialogDescription>
            {deal
              ? t('deals.form.editHint', 'Its stage changes from the deal’s header; its people and details here.')
              : t('deals.form.newHint', 'Only a title is needed. It starts in the first stage, owned by you.')}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <Input
            id="deal-title"
            label={t('deals.form.title', 'What are you selling?')}
            value={title}
            onChange={(e) => setTitle(e.target.value)}
            maxLength={200}
            required
            data-testid="deal-title"
          />
          {!deal && pipelines.length > 1 && (
            <div className="flex flex-col gap-1">
              <label htmlFor="deal-pipeline" className="text-xs font-semibold text-foreground">
                {t('deals.form.pipeline', 'Pipeline')}
              </label>
              <Select
                value={pipelineId !== null ? String(pipelineId) : undefined}
                onValueChange={(v) => {
                  setPipelineId(Number(v));
                  setStageId(null);
                }}
              >
                <SelectTrigger id="deal-pipeline" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {pipelines.map((p) => (
                    <SelectItem key={p.id} value={String(p.id)}>
                      {name(p.names, p.name)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          {!deal && pipeline && (
            <div className="flex flex-col gap-1">
              <label htmlFor="deal-stage" className="text-xs font-semibold text-foreground">
                {t('deals.form.stage', 'Stage')}
              </label>
              <Select value={String(stageId ?? pipeline.stages[0]?.id ?? '')} onValueChange={(v) => setStageId(Number(v))}>
                <SelectTrigger id="deal-stage" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {pipeline.stages.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {name(s.names, s.name)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          <div className="flex flex-col gap-1">
            <label htmlFor="deal-value" className="text-xs font-semibold text-foreground">
              {t('deals.form.value', 'Value')}
            </label>
            <MoneyInput id="deal-value" currency={currency} value={value} onValueChange={setValue} data-testid="deal-value" />
          </div>
          <div className="flex flex-col gap-1">
            <label htmlFor="deal-contact" className="text-xs font-semibold text-foreground">
              {t('deals.form.contact', 'Customer: a person or a company')}
            </label>
            <Select value={contactId !== null ? String(contactId) : NONE} onValueChange={(v) => setContactId(v === NONE ? null : Number(v))}>
              <SelectTrigger id="deal-contact" data-testid="deal-contact" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={NONE}>{t('deals.form.noContact', 'Not chosen yet')}</SelectItem>
                {contactList.map((c) => (
                  <SelectItem key={c.id} value={String(c.id)}>
                    {c.company_name ? `${c.name} · ${c.company_name}` : c.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <DatePicker
            label={t('deals.form.close', 'Expected to close')}
            value={close ?? undefined}
            onChange={(d) => setClose(d ? isoDay(d) : null)}
          />
          <div className="flex flex-col gap-1">
            <label htmlFor="deal-owner" className="text-xs font-semibold text-foreground">
              {t('deals.form.owner', 'Owner')}
            </label>
            <Select value={ownerId !== null ? String(ownerId) : NONE} onValueChange={(v) => setOwnerId(v === NONE ? null : Number(v))}>
              <SelectTrigger id="deal-owner" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={NONE}>{deal ? t('deals.form.noOwner', 'No owner') : t('deals.form.ownerMe', 'Me')}</SelectItem>
                {(people.data ?? []).map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {p.display_name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <Input
            id="deal-chance"
            dir="ltr"
            inputMode="numeric"
            label={t('deals.form.chance', 'Chance it is won, %')}
            helperText={t('deals.form.chanceHint', 'Leave it empty to use the stage’s.')}
            value={probability}
            onChange={(e) => setProbability(e.target.value)}
          />
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="deal-save">
            {deal ? t('deals.form.save', 'Save changes') : t('deals.form.add', 'Add the deal')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Mark won: the final value, which may have changed since. */
export function WinDialog({ deal, onOpenChange, onDone }: { deal: CrmDeal; onOpenChange: (open: boolean) => void; onDone: (deal: CrmDeal) => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const [value, setValue] = useState(toDecimalString(deal.value_minor, deal.currency));
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const win = async () => {
    setProblem(null);
    let minor: number;
    try {
      minor = value.trim() === '' ? 0 : parseMoney(value, deal.currency);
    } catch {
      setProblem(t('deals.form.badValue', 'The value doesn’t look right. Type it like 4800 or 4800.50.'));
      return;
    }
    setBusy(true);
    try {
      onDone(await crmApi.win(deal.id, minor));
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="deal-win-dialog">
        <DialogHeader>
          <DialogTitle>{t('deals.win.title', 'Mark “{title}” won', { title: deal.title })}</DialogTitle>
          <DialogDescription>{t('deals.win.hint', 'Check the final value. You can reopen the deal later if this was a mistake.')}</DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-1">
          <label htmlFor="deal-win-value" className="text-xs font-semibold text-foreground">
            {t('deals.win.value', 'Final value')}
          </label>
          <MoneyInput id="deal-win-value" currency={deal.currency} value={value} onValueChange={setValue} />
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void win()} loading={busy} data-testid="deal-win-confirm">
            <Icon name="check" />
            {t('deals.win.confirm', 'Mark won')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Mark lost: a reason from the workspace's list (CR.12), and a note. */
export function LoseDialog({ deal, onOpenChange, onDone }: { deal: CrmDeal; onOpenChange: (open: boolean) => void; onDone: (deal: CrmDeal) => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const name = useLocalName();
  const reasons = useFetch(() => crmApi.lostReasons(), []);
  const [reasonId, setReasonId] = useState<number | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const lose = async () => {
    setProblem(null);
    if (reasonId === null) {
      setProblem(t('deals.lose.needReason', 'Choose why it was lost.'));
      return;
    }
    setBusy(true);
    try {
      onDone(await crmApi.lose(deal.id, reasonId, note.trim()));
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="deal-lose-dialog">
        <DialogHeader>
          <DialogTitle>{t('deals.lose.title', 'Mark “{title}” lost', { title: deal.title })}</DialogTitle>
          <DialogDescription>{t('deals.lose.hint', 'The reason goes into your pipeline reports. You can reopen the deal later.')}</DialogDescription>
        </DialogHeader>
        <fieldset className="space-y-2">
          <legend className="mb-1 text-sm font-medium">{t('deals.lose.reason', 'Why was it lost?')}</legend>
          {(reasons.data ?? []).map((r) => (
            <label key={r.id} className="flex min-h-10 items-center gap-2 text-sm">
              <input
                type="radio"
                name="deal-lost-reason"
                className="size-4 accent-primary"
                checked={reasonId === r.id}
                onChange={() => setReasonId(r.id)}
                data-testid={`deal-lost-reason-${r.id}`}
              />
              {name(r.names, r.name)}
            </label>
          ))}
        </fieldset>
        <div className="flex flex-col gap-1">
          <label htmlFor="deal-lose-note" className="text-xs font-semibold text-foreground">
            {t('deals.lose.note', 'What happened? (optional)')}
          </label>
          <Textarea id="deal-lose-note" value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} rows={3} />
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void lose()} loading={busy} data-testid="deal-lose-confirm">
            {t('deals.lose.confirm', 'Mark lost')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
