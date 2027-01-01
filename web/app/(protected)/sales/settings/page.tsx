'use client';

/**
 * /sales/settings (design section 42 §6.1, §10.1, CR.7-CR.8, CR.16): the
 * Pipelines tab of Operations › Sales, for people who manage deals.
 *
 * - Pipelines: each with its stages in order. A stage has a name in English
 *   and Arabic, a chance and the days after which a deal in it is going quiet.
 *   Stages move up and down; archiving one with open deals asks where they go.
 *   One pipeline is the default; another can take its place.
 * - Lost reasons: what people choose from when a deal is lost.
 * - Who sees which deals: everyone sees all deals, unless the workspace turns
 *   on "Sales people see only their own" (owner, 1 Dec 2026, Q3).
 */

import { useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesSettingsNav } from '@/components/proposals/bits';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { DEALS_MANAGE, SETTINGS_WRITE, crmApi, CrmRequestError, type CrmPipeline, type CrmStage } from '@/lib/crm/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';

type Names = { en: string; ar: string };

/** What the name dialog is for. */
type Editing =
  | { kind: 'pipeline-new' }
  | { kind: 'pipeline'; pipeline: CrmPipeline }
  | { kind: 'stage-new'; pipeline: CrmPipeline }
  | { kind: 'stage'; stage: CrmStage }
  | { kind: 'reason-new' }
  | { kind: 'reason'; id: number; names: Record<string, string> }
  | null;

