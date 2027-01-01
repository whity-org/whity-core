'use client';

/**
 * /sales/deals/[id] (design section 42 §7.4, CR.21): one deal, on section
 * 21's record page until the brand team's card arrives.
 *
 * - Header: the title, its number and customer, the stage stepper (click a
 *   stage to move there, with Undo), and the facts that matter: value in its
 *   own currency, chance (the stage's unless set), weighted value, expected
 *   close, owner. Won and Lost are outline buttons; a closed deal offers
 *   Reopen. Hiding a deal made by mistake is in ⋯.
 * - Details: the customer, the company, the people on the deal with their
 *   roles, where it came from.
 * - Activity (first): the composer, next steps and the timeline, stage
 *   changes included (WHIT-1456).
 * - Quotes and Invoices, for readers who may see them, and the "Quote
 *   accepted: mark as won?" banner while the deal is open.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { DealFormDialog, LoseDialog, WinDialog } from '@/components/crm/deal-dialogs';
import { DealOwner, DealStatusBadge, Percent, useLocalName } from '@/components/crm/deal-bits';
import { DealActivity } from '@/components/crm/deal-activity';
import { AcceptedQuoteBanner, DealInvoices, DealOrders, DealProposals, DealQuotes } from '@/components/crm/deal-links';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { DEALS_READ, DEALS_WRITE, crmApi, type CrmDeal, type CrmPipeline } from '@/lib/crm/api';
import { PROPOSALS_READ } from '@/lib/proposals/api';
import { SALES_ORDERS_READ } from '@/lib/sales/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';

type Tab = 'activity' | 'details' | 'proposals' | 'quotes' | 'orders' | 'invoices';
type Open = 'edit' | 'win' | 'lose' | null;

export default function DealPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const deal = useFetch(() => crmApi.deal(id), [id]);
  const pipelines = useFetch(() => crmApi.pipelines(), []);

  if (!accessLoading && !has(DEALS_READ)) {
    return <NoAccess area={t('deals.area', 'deals')} permission={DEALS_READ} />;
  }
  if (deal.error) {
    return (
      <LoadProblem
        forbidden={deal.forbidden}
        message={t('deals.error.one', 'This deal could not be loaded. It may have been hidden, or it isn’t yours to see.')}
        onRetry={deal.refetch}
        area={t('deals.area', 'deals')}
      />
    );
  }
  if (deal.data === null) {
    return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  return <DealRecord deal={deal.data} pipelines={pipelines.data ?? []} canWrite={has(DEALS_WRITE)} onChanged={deal.refetch} />;
}

function DealRecord({ deal, pipelines, canWrite, onChanged }: { deal: CrmDeal; pipelines: CrmPipeline[]; canWrite: boolean; onChanged: () => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const name = useLocalName();
  const [tab, setTab] = useState<Tab>('activity');
  const [open, setOpen] = useState<Open>(null);
  const [winValue, setWinValue] = useState<number | null>(null);
  const { has } = useCapabilities();
  const links = useFetch(() => crmApi.links(deal.id), [deal.id, deal.status, deal.updated_at]);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const pipeline = pipelines.find((p) => p.id === deal.pipeline_id);
  const stages = pipeline?.stages ?? [];
  const isOpen = deal.status === 'open';

  const act = async (work: () => Promise<unknown>, done?: string) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      if (done) toast.addToast(done, 'success');
      onChanged();
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  const moveTo = (stageId: number) => {
    const from = deal.stage_id;
    void act(async () => {
      await crmApi.move(deal.id, { stage_id: stageId });
      const stage = stages.find((s) => s.id === stageId);
      toast.addToast(t('deals.moved', 'Moved to {stage}.', { stage: stage ? name(stage.names, stage.name) : '' }), 'success', 6000, {
        label: t('action.undo', 'Undo'),
        onClick: () => void act(() => crmApi.move(deal.id, { stage_id: from })),
      });
    });
  };

  const customer = deal.company_name && deal.contact_name && deal.company_name !== deal.contact_name ? `${deal.company_name} · ${deal.contact_name}` : (deal.company_name ?? deal.contact_name);

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('sales.tab.deals', 'Deals'), href: '/sales/deals' },
              { label: deal.number },
            ]}
          />
        }
        title={deal.title}
        description={[deal.number, customer ?? t('deals.noCustomer', 'No customer yet'), name(deal.pipeline_names, deal.pipeline_name)].join(' · ')}
        action={
          canWrite ? (
            <div className="flex flex-wrap items-center gap-2">
              {isOpen ? (
                <>
                  <Button variant="outline" onClick={() => setOpen('win')} disabled={busy || deal.win_pending} data-testid="deal-win">
                    <Icon name="check" />
                    {t('deals.won', 'Won')}
                  </Button>
                  <Button variant="outline" onClick={() => setOpen('lose')} disabled={busy} data-testid="deal-lose">
                    <Icon name="close" />
                    {t('deals.lost', 'Lost')}
                  </Button>
                </>
              ) : (
                <Button variant="outline" onClick={() => void act(() => crmApi.reopen(deal.id), t('deals.reopened', 'Opened again.'))} loading={busy} data-testid="deal-reopen">
                  {t('deals.reopen', 'Reopen')}
                </Button>
              )}
              <Button variant="outline" onClick={() => setOpen('edit')} data-testid="deal-edit">
                <Icon name="edit" />
                {t('deals.edit', 'Change details')}
              </Button>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="outline" aria-label={t('deals.more', 'More')} data-testid="deal-more">
                    <Icon name="more" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem
                    onSelect={() =>
                      void act(async () => {
                        await crmApi.archive(deal.id, deal.archived_at === null);
                        if (deal.archived_at === null) {
                          toast.addToast(t('deals.hidden', 'The deal is hidden.'), 'success', 6000, {
                            label: t('action.undo', 'Undo'),
                            onClick: () => void crmApi.archive(deal.id, false).then(() => router.push(`/sales/deals/${deal.id}`)),
                          });
                          router.push('/sales/deals');
                        }
                      })
                    }
                  >
                    {deal.archived_at === null ? t('deals.hide', 'Hide this deal (made by mistake)') : t('deals.unhide', 'Bring this deal back')}
                  </DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </div>
          ) : undefined
        }
      />

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {deal.win_pending && (
        <Alert data-testid="deal-win-pending">
          <AlertDescription>
            {t('deals.winPending', 'Marked won and waiting for approval. The deal stays open until someone approves it in Approvals.')}
          </AlertDescription>
        </Alert>
      )}
      {deal.archived_at !== null && (
        <Alert>
          <AlertDescription>{t('deals.hiddenNotice', 'This deal is hidden from the lists and the board.')}</AlertDescription>
        </Alert>
      )}

      {isOpen && stages.length > 0 ? (
        <ol className="flex flex-wrap gap-2" aria-label={t('deals.stages', 'Stages')} data-testid="deal-stages">
          {stages.map((stage) => {
            const current = stage.id === deal.stage_id;
            const passed = stage.position < (stages.find((s) => s.id === deal.stage_id)?.position ?? 0);
            return (
              <li key={stage.id}>
                <Button
                  variant="outline"
                  size="sm"
                  aria-current={current ? 'step' : undefined}
                  disabled={!canWrite || busy || current}
                  onClick={() => moveTo(stage.id)}
                  className={current ? 'border-primary bg-primary/10 text-primary disabled:opacity-100' : passed ? 'text-foreground' : 'text-muted-foreground'}
                  data-testid={`deal-stage-${stage.id}`}
                >
                  {passed && <Icon name="check" />}
                  {name(stage.names, stage.name)}
                </Button>
              </li>
            );
          })}
        </ol>
      ) : (
        <div className="flex flex-wrap items-center gap-3">
          <DealStatusBadge status={deal.status} />
          {deal.closed_at && <span className="text-sm text-muted-foreground">{dates.date(deal.closed_at) ?? ''}</span>}
          {deal.status === 'lost' && deal.lost_note !== '' && <UserText className="text-sm">{deal.lost_note}</UserText>}
        </div>
      )}

      <dl className="grid grid-cols-2 gap-4 rounded-lg border border-border p-5 sm:grid-cols-3 lg:grid-cols-5" data-testid="deal-facts">
        <Fact label={t('deals.column.value', 'Value')}>
          <Money minor={deal.value_minor} currency={deal.currency} />
        </Fact>
        <Fact label={t('deals.column.chance', 'Chance')}>
          <Percent value={deal.probability} />
          {!deal.probability_set && <span className="ms-1 text-sm text-muted-foreground">{t('deals.fromStage', 'from the stage')}</span>}
        </Fact>
        <Fact label={t('deals.weighted', 'Weighted value')}>
          <Money minor={deal.weighted_minor} currency={deal.currency} />
        </Fact>
        <Fact label={t('deals.column.close', 'Expected close')}>
          {deal.expected_close_on ? (
            <span className={deal.is_overdue ? 'text-destructive' : undefined}>{dates.date(deal.expected_close_on) ?? ''}</span>
          ) : (
            <span className="text-muted-foreground">{t('deals.noDate', 'Not set')}</span>
          )}
        </Fact>
        <Fact label={t('deals.column.owner', 'Owner')}>
          <DealOwner name={deal.owner_name} personId={deal.owner_profile_id} />
        </Fact>
      </dl>

      {deal.is_stale && (
        <Alert>
          <AlertDescription>{t('deals.quietNotice', 'Nothing has happened on this deal for {days} days.', { days: deal.quiet_days ?? 0 })}</AlertDescription>
        </Alert>
      )}

      <AcceptedQuoteBanner
        deal={deal}
        links={links.data}
        onWin={(value) => {
          setWinValue(value);
          setOpen('win');
        }}
      />

      <Tabs value={tab} onValueChange={(v) => setTab(v as Tab)}>
        <TabsList>
          <TabsTrigger value="activity" data-testid="deal-tab-activity">
            {t('deals.tab.activity', 'Activity')}
          </TabsTrigger>
          <TabsTrigger value="details" data-testid="deal-tab-details">
            {t('deals.tab.details', 'Details')}
          </TabsTrigger>
          {has(PROPOSALS_READ) && (
            <TabsTrigger value="proposals" data-testid="deal-tab-proposals">
              {t('sales.tab.proposals', 'Proposals')}
            </TabsTrigger>
          )}
          {links.data?.quotes != null && (
            <TabsTrigger value="quotes" data-testid="deal-tab-quotes">
              {t('deals.tab.quotes', 'Quotes')}
              <span className="ms-2 font-mono text-xs">{links.data.quotes.length}</span>
            </TabsTrigger>
          )}
          {has(SALES_ORDERS_READ) && (
            <TabsTrigger value="orders" data-testid="deal-tab-orders">
              {t('sales.tab.orders', 'Sales orders')}
            </TabsTrigger>
          )}
          {links.data?.invoices != null && (
            <TabsTrigger value="invoices" data-testid="deal-tab-invoices">
              {t('deals.tab.invoices', 'Invoices')}
              <span className="ms-2 font-mono text-xs">{links.data.invoices.length}</span>
            </TabsTrigger>
          )}
        </TabsList>
      </Tabs>

      {tab === 'activity' && <DealActivity subject="deal" id={deal.id} canTaskaat={has('tasks:write')} />}
      {tab === 'details' && <DealDetails deal={deal} />}
      {tab === 'proposals' && <DealProposals deal={deal} />}
      {tab === 'quotes' && <DealQuotes deal={deal} links={links.data} onChanged={links.refetch} />}
      {tab === 'orders' && <DealOrders deal={deal} />}
      {tab === 'invoices' && <DealInvoices deal={deal} links={links.data} onChanged={links.refetch} />}

      {open === 'edit' && (
        <DealFormDialog
          deal={deal}
          pipelines={pipelines}
          onOpenChange={(o) => !o && setOpen(null)}
          onSaved={() => {
            setOpen(null);
            toast.addToast(t('deals.saved', 'Saved.'), 'success');
            onChanged();
          }}
        />
      )}
      {open === 'win' && (
        <WinDialog
          deal={winValue !== null ? { ...deal, value_minor: winValue } : deal}
          onOpenChange={(o) => {
            if (!o) {
              setOpen(null);
              setWinValue(null);
            }
          }}
          onDone={(saved) => {
            setOpen(null);
            setWinValue(null);
            toast.addToast(
              saved.win_pending ? t('deals.winSentForApproval', 'Sent for approval. It counts as won once approved.') : t('deals.wonToast', 'Marked won. Well done.'),
              'success'
            );
            onChanged();
          }}
        />
      )}
      {open === 'lose' && (
        <LoseDialog
          deal={deal}
          onOpenChange={(o) => !o && setOpen(null)}
          onDone={() => {
            setOpen(null);
            toast.addToast(t('deals.lostToast', 'Marked lost.'), 'success');
            onChanged();
          }}
        />
      )}
    </div>
  );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1">
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="font-medium">{children}</dd>
    </div>
  );
}

function DealDetails({ deal }: { deal: CrmDeal }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const sources: Record<string, string> = {
    manual: t('deals.source.manual', 'Added by hand'),
    lead: t('deals.source.lead', 'From a lead'),
    form: t('deals.source.form', 'From a form'),
    chat: t('deals.source.chat', 'From a chat'),
    import: t('deals.source.import', 'Imported'),
    agent: t('deals.source.agent', 'Suggested by an agent'),
  };

  return (
    <section className="grid gap-6 rounded-lg border border-border p-5 md:grid-cols-2" data-testid="deal-details">
      <div className="space-y-3">
        <h2 className="font-semibold">{t('deals.customer', 'Customer')}</h2>
        {deal.company_id !== null && (
          <p>
            <Link href={`/contacts/${deal.company_id}`} className="text-link underline-offset-4 hover:underline">
              <UserText>{deal.company_name ?? ''}</UserText>
            </Link>
          </p>
        )}
        {deal.contact_id !== null && deal.contact_id !== deal.company_id && (
          <p>
            <Link href={`/contacts/${deal.contact_id}`} className="text-link underline-offset-4 hover:underline">
              <UserText>{deal.contact_name ?? ''}</UserText>
            </Link>
          </p>
        )}
        {deal.contact_id === null && deal.company_id === null && <p className="text-muted-foreground">{t('deals.noCustomer', 'No customer yet')}</p>}
        {(deal.people ?? []).length > 0 && (
          <>
            <h3 className="pt-2 text-sm font-medium text-muted-foreground">{t('deals.people', 'Also on this deal')}</h3>
            <ul className="space-y-2">
              {(deal.people ?? []).map((p) => (
                <li key={p.contact_id} className="flex flex-wrap items-center gap-2">
                  <Link href={`/contacts/${p.contact_id}`} className="text-link underline-offset-4 hover:underline">
                    <UserText>{p.name}</UserText>
                  </Link>
                  {p.role !== '' && <UserText className="text-sm text-muted-foreground">{p.role}</UserText>}
                </li>
              ))}
            </ul>
          </>
        )}
      </div>
      <dl className="space-y-3">
        <div>
          <dt className="text-sm text-muted-foreground">{t('deals.sourceLabel', 'Where it came from')}</dt>
          <dd>{sources[deal.source] ?? deal.source}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t('deals.added', 'Added')}</dt>
          <dd>{dates.date(deal.created_at) ?? ''}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t('deals.inStageSince', 'In this stage since')}</dt>
          <dd>{dates.date(deal.stage_entered_at) ?? ''}</dd>
        </div>
      </dl>
    </section>
  );
}
