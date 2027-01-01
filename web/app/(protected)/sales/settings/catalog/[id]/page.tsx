'use client';

/**
 * /sales/settings/catalog/[id] (WHIT-1476, design section 44 §4.2,
 * PQ.3-PQ.6): one proposal catalog. Its phases and headings in order, each
 * with its options (hours or price, and whether something waits to be
 * published), then the templates proposals start from. New option is the one
 * filled button; an option opens in a side panel.
 *
 * Publish all ready publishes every draft that can be, each after the options
 * it needs, and lists what the others wait for.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { OptionCost, SalesSettingsNav } from '@/components/proposals/bits';
import { CatalogDialog, GroupDialog, TemplateDialog } from '@/components/proposals/catalog-dialogs';
import { OptionSheet } from '@/components/proposals/option-sheet';
import { RateCard } from '@/components/proposals/rate-card';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import {
  PROPOSALS_CATALOG,
  PROPOSALS_READ,
  percentText,
  proposalsApi,
  shownVersion,
  type ProposalGroup,
  type ProposalOption,
  type ProposalTemplate,
  type PublishedReady,
} from '@/lib/proposals/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

type Open =
  | { kind: 'catalog' }
  | { kind: 'group'; group?: ProposalGroup }
  | { kind: 'option'; option?: ProposalOption; groupId?: number }
  | { kind: 'template'; template?: ProposalTemplate }
  | { kind: 'publish' }
  | null;

export default function ProposalCatalogPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: rawId } = use(params);
  const id = Number(rawId);
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const toast = useToast();
  const name = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const [archived, setArchived] = useState(false);
  const loaded = useFetch(() => proposalsApi.catalog(id, archived), [id, archived]);
  const prices = useFetch(() => proposalsApi.prices(), []);
  const [open, setOpen] = useState<Open>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [waiting, setWaiting] = useState<PublishedReady['waiting']>([]);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.area', 'the proposal catalog')} permission={PROPOSALS_READ} />;
  }

  const canWrite = has(PROPOSALS_CATALOG);
  const catalog = loaded.data;
  const options = catalog?.options ?? [];
  const groups = catalog?.groups ?? [];
  const drafts = options.filter((o) => o.archived_at === null && o.draft).length;
  // What publishing left behind, until each is published or archived.
  const stillWaiting = waiting.filter((w) => options.some((o) => o.id === w.option_id && o.archived_at === null && o.draft));
  const refresh = () => void loaded.refetchSilent();
  const optionName = (option: ProposalOption) => name((shownVersion(option)?.names ?? {}) as Record<string, string>, option.key);

  const run = async (work: () => Promise<unknown>) => {
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      refresh();
    }
  };

  /** Puts one of `rows` one place up or down, writing only the places that change. */
  const move = <T extends { id: number; position: number }>(rows: T[], index: number, by: -1 | 1, write: (rowId: number, position: number) => Promise<unknown>) => {
    const order = [...rows];
    [order[index], order[index + by]] = [order[index + by], order[index]];
    void run(async () => {
      for (const [position, row] of order.entries()) {
        if (row.position !== position) await write(row.id, position);
      }
    });
  };

  const publishReady = () =>
    run(async () => {
      const result = await proposalsApi.publishReady(id);
      setWaiting(result.waiting);
      toast.addToast(
        result.published.length > 0
          ? t('proposals.publishReady.done', 'Options published: {count}.', { count: result.published.length })
          : t('proposals.publishReady.none', 'Nothing was ready to publish.'),
        result.published.length > 0 ? 'success' : 'info'
      );
    });

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Link href="/sales/settings/catalog" className="hover:underline">
            {t('sales.settings.catalog', 'Proposal catalog')}
          </Link>
        }
        title={catalog ? name(catalog.names as Record<string, string>, catalog.name) : t('sales.settings.catalog', 'Proposal catalog')}
        action={
          canWrite && catalog ? (
            <>
              <Button variant="outline" onClick={() => setOpen({ kind: 'catalog' })} data-testid="catalog-change">
                {t('proposals.catalog.change', 'Change the catalog')}
              </Button>
              <Button variant="outline" asChild>
                <Link href="/sales/settings/catalog/import">
                  <Icon name="upload" />
                  {t('proposals.import', 'Import')}
                </Link>
              </Button>
              {groups.length > 0 && (
                <Button onClick={() => setOpen({ kind: 'option' })} data-testid="option-new">
                  <Icon name="plus" />
                  {t('proposals.option.new', 'New option')}
                </Button>
              )}
            </>
          ) : undefined
        }
      />
      <SalesTabs current="settings" />
      <SalesSettingsNav current="catalog" />

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {loaded.error ? (
        <LoadProblem forbidden={loaded.forbidden} message={t('proposals.catalog.error', 'The catalog could not be loaded.')} onRetry={loaded.refetch} area={t('proposals.area', 'the proposal catalog')} />
      ) : !catalog ? (
        <p className="text-muted-foreground">{t('proposals.loading', 'Loading…')}</p>
      ) : (
        <>
          <dl className="flex flex-wrap gap-x-8 gap-y-2 text-sm" data-testid="catalog-rules">
            <Rule label={t('proposals.catalog.currency', 'Currency')}>
              <bdi dir="ltr" className="font-mono">
                {catalog.currency}
              </bdi>
            </Rule>
            <Rule label={t('proposals.catalog.step', 'Round prices to')}>
              {catalog.round_to_minor > 0 ? <Money minor={catalog.round_to_minor} currency={catalog.currency} /> : t('proposals.catalog.noStep', 'No rounding')}
            </Rule>
            <Rule label={t('proposals.catalog.shareShort', 'Shared work still costs')}>
              <bdi dir="ltr">{percentText(catalog.reuse_share_bp)}%</bdi>
            </Rule>
            <Rule label={t('proposals.catalog.capShort', 'Most a credit takes off')}>
              <bdi dir="ltr">{percentText(catalog.credit_cap_bp)}%</bdi>
            </Rule>
            <Rule label={t('proposals.catalog.careShort', 'Yearly care')}>
              {catalog.care_bp == null ? t('proposals.catalog.noCare', 'None') : <bdi dir="ltr">{percentText(catalog.care_bp)}%</bdi>}
            </Rule>
          </dl>

          <RateCard catalog={catalog} />

          <div className="flex flex-wrap items-center justify-between gap-3">
            <label className="flex items-center gap-2 text-sm">
              <Switch checked={archived} onCheckedChange={setArchived} />
              {t('proposals.showArchived', 'Show archived')}
            </label>
            {canWrite && drafts > 0 && (
              <Button variant="outline" onClick={() => setOpen({ kind: 'publish' })} data-testid="publish-ready">
                {t('proposals.publishReady.button', 'Publish all ready drafts')}
              </Button>
            )}
          </div>

          {stillWaiting.length > 0 && (
            <Alert data-testid="publish-waiting">
              <AlertDescription>
                <p className="font-medium">{t('proposals.publishReady.waiting', 'These still wait:')}</p>
                <ul className="mt-1 list-disc space-y-1 ps-5">
                  {stillWaiting.map((w) => {
                    const option = options.find((o) => o.id === w.option_id);
                    return (
                      <li key={w.option_id}>
                        <UserText className="font-medium">
                          {option ? optionName(option) : w.key}
                        </UserText>
                        {': '}
                        {w.reason}
                      </li>
                    );
                  })}
                </ul>
              </AlertDescription>
            </Alert>
          )}

          {groups.length === 0 && (
            <div className="rounded-lg border border-border p-8 text-center" data-testid="catalog-empty">
              <p className="font-medium">{t('proposals.catalog.empty', 'Nothing in this catalog yet')}</p>
              <p className="mt-1 text-sm text-muted-foreground">{t('proposals.catalog.emptyHint', 'Start with a phase, such as Core platform, then add its options. A spreadsheet does both at once.')}</p>
            </div>
          )}

          {groups.map((group, groupIndex) => {
            const inGroup = options.filter((o) => o.group_id === group.id);
            return (
              <section key={group.id} className="rounded-lg border border-border" data-testid={`group-${group.id}`}>
                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-border p-4">
                  <div className="min-w-0 flex-1">
                    <h2 className="flex flex-wrap items-center gap-2 text-lg font-semibold">
                      <UserText>{name(group.names as Record<string, string>, group.name)}</UserText>
                      {group.is_phase && <Badge variant="info">{t('proposals.group.phase', 'Phase')}</Badge>}
                      {group.archived_at !== null && <Badge variant="outline">{t('proposals.archived', 'Archived')}</Badge>}
                    </h2>
                    {Object.keys(group.description ?? {}).length > 0 && (
                      <UserText className="mt-1 block text-sm text-muted-foreground">{name(group.description as Record<string, string>)}</UserText>
                    )}
                  </div>
                  {canWrite && (
                    <div className="flex flex-wrap gap-1">
                      <Button
                        variant="ghost"
                        size="sm"
                        aria-label={t('deals.settings.up', 'Move up')}
                        disabled={groupIndex === 0}
                        onClick={() => move(groups, groupIndex, -1, (rowId, position) => proposalsApi.updateGroup(rowId, { position }))}
                      >
                        <Icon name="arrow-up" />
                      </Button>
                      <Button
                        variant="ghost"
                        size="sm"
                        aria-label={t('deals.settings.down', 'Move down')}
                        disabled={groupIndex === groups.length - 1}
                        onClick={() => move(groups, groupIndex, 1, (rowId, position) => proposalsApi.updateGroup(rowId, { position }))}
                      >
                        <Icon name="arrow-down" />
                      </Button>
                      <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'group', group })}>
                        {t('proposals.change', 'Change')}
                      </Button>
                      {group.archived_at === null && (
                        <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'option', groupId: group.id })}>
                          <Icon name="plus" />
                          {t('proposals.option.addHere', 'Add an option')}
                        </Button>
                      )}
                    </div>
                  )}
                </div>
                {inGroup.length === 0 ? (
                  <p className="p-4 text-sm text-muted-foreground">{t('proposals.group.empty', 'No options here yet.')}</p>
                ) : (
                  <ul className="divide-y divide-border">
                    {inGroup.map((option, index) => {
                      const version = shownVersion(option);
                      return (
                        <li key={option.id} className="flex items-center gap-1 pe-2">
                          <button
                            type="button"
                            className="flex min-h-12 min-w-0 flex-1 flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2 text-start hover:bg-muted/40"
                            onClick={() => setOpen({ kind: 'option', option })}
                            data-testid={`option-${option.key}`}
                          >
                            <span className="flex min-w-0 flex-wrap items-center gap-2">
                              <UserText className="font-medium">{optionName(option)}</UserText>
                              {option.archived_at !== null ? (
                                <Badge variant="outline">{t('proposals.archived', 'Archived')}</Badge>
                              ) : option.current === null ? (
                                <Badge variant="outline" className="border-dashed">
                                  {t('proposals.option.draft', 'Draft')}
                                </Badge>
                              ) : option.draft ? (
                                <Badge variant="outline" className="border-dashed">
                                  {t('proposals.option.changed', 'Changes not published')}
                                </Badge>
                              ) : null}
                              {version?.always_included && <Badge variant="secondary">{t('proposals.option.alwaysShort', 'Always included')}</Badge>}
                            </span>
                            <span className="text-sm">{version && <OptionCost version={version} currency={catalog.currency} />}</span>
                          </button>
                          {canWrite && (
                            <span className="hidden sm:flex">
                              <Button
                                variant="ghost"
                                size="sm"
                                aria-label={t('deals.settings.up', 'Move up')}
                                disabled={index === 0}
                                onClick={() => move(inGroup, index, -1, (rowId, position) => proposalsApi.updateOption(rowId, { position }))}
                              >
                                <Icon name="arrow-up" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="sm"
                                aria-label={t('deals.settings.down', 'Move down')}
                                disabled={index === inGroup.length - 1}
                                onClick={() => move(inGroup, index, 1, (rowId, position) => proposalsApi.updateOption(rowId, { position }))}
                              >
                                <Icon name="arrow-down" />
                              </Button>
                            </span>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                )}
              </section>
            );
          })}

          {canWrite && (
            <Button variant="outline" onClick={() => setOpen({ kind: 'group' })} data-testid="group-new">
              <Icon name="plus" />
              {t('proposals.group.new', 'Add a phase or heading')}
            </Button>
          )}

          <section className="space-y-3 rounded-lg border border-border p-5" data-testid="templates">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="text-lg font-semibold">{t('proposals.templates', 'Templates')}</h2>
                <p className="text-sm text-muted-foreground">{t('proposals.templates.hint', 'Starting points for a proposal: the options a kind of job usually has, how it is paid and how long it is valid.')}</p>
              </div>
              {canWrite && (
                <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'template' })} data-testid="template-new">
                  <Icon name="plus" />
                  {t('proposals.template.new', 'New template')}
                </Button>
              )}
            </div>
            {(catalog.templates ?? []).length > 0 && (
              <ul className="divide-y divide-border rounded-md border border-border">
                {(catalog.templates ?? []).map((template) => (
                  <li key={template.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-2">
                    <span>
                      <UserText className="block font-medium">{name(template.names as Record<string, string>, template.name)}</UserText>
                      <span className="text-sm text-muted-foreground">
                        {t('proposals.template.summary', 'Options: {count}. Valid for {days} days.', { count: template.picks.length, days: template.valid_days })}{' '}
                        {template.questions.length > 0 && t('proposals.template.questionCount', 'Questions: {count}.', { count: template.questions.length })}
                      </span>
                    </span>
                    <span className="flex flex-wrap gap-2">
                      {(canWrite || template.questions.length > 0) && (
                        <Button variant="outline" size="sm" asChild>
                          <Link href={`/sales/settings/catalog/${catalog.id}/templates/${template.id}`} data-testid={`template-questions-${template.id}`}>
                            {t('proposals.questions', 'Questions')}
                          </Link>
                        </Button>
                      )}
                      {canWrite && (
                        <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'template', template })}>
                          {t('proposals.change', 'Change')}
                        </Button>
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </>
      )}

      {catalog && open?.kind === 'catalog' && (
        <CatalogDialog
          catalog={catalog}
          onClose={() => setOpen(null)}
          onSaved={() => {
            setOpen(null);
            refresh();
          }}
        />
      )}
      {catalog && open?.kind === 'group' && (
        <GroupDialog
          catalogId={catalog.id}
          group={open.group}
          onClose={() => setOpen(null)}
          onSaved={() => {
            setOpen(null);
            refresh();
          }}
        />
      )}
      {catalog && open?.kind === 'option' && (
        <OptionSheet
          catalog={catalog}
          option={open.option}
          groupId={open.groupId}
          prices={prices.data?.data ?? []}
          canWrite={canWrite}
          onClose={() => setOpen(null)}
          onChanged={refresh}
        />
      )}
      {catalog && open?.kind === 'template' && (
        <TemplateDialog
          catalog={catalog}
          template={open.template}
          onClose={() => setOpen(null)}
          onSaved={() => {
            setOpen(null);
            refresh();
          }}
        />
      )}
      <ConfirmAction
        open={open?.kind === 'publish'}
        onOpenChange={(isOpen) => !isOpen && setOpen(null)}
        variant="default"
        title={t('proposals.publishReady.title', 'Publish every draft that is ready?')}
        description={t('proposals.publishReady.hint', 'Drafts: {count}. New proposals use them from now on, and a published version never changes. Drafts missing something stay as they are, and you see why.', { count: drafts })}
        confirmLabel={t('proposals.publishReady.confirm', 'Publish them')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={publishReady}
      />
    </div>
  );
}

function Rule({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="font-medium">{children}</dd>
    </div>
  );
}
