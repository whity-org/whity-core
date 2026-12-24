'use client';

/**
 * Platform › Plans (design section 45 §4.1, MK.6): what a vendor pays the
 * platform, its commission and its limits. A price stays once a vendor has been
 * on the plan, so an old one is archived and a new one made.
 */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { BasisPoints, Labelled, PlanLimits, PlanPrice, Problem, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { NamesFields, commissionOf, namesBody, namesOf } from '@/components/platform/fields';
import { PlatformPage, usePlatform } from '@/components/platform/platform-frame';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LISTINGS_LIMIT, ORDERS_LIMIT, PLATFORM_RULES, keyFrom, parseWhole, percentText, platformApi, type PlatformPlan } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { MoneyInput } from '@whity/ui/money/money-input';
import { Switch } from '@whity/ui/switch';

export default function PlansPage() {
  const t = useTranslation('admin');
  const name = useLocalName();
  const { has } = useCapabilities();
  const toast = useToast();
  const [archived, setArchived] = useState(false);
  const [editing, setEditing] = useState<PlatformPlan | 'new' | null>(null);
  // Always with the archived ones: a new plan can't take a key one of them has.
  const plans = useFetch(() => platformApi.plans(true), []);
  const all = plans.data ?? [];
  const canChange = has(PLATFORM_RULES);

  const columns: DataTableColumn<PlatformPlan>[] = [
    {
      id: 'name',
      header: t('marketplace.column.plan', 'Plan'),
      cell: (row) => (
        <span className="inline-flex flex-wrap items-center gap-2">
          <span dir="auto" className="font-medium">
            {name(row.name)}
          </span>
          {row.archived && <Badge variant="outline">{t('marketplace.plan.archived', 'Archived')}</Badge>}
        </span>
      ),
    },
    { id: 'price', phone: 'second', header: t('marketplace.plan.price', 'Price'), cell: (row) => <PlanPrice plan={row} /> },
    {
      id: 'commission', phoneHide: (row) => row.commission_bp === null,
      header: t('marketplace.column.commission', 'Commission'),
      cell: (row) => (row.commission_bp === null ? <span className="text-muted-foreground">{t('marketplace.commission.platform', 'The platform’s')}</span> : <BasisPoints value={row.commission_bp} />),
    },
    { id: 'limits', header: t('marketplace.plan.limits', 'Limits'), cell: (row) => <PlanLimits limits={row.limits} /> },
    {
      id: 'vendors',
      header: t('marketplace.tab.vendors', 'Vendors'),
      cell: (row) => (
        <bdi dir="ltr" className="font-mono tabular-nums">
          {row.vendors}
        </bdi>
      ),
    },
  ];

  return (
    <PlatformPage
      tab="plans"
      description={t('marketplace.plans.description', 'What a vendor pays you, its commission and how much it can sell. A vendor can also be on no plan.')}
      action={
        canChange ? (
          <Button onClick={() => setEditing('new')} data-testid="plan-new">
            <Icon name="plus" />
            {t('marketplace.plan.new', 'New plan')}
          </Button>
        ) : undefined
      }
    >
      {all.some((plan) => plan.archived) && (
        <label className="flex min-h-10 w-fit items-center gap-3">
          <Switch checked={archived} onCheckedChange={setArchived} data-testid="plans-archived" />
          <span>{t('marketplace.plan.showArchived', 'Show archived plans')}</span>
        </label>
      )}
      {plans.error ? (
        <LoadProblem
          forbidden={plans.forbidden}
          message={t('marketplace.error.plans', 'The plans could not be loaded.')}
          onRetry={() => void plans.refetch()}
          area={t('marketplace.area', 'the platform')}
        />
      ) : (
        <DataTable
          columns={columns}
          data={archived ? all : all.filter((plan) => !plan.archived)}
          isLoading={plans.loading && plans.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={canChange ? (row) => setEditing(row) : undefined}
          emptyState={{
            title: t('marketplace.plans.empty', 'No plans yet'),
            description: t('marketplace.plans.emptyHint', 'Without plans, vendors pay no fee to sell here, only the platform’s commission.'),
          }}
        />
      )}
      {editing !== null && (
        <PlanDialog
          plan={editing === 'new' ? null : editing}
          taken={all.map((plan) => plan.key)}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            toast.addToast(t('marketplace.saved', 'Saved.'), 'success');
            void plans.refetchSilent();
          }}
        />
      )}
    </PlatformPage>
  );
}

