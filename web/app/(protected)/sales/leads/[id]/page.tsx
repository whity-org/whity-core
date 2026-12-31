'use client';

/**
 * /sales/leads/[id] (design section 42 §5, CR.3-CR.5): one lead, on section
 * 21's record page until the brand team's card arrives.
 *
 * - Header: the name, company and status. While open, Convert is the main
 *   button; Not a fit and Change details are outline.
 * - A possible duplicate (a contact or another open lead with the same email
 *   or mobile) is named with a link. Nothing is merged on its own.
 * - Facts: how to reach them, what they asked about, what it might be worth,
 *   where it came from, the owner.
 * - Activity: the composer and timeline, as on a deal. A logged call, email
 *   or meeting marks a new lead contacted.
 * - Once converted: links to the contact and the deal it became.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { DealActivity } from '@/components/crm/deal-activity';
import { DealOwner, LeadStatusBadge, useSourceLabel } from '@/components/crm/deal-bits';
import { ConvertLeadDialog, DisqualifyLeadDialog, LeadFormDialog } from '@/components/crm/lead-dialogs';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { DEALS_READ, LEADS_READ, LEADS_WRITE, crmApi, type CrmLead, type LeadStatus } from '@/lib/crm/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';

type Open = 'edit' | 'convert' | 'notfit' | null;

export default function LeadPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const lead = useFetch(() => crmApi.lead(id), [id]);

  if (!accessLoading && !has(LEADS_READ)) {
    return <NoAccess area={t('leads.area', 'leads')} permission={LEADS_READ} />;
  }
  if (lead.error) {
    return (
      <LoadProblem
        forbidden={lead.forbidden}
        message={t('leads.error.one', 'This lead could not be loaded. It may not be yours to see.')}
        onRetry={lead.refetch}
        area={t('leads.area', 'leads')}
      />
    );
  }
  if (lead.data === null) {
    return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  return <LeadRecord lead={lead.data} onChanged={lead.refetch} />;
}

function LeadRecord({ lead, onChanged }: { lead: CrmLead; onChanged: () => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const sourceLabel = useSourceLabel();
  const { has } = useCapabilities();
  const canWrite = has(LEADS_WRITE);
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const pipelines = useFetch(() => (has(DEALS_READ) ? crmApi.pipelines() : Promise.resolve([])), []);
  const status = lead.status as LeadStatus;
  const isOpen = status === 'new' || status === 'contacted';
  const duplicates = lead.duplicates ?? [];

  const markContacted = async () => {
    setBusy(true);
    setProblem(null);
    try {
      await crmApi.updateLead(lead.id, { status: 'contacted' });
      onChanged();
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('sales.tab.leads', 'Leads'), href: '/sales/leads' },
              { label: lead.name },
            ]}
          />
        }
        title={lead.name}
        description={lead.company_name !== '' ? lead.company_name : undefined}
        action={
          canWrite && isOpen ? (
            <div className="flex flex-wrap items-center gap-2">
              <Button variant="outline" onClick={() => setOpen('edit')} data-testid="lead-edit">
                <Icon name="edit" />
                {t('deals.edit', 'Change details')}
              </Button>
              <Button variant="outline" onClick={() => setOpen('notfit')} data-testid="lead-notfit">
                {t('leads.notFit.action', 'Not a fit')}
              </Button>
              <Button onClick={() => setOpen('convert')} data-testid="lead-convert">
                <Icon name="check" />
                {t('leads.convert.action', 'Convert')}
              </Button>
            </div>
          ) : undefined
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <LeadStatusBadge status={status} />
        {status === 'new' && canWrite && (
          <Button variant="outline" size="sm" onClick={() => void markContacted()} loading={busy} data-testid="lead-contacted">
            {t('leads.markContacted', 'Mark contacted')}
          </Button>
        )}
        {status === 'disqualified' && lead.disqualify_reason !== '' && <UserText className="text-sm">{lead.disqualify_reason}</UserText>}
      </div>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {status === 'converted' && (
        <Alert data-testid="lead-converted">
          <AlertDescription>
            <span>{t('leads.convertedOn', 'Converted on {date}.', { date: dates.date(lead.converted_at ?? lead.updated_at) ?? '' })}</span>{' '}
            {lead.contact_id !== null && (
              <Link href={`/contacts/${lead.contact_id}`} className="text-link underline-offset-4 hover:underline">
                {t('leads.openContact', 'Open the contact')}
              </Link>
            )}
            {lead.deal_id !== null && (
              <>
                {' · '}
                <Link href={`/sales/deals/${lead.deal_id}`} className="text-link underline-offset-4 hover:underline">
                  {t('leads.openDeal', 'Open the deal')}
                </Link>
              </>
            )}
          </AlertDescription>
        </Alert>
      )}

      {isOpen && duplicates.length > 0 && (
        <Alert data-testid="lead-duplicates">
          <AlertDescription>
            <p className="font-medium">{t('leads.duplicates', 'This may be someone you already have:')}</p>
            <ul className="mt-1 space-y-1">
              {duplicates.map((d) => (
                <li key={`${d.type}-${d.id}`}>
                  <Link href={d.type === 'contact' ? `/contacts/${d.id}` : `/sales/leads/${d.id}`} className="text-link underline-offset-4 hover:underline">
                    <UserText>{d.name}</UserText>
                  </Link>{' '}
                  <span className="text-sm text-muted-foreground">
                    {t('leads.dup.why', '{what}, {match}', {
                      what: d.type === 'contact' ? t('leads.dup.contact', 'a contact') : t('leads.dup.lead', 'another lead'),
                      match: d.match === 'email' ? t('leads.dup.email', 'same email') : t('leads.dup.mobile', 'same mobile'),
                    })}
                  </span>
                </li>
              ))}
            </ul>
          </AlertDescription>
        </Alert>
      )}

      <dl className="grid grid-cols-1 gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-3" data-testid="lead-facts">
        <Fact label={t('leads.form.email', 'Email')}>
          {lead.email !== '' ? (
            <a href={`mailto:${lead.email}`} dir="ltr" className="text-link underline-offset-4 hover:underline">
              {lead.email}
            </a>
          ) : (
            <span className="text-muted-foreground">–</span>
          )}
        </Fact>
        <Fact label={t('leads.form.mobile', 'Mobile')}>
          {lead.mobile !== '' ? (
            <a href={`tel:${lead.mobile}`} dir="ltr" className="font-mono text-link underline-offset-4 hover:underline">
              {lead.mobile}
            </a>
          ) : (
            <span className="text-muted-foreground">–</span>
          )}
        </Fact>
        <Fact label={t('leads.column.value', 'Might be worth')}>
          {lead.estimated_value_minor > 0 ? <Money minor={lead.estimated_value_minor} currency={lead.currency} /> : <span className="text-muted-foreground">–</span>}
        </Fact>
        <Fact label={t('leads.column.interest', 'Interested in')} wide>
          {lead.interest !== '' ? <UserText className="whitespace-pre-line">{lead.interest}</UserText> : <span className="text-muted-foreground">{t('leads.noInterest', 'Not said')}</span>}
        </Fact>
        <Fact label={t('deals.sourceLabel', 'Where it came from')}>{sourceLabel(lead.source)}</Fact>
        <Fact label={t('deals.column.owner', 'Owner')}>
          <DealOwner name={lead.owner_name} personId={lead.owner_profile_id} />
        </Fact>
        <Fact label={t('deals.added', 'Added')}>{dates.date(lead.created_at) ?? ''}</Fact>
      </dl>

      <section className="space-y-3">
        <h2 className="font-semibold">{t('deals.tab.activity', 'Activity')}</h2>
        {/* Convert is this page's one filled button, so the composer's Save is outline. */}
        <DealActivity subject="lead" id={lead.id} primary={false} readOnly={!isOpen} />
      </section>

      {open === 'edit' && (
        <LeadFormDialog
          lead={lead}
          onOpenChange={(o) => !o && setOpen(null)}
          onSaved={() => {
            setOpen(null);
            toast.addToast(t('deals.saved', 'Saved.'), 'success');
            onChanged();
          }}
        />
      )}
      {open === 'convert' && (
        <ConvertLeadDialog
          lead={lead}
          pipelines={pipelines.data ?? []}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={(result) => {
            setOpen(null);
            toast.addToast(t('leads.convertedToast', 'Converted.'), 'success');
            router.push(result.deal_id !== null ? `/sales/deals/${result.deal_id}` : `/contacts/${result.contact_id}`);
          }}
        />
      )}
      {open === 'notfit' && (
        <DisqualifyLeadDialog
          lead={lead}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={() => {
            setOpen(null);
            toast.addToast(t('leads.notFitToast', 'Marked not a fit.'), 'success');
            onChanged();
          }}
        />
      )}
    </div>
  );
}

function Fact({ label, children, wide = false }: { label: string; children: React.ReactNode; wide?: boolean }) {
  return (
    <div className={wide ? 'space-y-1 sm:col-span-2' : 'space-y-1'}>
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="font-medium">{children}</dd>
    </div>
  );
}