export default function SalesSettingsPage() {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const toast = useToast();
  const name = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const pipelines = useFetch(() => crmApi.pipelines(true), []);
  const reasons = useFetch(() => crmApi.lostReasons(true), []);
  const settings = useFetch(() => crmApi.settings(), []);
  const [editing, setEditing] = useState<Editing>(null);
  const [archiving, setArchiving] = useState<{ stage: CrmStage; pipeline: CrmPipeline; openDeals: number } | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  if (!accessLoading && !has(DEALS_MANAGE)) {
    return <NoAccess area={t('deals.settings.area', 'pipeline settings')} permission={DEALS_MANAGE} />;
  }

  const run = async (work: () => Promise<unknown>, done?: string) => {
    setProblem(null);
    try {
      await work();
      if (done) toast.addToast(done, 'success');
      pipelines.refetch();
      reasons.refetch();
    } catch (e) {
      setProblem(crmErrorText(e));
    }
  };

  const archiveStage = (stage: CrmStage, pipeline: CrmPipeline) =>
    void (async () => {
      setProblem(null);
      try {
        await crmApi.archiveStage(stage.id, null);
        toast.addToast(t('deals.settings.stageArchived', 'Stage archived.'), 'success');
        pipelines.refetch();
      } catch (e) {
        if (e instanceof CrmRequestError && e.code === 'stage_has_deals') {
          setArchiving({ stage, pipeline, openDeals: 0 });
          return;
        }
        setProblem(crmErrorText(e));
      }
    })();

  const moveStage = (pipeline: CrmPipeline, index: number, by: -1 | 1) => {
    const ids = pipeline.stages.map((s) => s.id);
    const target = index + by;
    if (target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    void run(() => crmApi.orderStages(pipeline.id, ids));
  };

  const live = (pipelines.data ?? []).filter((p) => p.archived_at === null);
  const archived = (pipelines.data ?? []).filter((p) => p.archived_at !== null);

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('deals.settings.description', 'The stages your deals move through, why deals are lost, and who sees which deals.')}
        action={
          <Button onClick={() => setEditing({ kind: 'pipeline-new' })} data-testid="pipeline-new">
            <Icon name="plus" />
            {t('deals.settings.newPipeline', 'New pipeline')}
          </Button>
        }
      />
      <SalesTabs current="settings" />
      <SalesSettingsNav current="pipelines" />

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {pipelines.error ? (
        <LoadProblem forbidden={pipelines.forbidden} message={t('deals.error.pipelines', 'The pipelines could not be loaded.')} onRetry={pipelines.refetch} area={t('deals.settings.area', 'pipeline settings')} />
      ) : (
        live.map((pipeline) => (
          <section key={pipeline.id} className="space-y-4 rounded-lg border border-border p-5" data-testid={`pipeline-${pipeline.id}`}>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex flex-wrap items-center gap-2">
                <h2 className="text-lg font-semibold">{name(pipeline.names, pipeline.name)}</h2>
                {pipeline.is_default && <Badge variant="info">{t('deals.settings.default', 'Default')}</Badge>}
                {pipeline.currency && (
                  <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
                    {pipeline.currency}
                  </bdi>
                )}
              </div>
              <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onClick={() => setEditing({ kind: 'pipeline', pipeline })}>
                  <Icon name="edit" />
                  {t('deals.settings.rename', 'Rename')}
                </Button>
                {!pipeline.is_default && (
                  <>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => void run(() => crmApi.updatePipeline(pipeline.id, { is_default: true }), t('deals.settings.madeDefault', 'New deals now go here.'))}
                    >
                      {t('deals.settings.makeDefault', 'Make default')}
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => void run(() => crmApi.archivePipeline(pipeline.id), t('deals.settings.pipelineArchived', 'Pipeline archived.'))}
                    >
                      {t('deals.settings.archive', 'Archive')}
                    </Button>
                  </>
                )}
              </div>
            </div>
            <ol className="divide-y divide-border rounded-md border border-border">
              {pipeline.stages.map((stage, index) => (
                <li key={stage.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-2" data-testid={`stage-${stage.id}`}>
                  <span className="flex flex-wrap items-center gap-3">
                    <span className="font-medium">{name(stage.names, stage.name)}</span>
                    <span className="text-sm text-muted-foreground">
                      {t('deals.settings.chance', 'Chance')}{' '}
                      <bdi dir="ltr" className="font-mono">
                        {stage.probability}%
                      </bdi>
                    </span>
                    <span className="text-sm text-muted-foreground">
                      {stage.stale_after_days === null || stage.stale_after_days === undefined
                        ? t('deals.settings.neverQuiet', 'Never marked quiet')
                        : t('deals.settings.quietAfter', 'Quiet after {days} days', { days: stage.stale_after_days })}
                    </span>
                  </span>
                  <span className="flex gap-1">
                    <Button variant="ghost" size="sm" aria-label={t('deals.settings.up', 'Move up')} disabled={index === 0} onClick={() => moveStage(pipeline, index, -1)}>
                      <Icon name="arrow-up" />
                    </Button>
                    <Button
                      variant="ghost"
                      size="sm"
                      aria-label={t('deals.settings.down', 'Move down')}
                      disabled={index === pipeline.stages.length - 1}
                      onClick={() => moveStage(pipeline, index, 1)}
                    >
                      <Icon name="arrow-down" />
                    </Button>
                    <Button variant="outline" size="sm" onClick={() => setEditing({ kind: 'stage', stage })} data-testid={`stage-edit-${stage.id}`}>
                      {t('deals.settings.change', 'Change')}
                    </Button>
                    <Button variant="outline" size="sm" disabled={pipeline.stages.length <= 1} onClick={() => archiveStage(stage, pipeline)}>
                      {t('deals.settings.archive', 'Archive')}
                    </Button>
                  </span>
                </li>
              ))}
            </ol>
            <Button variant="outline" size="sm" onClick={() => setEditing({ kind: 'stage-new', pipeline })} data-testid={`stage-new-${pipeline.id}`}>
              <Icon name="plus" />
              {t('deals.settings.addStage', 'Add a stage')}
            </Button>
          </section>
        ))
      )}

      {archived.length > 0 && (
        <section className="space-y-2">
          <h2 className="font-semibold">{t('deals.settings.archived', 'Archived pipelines')}</h2>
          <ul className="space-y-2">
            {archived.map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-3 rounded-md border border-border px-4 py-2">
                <span>{name(p.names, p.name)}</span>
                <Button variant="outline" size="sm" onClick={() => void run(() => crmApi.restorePipeline(p.id))}>
                  {t('deals.settings.restore', 'Bring back')}
                </Button>
              </li>
            ))}
          </ul>
        </section>
      )}

      <section className="space-y-3 rounded-lg border border-border p-5" data-testid="lost-reasons">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-lg font-semibold">{t('deals.settings.reasons', 'Why deals are lost')}</h2>
            <p className="text-sm text-muted-foreground">{t('deals.settings.reasonsHint', 'People choose one of these when they mark a deal lost. Reports count them.')}</p>
          </div>
          <Button variant="outline" size="sm" onClick={() => setEditing({ kind: 'reason-new' })}>
            <Icon name="plus" />
            {t('deals.settings.addReason', 'Add a reason')}
          </Button>
        </div>
        <ul className="divide-y divide-border rounded-md border border-border">
          {(reasons.data ?? []).map((r) => (
            <li key={r.id} className="flex min-h-12 flex-wrap items-center justify-between gap-2 px-4 py-2">
              <span className={r.archived_at ? 'text-muted-foreground line-through' : undefined}>{name(r.names, r.name)}</span>
              <span className="flex gap-1">
                <Button variant="outline" size="sm" onClick={() => setEditing({ kind: 'reason', id: r.id, names: r.names as Record<string, string> })}>
                  {t('deals.settings.rename', 'Rename')}
                </Button>
                <Button variant="outline" size="sm" onClick={() => void run(() => crmApi.updateLostReason(r.id, { archived: r.archived_at === null }))}>
                  {r.archived_at === null ? t('deals.settings.archive', 'Archive') : t('deals.settings.restore', 'Bring back')}
                </Button>
              </span>
            </li>
          ))}
        </ul>
      </section>

      <section className="space-y-3 rounded-lg border border-border p-5">
        <h2 className="text-lg font-semibold">{t('deals.settings.whoSees', 'Who sees which deals')}</h2>
        <label className="flex items-start gap-3">
          <Switch
            checked={settings.data?.own_deals_only === true}
            disabled={!has(SETTINGS_WRITE) || settings.data === null}
            onCheckedChange={(on) => void run(() => crmApi.updateSettings({ own_deals_only: on }).then(() => settings.refetch()))}
            data-testid="own-deals-only"
          />
          <span>
            <span className="block font-medium">{t('deals.settings.ownOnly', 'Sales people see only their own deals')}</span>
            <span className="block text-sm text-muted-foreground">
              {t('deals.settings.ownOnlyHint', 'When on, only people who manage deals see everyone’s. Everyone else sees the deals they own.')}
            </span>
          </span>
        </label>
      </section>

      {editing !== null && (
        <NameDialog
          editing={editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            pipelines.refetch();
            reasons.refetch();
          }}
        />
      )}
      {archiving !== null && (
        <ArchiveStageDialog
          {...archiving}
          onClose={() => setArchiving(null)}
          onDone={() => {
            setArchiving(null);
            toast.addToast(t('deals.settings.stageArchivedMoved', 'Stage archived and its deals moved.'), 'success');
            pipelines.refetch();
          }}
        />
      )}
    </div>
  );
}