function PlanDialog({ plan, taken, onClose, onSaved }: { plan: PlatformPlan | null; taken: string[]; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const errorText = usePlatformErrorText();
  const { platform } = usePlatform();
  const currency = plan?.currency ?? platform.currency;
  const inUse = plan !== null && plan.vendors > 0;
  const limit = (key: string) => (plan?.limits[key] === undefined ? '' : String(plan.limits[key]));
  const [names, setNames] = useState(namesOf(plan?.name));
  const [price, setPrice] = useState(plan ? toDecimalString(plan.price_minor, currency) : '');
  const [interval, setInterval] = useState<'month' | 'year'>(plan?.interval ?? 'month');
  const [commission, setCommission] = useState(plan && plan.commission_bp !== null ? percentText(plan.commission_bp) : '');
  const [listings, setListings] = useState(limit(LISTINGS_LIMIT));
  const [orders, setOrders] = useState(limit(ORDERS_LIMIT));
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const run = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      onSaved();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };

  const save = () => {
    const name = namesBody(names);
    if (name === null) {
      setProblem(t('marketplace.needName', 'Write a name in English or Arabic.'));
      return;
    }
    let priceMinor = 0;
    try {
      priceMinor = price.trim() === '' ? 0 : parseMoney(price, currency);
    } catch {
      setProblem(t('marketplace.plan.badPrice', 'The price doesn’t look right. Type it like 29 or 29.50.'));
      return;
    }
    const points = commissionOf(commission);
    if (points === undefined) {
      setProblem(t('marketplace.badPercent', 'A commission is a percentage from 0 to 100, such as 12.5.'));
      return;
    }
    // Limits this form doesn't ask for (a plugin's) stay as they are.
    const limits: Record<string, number> = { ...plan?.limits };
    for (const [key, text] of Object.entries({ [LISTINGS_LIMIT]: listings, [ORDERS_LIMIT]: orders })) {
      delete limits[key];
      if (text.trim() === '') continue;
      const most = parseWhole(text);
      if (most === null) {
        setProblem(t('marketplace.plan.badLimit', 'A limit is a whole number, or empty for none.'));
        return;
      }
      limits[key] = most;
    }
    // The price goes only when it changed: it is fixed once a vendor has been on the plan.
    const priced = plan === null || priceMinor !== plan.price_minor || interval !== plan.interval ? { price_minor: priceMinor, interval } : {};
    const body = { name, limits, commission_bp: points, ...priced };
    void run(() => (plan === null ? platformApi.addPlan({ key: keyFrom(names.en, taken, 'plan'), ...body }) : platformApi.changePlan(plan.id, body)));
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="plan-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{plan ? t('marketplace.plan.edit', 'Change the plan') : t('marketplace.plan.new', 'New plan')}</DialogTitle>
          <DialogDescription>
            {inUse
              ? t('marketplace.plan.inUse', 'Vendors are on this plan, so its price stays. Its limits and commission count for them from now on.')
              : t('marketplace.plan.hint', 'Once a vendor has been on it, its price stays as it is.')}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <NamesFields id="plan-name" value={names} onChange={setNames} />
          <div className="grid gap-4 sm:grid-cols-2">
            <Labelled id="plan-price" label={t('marketplace.plan.priceLabel', 'Price (empty for free)')}>
              <MoneyInput id="plan-price" currency={currency} value={price} onValueChange={setPrice} disabled={inUse} />
            </Labelled>
            <Labelled id="plan-interval" label={t('marketplace.plan.interval', 'Paid every')}>
              <FieldSelect
                id="plan-interval"
                value={interval}
                onChange={(v) => setInterval(v === 'year' ? 'year' : 'month')}
                disabled={inUse}
                options={[
                  { value: 'month', label: t('marketplace.plan.month', 'Month') },
                  { value: 'year', label: t('marketplace.plan.year', 'Year') },
                ]}
              />
            </Labelled>
          </div>
          <Input
            id="plan-commission"
            dir="ltr"
            inputMode="decimal"
            label={t('marketplace.plan.commission', 'Commission of vendors on it, %')}
            helperText={t('marketplace.plan.commissionHint', 'Leave it empty for the platform’s.')}
            value={commission}
            onChange={(e) => setCommission(e.target.value)}
          />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              id="plan-listings"
              dir="ltr"
              inputMode="numeric"
              label={t('marketplace.plan.listings', 'Most listings')}
              helperText={t('marketplace.plan.noLimit', 'Empty for no limit')}
              value={listings}
              onChange={(e) => setListings(e.target.value)}
            />
            <Input
              id="plan-orders"
              dir="ltr"
              inputMode="numeric"
              label={t('marketplace.plan.orders', 'Most orders a month')}
              helperText={t('marketplace.plan.noLimit', 'Empty for no limit')}
              value={orders}
              onChange={(e) => setOrders(e.target.value)}
            />
          </div>
        </div>
        <Problem>{problem}</Problem>
        <DialogFooter>
          {plan !== null && (
            <Button
              variant="outline"
              className="sm:me-auto"
              disabled={busy}
              onClick={() => void run(() => platformApi.changePlan(plan.id, { archived: !plan.archived }))}
              data-testid="plan-archive"
            >
              {plan.archived ? t('marketplace.plan.restore', 'Use it again') : t('marketplace.plan.archive', 'Archive')}
            </Button>
          )}
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={save} loading={busy} data-testid="plan-save">
            {plan ? t('marketplace.save', 'Save changes') : t('marketplace.plan.add', 'Add the plan')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
