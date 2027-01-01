'use client';

/**
 * Coupons and offers (design section 45 §6.2): what each takes off, when, and
 * how often it was used. Stopping one for now is a switch on its row.
 */

import { useState } from 'react';
import { LoadProblem } from '@/components/load-problem';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { useFetch } from '@/hooks/useFetch';
import { catalogueApi, type Promotion } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { percentText } from '@/lib/sales/api';
import { useToast } from '@/lib/toast-context';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { formatMoney } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useText } from './bits';
import { Pages } from './items-tab';
import { PromotionDialog, useKindLabel } from './promotion-dialog';
import { useCatalogueErrorText } from './use-catalogue-refusal';

const STATE_VARIANT = { running: 'success', scheduled: 'info', paused: 'outline', used_up: 'warning', ended: 'outline' } as const;

export function CouponsTab({ basics, canWrite, adding, onAdding }: { basics: MenuBasics; canWrite: boolean; adding: boolean; onAdding: (open: boolean) => void }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const kindLabel = useKindLabel();
  const locale = useFormattingLocale();
  const dates = useDateDisplay({ timeZone: basics.timeZone });
  const { addToast } = useToast();
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Promotion | null>(null);
  const [removing, setRemoving] = useState<Promotion | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const list = useFetch(() => catalogueApi.promotions(page), [page]);

  const stateLabel = (state: Promotion['state']) =>
    ({
      running: t('catalogue.coupon.state.running', 'Running'),
      scheduled: t('catalogue.coupon.state.scheduled', 'Not started'),
      paused: t('catalogue.coupon.state.paused', 'Stopped'),
      used_up: t('catalogue.coupon.state.usedUp', 'Used up'),
      ended: t('catalogue.coupon.state.ended', 'Ended'),
    })[state];
  const off = (row: Promotion) =>
    row.kind === 'free_delivery'
      ? t('catalogue.coupon.offDelivery', 'The delivery price')
      : row.percent_bp !== null
        ? t('catalogue.coupon.offPercent', '{percent}% off', { percent: percentText(row.percent_bp) })
        : t('catalogue.coupon.offAmount', '{amount} off', { amount: formatMoney(row.amount_minor ?? 0, row.currency, locale) });
  const when = (row: Promotion) => {
    // The end is the first moment it no longer counts, so people see the day before it.
    const last = row.ends_at === null ? null : dates.date(new Date(new Date(row.ends_at).getTime() - 1).toISOString());
    const first = row.starts_at === null ? null : dates.date(row.starts_at);
    if (first && last) return t('catalogue.coupon.days', '{first} to {last}', { first, last });
    if (first) return t('catalogue.coupon.from', 'From {day}', { day: first });
    return last ? t('catalogue.coupon.until', 'Until {day}', { day: last }) : t('catalogue.coupon.always', 'Always');
  };

  const run = async (row: Promotion, work: () => Promise<unknown>) => {
    setBusy(row.id);
    try {
      await work();
      await list.refetchSilent();
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
    } finally {
      setBusy(null);
    }
  };

  const columns: DataTableColumn<Promotion>[] = [
    {
      id: 'name',
      header: t('catalogue.field.name', 'Name'),
      cell: (row) => (
        <span className="block min-w-0">
          <span className="block font-medium text-foreground">{text(row.name)}</span>
          {row.code !== null ? (
            <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
              {row.code}
            </bdi>
          ) : (
            <span className="text-sm text-muted-foreground">{kindLabel(row.kind)}</span>
          )}
        </span>
      ),
    },
    { id: 'off', phone: 'second', header: t('catalogue.coupon.off', 'What comes off'), cell: (row) => off(row) },
    ...(dates.hidden ? [] : [{ id: 'when', header: t('catalogue.coupon.when', 'When'), cell: (row: Promotion) => when(row) }]),
    {
      id: 'used', phoneHide: (row) => row.used_count === 0,
      header: t('catalogue.coupon.used', 'Used'),
      cell: (row) => (
        <span className="block">
          <span className="block">{row.max_uses === null ? t('catalogue.coupon.times', '{count} times', { count: row.used_count }) : t('catalogue.coupon.timesOf', '{count} of {max}', { count: row.used_count, max: row.max_uses })}</span>
          {row.discounted_minor > 0 && (
            <span className="block text-sm text-muted-foreground">
              <Money minor={row.discounted_minor} currency={row.currency} />
            </span>
          )}
        </span>
      ),
    },
    {
      id: 'state', phone: 'top-end',
      header: t('catalogue.column.status', 'Status'),
      cell: (row) => (
        <Badge variant={STATE_VARIANT[row.state]} data-testid={`coupon-state-${row.id}`}>
          {stateLabel(row.state)}
        </Badge>
      ),
    },
    ...(canWrite
      ? [
          {
            id: 'act',
            header: '',
            cell: (row: Promotion) => (
              <span className="flex items-center justify-end gap-2" onClick={(e) => e.stopPropagation()}>
                <Switch
                  checked={!row.paused}
                  disabled={busy !== null}
                  aria-label={t('catalogue.coupon.on', '{name} is on', { name: text(row.name) })}
                  onCheckedChange={(on) => void run(row, () => catalogueApi.updatePromotion(row.id, { paused: !on }))}
                  data-testid={`coupon-on-${row.id}`}
                />
                <Button variant="ghost" size="icon" aria-label={t('catalogue.remove', 'Remove {name}', { name: text(row.name) })} disabled={busy !== null} onClick={() => setRemoving(row)}>
                  <Icon name="delete" />
                </Button>
              </span>
            ),
          },
        ]
      : []),
  ];

  const close = () => {
    setEditing(null);
    onAdding(false);
  };

  return (
    <div className="space-y-4">
      {list.error ? (
        <LoadProblem forbidden={list.forbidden} message={t('catalogue.coupon.loadError', 'The coupons could not be loaded.')} onRetry={list.refetch} area={t('catalogue.coupon.area', 'coupons')} />
      ) : list.data?.pagination.total === 0 ? (
        <EmptyFirstTime
          icon="money"
          title={t('catalogue.coupon.empty', 'No coupons or offers yet')}
          description={t('catalogue.coupon.emptyHint', 'Give a code to new customers, take something off for everybody, or make delivery free from a total.')}
          action={
            canWrite ? (
              <Button variant="outline" onClick={() => onAdding(true)}>
                {t('catalogue.coupon.first', 'Make the first one')}
              </Button>
            ) : undefined
          }
        />
      ) : (
        <>
          <DataTable
            columns={columns}
            data={list.data?.data ?? []}
            isLoading={list.loading && list.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={canWrite ? (row) => setEditing(row) : undefined}
          />
          <Pages page={page} pages={list.data?.pagination.totalPages ?? 1} onPage={setPage} />
        </>
      )}
      {(adding || editing !== null) && (
        <PromotionDialog
          promotion={editing}
          basics={basics}
          conditions={list.data?.conditions ?? []}
          onClose={close}
          onSaved={async () => {
            await list.refetchSilent();
            close();
          }}
        />
      )}
      <ConfirmAction
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={t('catalogue.addons.removeTitle', 'Remove {name}?', { name: text(removing?.name) })}
        description={t('catalogue.coupon.removeHint', 'Nobody gets it any more. What it already took off stays as it was.')}
        confirmLabel={t('catalogue.coupon.remove', 'Remove it')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          if (removing !== null) await run(removing, () => catalogueApi.deletePromotion(removing.id));
        }}
      />
    </div>
  );
}