/** Add or rename a pipeline, a stage or a lost reason: its name in both languages, and a stage's chance and quiet days. */
function NameDialog({ editing, onClose, onSaved }: { editing: Exclude<Editing, null>; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const current: Record<string, string> =
    editing.kind === 'pipeline'
      ? (editing.pipeline.names as Record<string, string>)
      : editing.kind === 'stage'
        ? (editing.stage.names as Record<string, string>)
        : editing.kind === 'reason'
          ? editing.names
          : {};
  const isStage = editing.kind === 'stage' || editing.kind === 'stage-new';
  const [names, setNames] = useState<Names>({ en: current.en ?? '', ar: current.ar ?? '' });
  const [chance, setChance] = useState(editing.kind === 'stage' ? String(editing.stage.probability) : '0');
  const [quiet, setQuiet] = useState(editing.kind === 'stage' ? (editing.stage.stale_after_days == null ? '' : String(editing.stage.stale_after_days)) : '14');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const title = {
    'pipeline-new': t('deals.settings.newPipeline', 'New pipeline'),
    pipeline: t('deals.settings.renamePipeline', 'Rename the pipeline'),
    'stage-new': t('deals.settings.addStage', 'Add a stage'),
    stage: t('deals.settings.changeStage', 'Change the stage'),
    'reason-new': t('deals.settings.addReason', 'Add a reason'),
    reason: t('deals.settings.renameReason', 'Rename the reason'),
  }[editing.kind];

  const save = async () => {
    setProblem(null);
    const name = { ...(names.en.trim() ? { en: names.en.trim() } : {}), ...(names.ar.trim() ? { ar: names.ar.trim() } : {}) };
    if (!name.en && !name.ar) {
      setProblem(t('deals.settings.needName', 'Give it a name in English, Arabic or both.'));
      return;
    }
    const digits = (s: string) => s.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).trim();
    const probability = Number(digits(chance));
    const staleText = digits(quiet);
    const stale = staleText === '' ? null : Number(staleText);
    if (isStage && (!Number.isInteger(probability) || probability < 0 || probability > 100)) {
      setProblem(t('deals.settings.badChance', 'The chance is a whole percentage from 0 to 100.'));
      return;
    }
    if (isStage && stale !== null && (!Number.isInteger(stale) || stale < 1 || stale > 365)) {
      setProblem(t('deals.settings.badQuiet', 'Quiet after 1 to 365 days, or empty for never.'));
      return;
    }
    setBusy(true);
    try {
      switch (editing.kind) {
        case 'pipeline-new':
          await crmApi.createPipeline({ name });
          break;
        case 'pipeline':
          await crmApi.updatePipeline(editing.pipeline.id, { name });
          break;
        case 'stage-new':
          await crmApi.addStage(editing.pipeline.id, { name, probability, stale_after_days: stale });
          break;
        case 'stage':
          await crmApi.updateStage(editing.stage.id, { name, probability, stale_after_days: stale });
          break;
        case 'reason-new':
          await crmApi.addLostReason(name);
          break;
        case 'reason':
          await crmApi.updateLostReason(editing.id, { name });
          break;
      }
      onSaved();
    } catch (e) {
      setProblem(crmErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="crm-name-dialog">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {editing.kind === 'pipeline-new' && (
            <DialogDescription>{t('deals.settings.newPipelineHint', 'It starts with the usual stages: New, Qualified, Proposal sent and Negotiation. Change them after.')}</DialogDescription>
          )}
        </DialogHeader>
        <div className="grid gap-4">
          <Input id="crm-name-en" dir="ltr" lang="en" label={t('deals.settings.nameEn', 'Name in English')} value={names.en} onChange={(e) => setNames({ ...names, en: e.target.value })} maxLength={100} />
          <Input id="crm-name-ar" dir="rtl" lang="ar" label={t('deals.settings.nameAr', 'Name in Arabic')} value={names.ar} onChange={(e) => setNames({ ...names, ar: e.target.value })} maxLength={100} />
          {isStage && (
            <>
              <Input id="crm-stage-chance" dir="ltr" inputMode="numeric" label={t('deals.settings.chancePercent', 'Chance a deal here is won, %')} value={chance} onChange={(e) => setChance(e.target.value)} />
              <Input
                id="crm-stage-quiet"
                dir="ltr"
                inputMode="numeric"
                label={t('deals.settings.quietDays', 'Going quiet after this many days without activity')}
                helperText={t('deals.settings.quietHint', 'Leave it empty for never.')}
                value={quiet}
                onChange={(e) => setQuiet(e.target.value)}
              />
            </>
          )}
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="crm-name-save">
            {t('action.save', 'Save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** A stage with open deals is archived only after choosing where they go. */
function ArchiveStageDialog({ stage, pipeline, onClose, onDone }: { stage: CrmStage; pipeline: CrmPipeline; openDeals: number; onClose: () => void; onDone: () => void }) {
  const t = useTranslation('admin');
  const crmErrorText = useCrmErrorText();
  const name = useLocalName();
  const others = pipeline.stages.filter((s) => s.id !== stage.id);
  const [to, setTo] = useState<number>(others[0]?.id ?? 0);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="stage-archive-dialog">
        <DialogHeader>
          <DialogTitle>{t('deals.settings.archiveStage', 'Archive “{stage}”', { stage: name(stage.names, stage.name) })}</DialogTitle>
          <DialogDescription>{t('deals.settings.archiveStageHint', 'It still has open deals. Choose the stage they move to; each move is kept in the deal’s history.')}</DialogDescription>
        </DialogHeader>
        <div className="flex flex-col gap-1">
          <label htmlFor="stage-move-to" className="text-xs font-semibold text-foreground">
            {t('deals.settings.moveTo', 'Move them to')}
          </label>
          <Select value={String(to)} onValueChange={(v) => setTo(Number(v))}>
            <SelectTrigger id="stage-move-to" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {others.map((s) => (
                <SelectItem key={s.id} value={String(s.id)}>
                  {name(s.names, s.name)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            onClick={() =>
              void (async () => {
                setBusy(true);
                setProblem(null);
                try {
                  await crmApi.archiveStage(stage.id, to);
                  onDone();
                } catch (e) {
                  setProblem(crmErrorText(e));
                } finally {
                  setBusy(false);
                }
              })()
            }
          >
            {t('deals.settings.moveAndArchive', 'Move them and archive')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
