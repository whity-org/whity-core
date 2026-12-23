'use client';

/**
 * /sales/pipeline (design section 42 §7.2, CR.19): the board, the first tab
 * of Operations › Sales. A pipeline picker when there are several, Mine and a
 * search; the filter lives in the address (?pipeline=, ?owner=me, ?q=) so a
 * view can be shared. New deal is the one filled button.
 */

import { Suspense, useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { DealBoard } from '@/components/crm/deal-board';
import { DealFormDialog } from '@/components/crm/deal-dialogs';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { SearchField } from '@whity/ui/search-field';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { DEALS_READ, DEALS_WRITE, crmApi } from '@/lib/crm/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';

export default function PipelinePage() {
  return (
    <Suspense fallback={null}>
      <PipelineBoard />
    </Suspense>
  );
}

function PipelineBoard() {
  const t = useTranslation('admin');
  const router = useRouter();
  const pathname = usePathname();
  const params = useSearchParams();
  const name = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const pipelines = useFetch(() => crmApi.pipelines(), []);
  const [adding, setAdding] = useState(false);
  const [search, setSearch] = useState(params?.get('q') ?? '');

  const list = pipelines.data ?? [];
  const pipelineId = Number(params?.get('pipeline') ?? 0) || (list.find((p) => p.is_default) ?? list[0])?.id || null;
  const pipeline = list.find((p) => p.id === pipelineId) ?? null;
  const owner = params?.get('owner') === 'me' ? 'me' : null;
  const q = params?.get('q') ?? '';

  const setParam = (key: string, value: string | null) => {
    const next = new URLSearchParams(params?.toString() ?? '');
    if (value === null || value === '') next.delete(key);
    else next.set(key, value);
    const qs = next.toString();
    router.replace(qs === '' ? (pathname ?? '/sales/pipeline') : `${pathname}?${qs}`);
  };

  // The search waits for a pause in typing before it changes the address.
  useEffect(() => {
    const timer = window.setTimeout(() => {
      if (search !== q) setParam('q', search.trim());
    }, 350);
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search]);

  if (!accessLoading && !has(DEALS_READ)) {
    return <NoAccess area={t('deals.area', 'deals')} permission={DEALS_READ} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('deals.board.description', 'Your deals by stage. Move each one on as it gets closer, or mark it won or lost.')}
        action={
          has(DEALS_WRITE) ? (
            <Button onClick={() => setAdding(true)} data-testid="deal-new" disabled={list.length === 0}>
              <Icon name="plus" />
              {t('deals.new', 'New deal')}
            </Button>
          ) : undefined
        }
      />
      <SalesTabs current="pipeline" />

      <div className="flex flex-wrap items-end gap-3">
        {list.length > 1 && (
          <div className="w-full flex flex-col gap-1 sm:w-56">
            <label htmlFor="board-pipeline" className="text-xs font-semibold text-foreground">
              {t('deals.filter.pipeline', 'Pipeline')}
            </label>
            <Select value={pipelineId !== null ? String(pipelineId) : undefined} onValueChange={(v) => setParam('pipeline', v)}>
              <SelectTrigger id="board-pipeline" data-testid="board-pipeline" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {list.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {name(p.names, p.name)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
        <div className="w-full sm:w-72">
          <SearchField
            value={search}
            onValueChange={(words) => setSearch(words)}
            label={t('deals.filter.searchHint', 'Title, number or customer')}
            placeholder={t('deals.filter.searchHint', 'Title, number or customer')}
            clearLabel={t('tenants.searchClear', 'Clear search')}
          />
        </div>
        <Button
          variant="outline"
          aria-pressed={owner === 'me'}
          className={owner === 'me' ? 'border-primary text-primary' : undefined}
          onClick={() => setParam('owner', owner === 'me' ? null : 'me')}
          data-testid="board-mine"
        >
          <Icon name={owner === 'me' ? 'check' : 'user'} />
          {t('deals.filter.mine', 'Mine')}
        </Button>
      </div>

      {pipelines.error ? (
        <LoadProblem forbidden={pipelines.forbidden} message={t('deals.error.pipelines', 'The pipelines could not be loaded.')} onRetry={pipelines.refetch} area={t('deals.area', 'deals')} />
      ) : pipeline === null ? (
        pipelines.data === null ? <div className="h-64 animate-pulse rounded-card bg-muted" aria-busy="true" /> : null
      ) : (
        <DealBoard key={pipeline.id} pipeline={pipeline} filter={{ owner, q }} canWrite={has(DEALS_WRITE)} />
      )}

      {adding && (
        <DealFormDialog
          pipelines={list}
          defaultPipelineId={pipelineId}
          onOpenChange={setAdding}
          onSaved={(deal) => {
            setAdding(false);
            router.push(`/sales/deals/${deal.id}`);
          }}
        />
      )}
    </div>
  );
}
