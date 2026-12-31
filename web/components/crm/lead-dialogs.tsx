'use client';

/**
 * The lead's dialogs (design section 42 §5, CR.3-CR.5):
 *
 * - New lead / Change details: only a name is needed; you own it unless you
 *   choose someone else. A guessed value is typed in the workspace's
 *   currency (CU.1).
 * - Convert: one step makes the person, the company when there is a company
 *   name, and a deal unless you untick it. A contact with the same email or
 *   mobile can be chosen; left alone, Whity finds them or adds them.
 * - Not a fit: a few words on why.
 */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import {
  DEALS_WRITE,
  crmApi,
  type CrmLead,
  type CrmLeadRequest,
  type CrmPipeline,
  type LeadConversion,
} from '@/lib/crm/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { useDealPeople, useLocalName } from './deal-bits';
import { useCrmErrorText } from './use-crm-refusal';

const NONE = '__none';
const FIND = '__find';

/** Adds a lead, or changes an open one's details. */
export function LeadFormDialog({
  lead,
  onOpenChange,
  onSaved,
}: {
  lead?: CrmLead;
  onOpenChange: (open: boolean) => void;
  onSaved: (lead: CrmLead) => void;
}) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const workspaceCurrency = useWorkspaceCurrency();
  const people = useDealPeople();
  const currency = lead?.currency ?? workspaceCurrency;
  const [name, setName] = useState(lead?.name ?? '');
  const [company, setCompany] = useState(lead?.company_name ?? '');
  const [email, setEmail] = useState(lead?.email ?? '');
  const [mobile, setMobile] = useState(lead?.mobile ?? '');
  const [interest, setInterest] = useState(lead?.interest ?? '');
  const [value, setValue] = useState(lead && lead.estimated_value_minor > 0 ? toDecimalString(lead.estimated_value_minor, lead.currency) : '');
  const [ownerId, setOwnerId] = useState<number | null>(lead?.owner_profile_id ?? null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    setProblem(null);
    if (name.trim() === '') {
      setProblem(t('leads.form.needName', 'Give the lead a name.'));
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
    setBusy(true);
    try {
      const body: CrmLeadRequest = {
        name: name.trim(),
        company_name: company.trim(),
        email: email.trim(),
        mobile: mobile.trim(),
        interest: interest.trim(),
        estimated_value_minor: valueMinor,
        ...(lead ? {} : { currency }),
        ...(ownerId !== null || lead ? { owner_profile_id: ownerId } : {}),
      };
      onSaved(lead ? await crmApi.updateLead(lead.id, body) : await crmApi.createLead(body));
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="lead-form-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{lead ? t('leads.form.editTitle', 'Change the lead') : t('leads.form.newTitle', 'New lead')}</DialogTitle>
          <DialogDescription>
            {lead
              ? t('leads.form.editHint', 'Its details and who follows it up.')
              : t('leads.form.newHint', 'Only a name is needed. It stays out of Contacts until you convert it.')}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <Input id="lead-name" label={t('leads.form.name', 'Name')} value={name} onChange={(e) => setName(e.target.value)} maxLength={200} required data-testid="lead-name" />
          <Input id="lead-company" label={t('leads.form.company', 'Company (optional)')} value={company} onChange={(e) => setCompany(e.target.value)} maxLength={200} />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input id="lead-email" type="email" dir="ltr" label={t('leads.form.email', 'Email')} value={email} onChange={(e) => setEmail(e.target.value)} maxLength={320} data-testid="lead-email" />
            <Input id="lead-mobile" type="tel" dir="ltr" label={t('leads.form.mobile', 'Mobile')} value={mobile} onChange={(e) => setMobile(e.target.value)} maxLength={40} data-testid="lead-mobile" />
          </div>
          <div className="flex flex-col gap-1">
            <label htmlFor="lead-interest" className="text-xs font-semibold text-foreground">
              {t('leads.form.interest', 'What are they interested in?')}
            </label>
            <Textarea id="lead-interest" value={interest} onChange={(e) => setInterest(e.target.value)} maxLength={1000} rows={2} data-testid="lead-interest" />
          </div>
          <div className="flex flex-col gap-1">
            <label htmlFor="lead-value" className="text-xs font-semibold text-foreground">
              {t('leads.form.value', 'What it might be worth (optional)')}
            </label>
            <MoneyInput id="lead-value" currency={currency} value={value} onValueChange={setValue} />
          </div>
          <div className="flex flex-col gap-1">
            <label htmlFor="lead-owner" className="text-xs font-semibold text-foreground">
              {t('leads.form.owner', 'Who follows it up')}
            </label>
            <Select value={ownerId !== null ? String(ownerId) : NONE} onValueChange={(v) => setOwnerId(v === NONE ? null : Number(v))}>
              <SelectTrigger id="lead-owner" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={NONE}>{lead ? t('deals.form.noOwner', 'No owner') : t('deals.form.ownerMe', 'Me')}</SelectItem>
                {(people.data ?? []).map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {p.display_name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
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
          <Button onClick={() => void save()} loading={busy} data-testid="lead-save">
            {lead ? t('deals.form.save', 'Save changes') : t('leads.form.add', 'Add the lead')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Convert: the person, the company and (unless unticked) a deal, in one step. */
export function ConvertLeadDialog({
  lead,
  pipelines,
  onOpenChange,
  onDone,
}: {
  lead: CrmLead;
  pipelines: CrmPipeline[];
  onOpenChange: (open: boolean) => void;
  onDone: (result: LeadConversion) => void;
}) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const localName = useLocalName();
  const { has } = useCapabilities();
  const canDeal = has(DEALS_WRITE);
  const matches = (lead.duplicates ?? []).filter((d) => d.type === 'contact');
  const [contact, setContact] = useState<string>(FIND);
  const [makeDeal, setMakeDeal] = useState(canDeal);
  const [title, setTitle] = useState(lead.interest !== '' ? lead.interest.slice(0, 200) : lead.name);
  const fallback = pipelines.find((p) => p.is_default) ?? pipelines[0];
  const [pipelineId, setPipelineId] = useState<number | null>(fallback?.id ?? null);
  const [value, setValue] = useState(lead.estimated_value_minor > 0 ? toDecimalString(lead.estimated_value_minor, lead.currency) : '');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const convert = async () => {
    setProblem(null);
    let valueMinor = 0;
    if (makeDeal && value.trim() !== '') {
      try {
        valueMinor = parseMoney(value, lead.currency);
      } catch {
        setProblem(t('deals.form.badValue', 'The value doesn’t look right. Type it like 4800 or 4800.50.'));
        return;
      }
    }
    if (makeDeal && title.trim() === '') {
      setProblem(t('deals.form.needTitle', 'Give the deal a title, such as "Wedding catering".'));
      return;
    }
    setBusy(true);
    try {
      onDone(
        await crmApi.convertLead(lead.id, {
          ...(contact !== FIND ? { contact_id: Number(contact) } : {}),
          create_deal: makeDeal,
          ...(makeDeal ? { deal: { title: title.trim(), value_minor: valueMinor, currency: lead.currency, pipeline_id: pipelineId } } : {}),
        })
      );
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="lead-convert-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{t('leads.convert.title', 'Convert {name}', { name: lead.name })}</DialogTitle>
          <DialogDescription>
            {t('leads.convert.hint', 'They become a contact, with their company if they gave one. Their notes and calls move along with them.')}
          </DialogDescription>
        </DialogHeader>

        <fieldset className="space-y-2">
          <legend className="mb-1 text-sm font-medium">{t('leads.convert.person', 'The contact')}</legend>
          <label className="flex min-h-10 items-center gap-2 text-sm">
            <input type="radio" name="lead-contact" className="size-4 accent-primary" checked={contact === FIND} onChange={() => setContact(FIND)} />
            {t('leads.convert.find', 'Find them by email or mobile, or add them as a new contact')}
          </label>
          {matches.map((m) => (
            <label key={m.id} className="flex min-h-10 items-center gap-2 text-sm">
              <input
                type="radio"
                name="lead-contact"
                className="size-4 accent-primary"
                checked={contact === String(m.id)}
                onChange={() => setContact(String(m.id))}
                data-testid={`lead-convert-contact-${m.id}`}
              />
              <span>
                {t('leads.convert.use', 'Use')} <UserText className="font-medium">{m.name}</UserText>
              </span>
            </label>
          ))}
          {lead.company_name !== '' && (
            <p className="text-sm text-muted-foreground">
              {t('leads.convert.company', 'Company: {company}, found by name or added.', { company: lead.company_name })}
            </p>
          )}
        </fieldset>

        {canDeal && (
          <div className="space-y-4 rounded-lg border border-border p-4">
            <label className="flex min-h-10 items-center gap-2 text-sm font-medium">
              <input type="checkbox" className="size-4 accent-primary" checked={makeDeal} onChange={(e) => setMakeDeal(e.target.checked)} data-testid="lead-convert-deal" />
              {t('leads.convert.makeDeal', 'Add a deal too')}
            </label>
            {makeDeal && (
              <>
                <Input id="lead-convert-title" label={t('deals.form.title', 'What are you selling?')} value={title} onChange={(e) => setTitle(e.target.value)} maxLength={200} />
                {pipelines.length > 1 && (
                  <div className="flex flex-col gap-1">
                    <label htmlFor="lead-convert-pipeline" className="text-xs font-semibold text-foreground">
                      {t('deals.form.pipeline', 'Pipeline')}
                    </label>
                    <Select value={pipelineId !== null ? String(pipelineId) : undefined} onValueChange={(v) => setPipelineId(Number(v))}>
                      <SelectTrigger id="lead-convert-pipeline" className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        {pipelines.map((p) => (
                          <SelectItem key={p.id} value={String(p.id)}>
                            {localName(p.names, p.name)}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                )}
                <div className="flex flex-col gap-1">
                  <label htmlFor="lead-convert-value" className="text-xs font-semibold text-foreground">
                    {t('deals.form.value', 'Value')}
                  </label>
                  <MoneyInput id="lead-convert-value" currency={lead.currency} value={value} onValueChange={setValue} />
                </div>
              </>
            )}
          </div>
        )}

        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void convert()} loading={busy} data-testid="lead-convert-confirm">
            {makeDeal ? t('leads.convert.confirmDeal', 'Convert and add the deal') : t('leads.convert.confirm', 'Convert')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Not a fit: a few words on why. */
export function DisqualifyLeadDialog({ lead, onOpenChange, onDone }: { lead: CrmLead; onOpenChange: (open: boolean) => void; onDone: (lead: CrmLead) => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const close = async () => {
    setProblem(null);
    if (reason.trim() === '') {
      setProblem(t('leads.notFit.needReason', 'Say in a few words why it is not a fit.'));
      return;
    }
    setBusy(true);
    try {
      onDone(await crmApi.disqualifyLead(lead.id, reason.trim()));
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="lead-notfit-dialog">
        <DialogHeader>
          <DialogTitle>{t('leads.notFit.title', 'Mark {name} not a fit', { name: lead.name })}</DialogTitle>
          <DialogDescription>{t('leads.notFit.hint', 'The lead leaves the open list. It is kept, with your reason.')}</DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-1">
          <label htmlFor="lead-notfit-reason" className="text-xs font-semibold text-foreground">
            {t('leads.notFit.reason', 'Why not?')}
          </label>
          <Textarea id="lead-notfit-reason" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} rows={2} data-testid="lead-notfit-reason" />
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
          <Button onClick={() => void close()} loading={busy} data-testid="lead-notfit-confirm">
            {t('leads.notFit.confirm', 'Mark not a fit')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
