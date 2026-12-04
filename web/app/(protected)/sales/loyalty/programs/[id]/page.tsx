'use client';

/**
 * /sales/loyalty/programs/[id] (WHIT-1522, design section 45 §11): one
 * programme. Its status with Make live, Pause, Resume and End; its rewards; and
 * its rules, edited in place with the save bar (section 21).
 */

import Link from 'next/link';
import { use, useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { ProgramForm, draftOf, typedNames, useProgramRequest, type ProgramDraft } from '@/components/loyalty/program-form';
import { ProgramStatus, useLoyaltyError } from '@/components/loyalty/staff-bits';
import { useCount } from '@/components/loyalty/words';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { LOYALTY_MANAGE, LOYALTY_READ, loyaltyApi, type LoyaltyProgram, type LoyaltyReward, type LoyaltyStatus } from '@/lib/loyalty/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { SaveBar } from '@whity/ui/save-bar';
import { useTranslation } from '@whity/features/i18n';

export default function LoyaltyProgramPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const program = useFetch(() => loyaltyApi.program(id), [id]);

  if (!loading && !has(LOYALTY_READ)) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_READ} />;
  }
  if (program.error) {
    return <LoadProblem forbidden={program.forbidden} message={t('loyalty.error.program', 'This programme could not be loaded.')} onRetry={program.refetch} area={t('loyalty.area', 'loyalty')} />;
  }
  if (program.data === null) {
    return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }
  return <ProgramRecord key={program.data.id} program={program.data} canManage={has(LOYALTY_MANAGE)} onChanged={program.refetchSilent} />;
}

function ProgramRecord({ program, canManage, onChanged }: { program: LoyaltyProgram; canManage: boolean; onChanged: () => Promise<void> }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const count = useCount();
  const currency = useWorkspaceCurrency();
  const request = useProgramRequest();
  const errorText = useLoyaltyError();
  const { addToast } = useToast();
  const [draft, setDraft] = useState<ProgramDraft | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [ending, setEnding] = useState(false);
  const [editing, setEditing] = useState<LoyaltyReward | 'new' | null>(null);
  const readOnly = !canManage || program.status === 'ended';
  const title = name(program.names, program.name);

  const run = async (what: string, work: () => Promise<unknown>, done: string, undo?: () => void) => {
    setBusy(what);
    setProblem(null);
    try {
      await work();
      await onChanged();
      addToast(done, 'success', undo ? 10_000 : undefined, undo && { label: t('loyalty.undo', 'Undo'), onClick: undo });
      return true;
    } catch (e) {
      setProblem(errorText(e));
      return false;
    } finally {
      setBusy(null);
    }
  };
  const setStatus = (status: LoyaltyStatus, done: string) => run(status, () => loyaltyApi.updateProgram(program.id, { status }), done);
  const save = async () => {
    const wanted = draft && request(draft);
    if (!wanted) return;
    if ('problem' in wanted) {
      setProblem(wanted.problem);
      return;
    }
    if (await run('save', () => loyaltyApi.updateProgram(program.id, wanted.body), t('deals.saved', 'Saved.'))) setDraft(null);
  };
  const remove = (reward: LoyaltyReward) =>
    run(
      `reward-${reward.id}`,
      () => loyaltyApi.updateReward(reward.id, { archived: true }),
      t('loyalty.reward.removed', '{reward} removed', { reward: name(reward.names, reward.name) }),
      () => void run(`reward-${reward.id}`, () => loyaltyApi.updateReward(reward.id, { archived: false }), t('loyalty.reward.back', '{reward} is back', { reward: name(reward.names, reward.name) }))
    );

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('loyalty.part.programs', 'Programmes'), href: '/sales/loyalty/programs' },
              { label: title },
            ]}
          />
        }
        title={title}
        description={program.kind === 'stamps' ? t('loyalty.kind.isStamps', 'Customers collect stamps.') : t('loyalty.kind.isPoints', 'Customers collect points.')}
        action={
          canManage && program.status !== 'ended' ? (
            <div className="flex flex-wrap items-center gap-2">
              {program.status !== 'draft' && (
                <Button variant="outline" onClick={() => setEnding(true)} disabled={busy !== null}>
                  {t('loyalty.end.action', 'End it')}
                </Button>
              )}
              {program.status === 'live' ? (
                <Button variant="outline" loading={busy === 'paused'} onClick={() => void setStatus('paused', t('loyalty.paused', 'Paused. Nothing new is added.'))} data-testid="loyalty-pause">
                  {t('loyalty.pause', 'Pause')}
                </Button>
              ) : (
                <Button variant={draft === null ? 'default' : 'outline'} loading={busy === 'live'} onClick={() => void setStatus('live', t('loyalty.isLive', 'Live. Customers can collect.'))} data-testid="loyalty-live">
                  {program.status === 'paused' ? t('loyalty.resume', 'Resume') : t('loyalty.makeLive', 'Make it live')}
                </Button>
              )}
            </div>
          ) : undefined
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <ProgramStatus status={program.status} />
        <span className="text-sm text-muted-foreground">
          {
            {
              draft: t('loyalty.about.draft', 'Customers don’t see it yet.'),
              live: t('loyalty.about.live', 'Customers see it and collect.'),
              paused: t('loyalty.about.paused', 'Nothing new is added. Customers can still use what they have.'),
              ended: t('loyalty.about.ended', 'Nothing is added or given. It is kept to look back at.'),
            }[program.status]
          }
        </span>
      </div>

      {problem && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <section className="space-y-3 rounded-lg border border-border bg-card p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="font-semibold">{t('loyalty.rewards', 'Rewards')}</h2>
          {!readOnly && (
            <Button variant="outline" onClick={() => setEditing('new')} data-testid="loyalty-reward-new">
              <Icon name="plus" />
              {t('loyalty.reward.add', 'Add a reward')}
            </Button>
          )}
        </div>
        {program.rewards.length === 0 ? (
          <p className="text-muted-foreground">{t('loyalty.reward.none', 'No rewards yet. Add what customers get, such as a free coffee for 9 stamps. Never cash.')}</p>
        ) : (
          <ul className="divide-y divide-border">
            {program.rewards.map((reward) => (
              <li key={reward.id} className="flex min-h-14 flex-wrap items-center gap-3 py-2" data-testid="loyalty-program-reward">
                <span className="min-w-0 flex-1">
                  <UserText className="block font-medium">{name(reward.names, reward.name)}</UserText>
                  <span className="text-sm text-muted-foreground">{count(program.kind, reward.cost)}</span>
                </span>
                {!readOnly && (
                  <span className="flex gap-2">
                    <Button variant="outline" size="sm" onClick={() => setEditing(reward)}>
                      {t('loyalty.reward.change', 'Change')}
                    </Button>
                    <Button variant="outline" size="sm" loading={busy === `reward-${reward.id}`} onClick={() => void remove(reward)}>
                      {t('loyalty.form.removeTier', 'Remove')}
                    </Button>
                  </span>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="space-y-4 rounded-lg border border-border bg-card p-5">
        <h2 className="font-semibold">{t('loyalty.rules', 'Name and rules')}</h2>
        <ProgramForm draft={draft ?? draftOf(program)} currency={program.earn?.currency ?? currency} readOnly={readOnly} onChange={setDraft} />
      </section>
      <SaveBar
        dirty={draft !== null}
        summary={t('loyalty.unsaved', 'You changed the name or rules')}
        discardLabel={t('loyalty.discard', 'Discard')}
        saveLabel={t('deals.form.save', 'Save changes')}
        saving={busy === 'save'}
        onDiscard={() => {
          setDraft(null);
          setProblem(null);
        }}
        onSave={() => void save()}
      />

      {editing !== null && (
        <RewardDialog
          program={program}
          reward={editing === 'new' ? null : editing}
          onOpenChange={() => setEditing(null)}
          onSaved={() => {
            setEditing(null);
            addToast(t('deals.saved', 'Saved.'), 'success');
            void onChanged();
          }}
        />
      )}
      <ConfirmAction
        open={ending}
        onOpenChange={setEnding}
        title={t('loyalty.end.title', 'End {name}?', { name: title })}
        description={t('loyalty.end.body', 'Nothing more is added, and customers can no longer use what they have. To only stop adding, pause it instead.')}
        confirmLabel={t('loyalty.end.action', 'End it')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          await setStatus('ended', t('loyalty.end.done', 'Ended.'));
          setEnding(false);
        }}
      />
    </div>
  );
}

function RewardDialog({
  program,
  reward,
  onOpenChange,
  onSaved,
}: {
  program: LoyaltyProgram;
  reward: LoyaltyReward | null;
  onOpenChange: (open: boolean) => void;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const errorText = useLoyaltyError();
  const [names, setNames] = useState({ en: reward?.names.en ?? '', ar: reward?.names.ar ?? '' });
  const [cost, setCost] = useState(reward ? String(reward.cost) : '');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const name = typedNames(names);
    if (!name.en && !name.ar) {
      setProblem(t('loyalty.reward.needName', 'Say what they get, such as A free coffee.'));
      return;
    }
    if (!/^\d{1,7}$/.test(cost.trim()) || Number(cost) < 1) {
      setProblem(t('loyalty.reward.needCost', 'Type what it costs, such as 9.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const body = { name, cost: Number(cost) };
      await (reward ? loyaltyApi.updateReward(reward.id, body) : loyaltyApi.addReward(program.id, body));
      onSaved();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="loyalty-reward-dialog">
        <DialogHeader>
          <DialogTitle>{reward ? t('loyalty.reward.changeTitle', 'Change the reward') : t('loyalty.reward.add', 'Add a reward')}</DialogTitle>
          <DialogDescription>{t('loyalty.reward.hint', 'Something you hand over at the counter: a thing or a service, never cash.')}</DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <Input id="loyalty-reward-en" dir="ltr" lang="en" label={t('loyalty.form.nameEn', 'Name in English')} value={names.en} onChange={(e) => setNames({ ...names, en: e.target.value })} maxLength={120} autoFocus />
          <Input id="loyalty-reward-ar" dir="rtl" lang="ar" label={t('loyalty.form.nameAr', 'Name in Arabic')} value={names.ar} onChange={(e) => setNames({ ...names, ar: e.target.value })} maxLength={120} />
          <Input
            id="loyalty-reward-cost"
            inputMode="numeric"
            dir="ltr"
            label={program.kind === 'stamps' ? t('loyalty.reward.costStamps', 'Stamps it costs') : t('loyalty.reward.costPoints', 'Points it costs')}
            value={cost}
            onChange={(e) => setCost(e.target.value)}
          />
          {program.kind === 'stamps' && <p className="text-sm text-muted-foreground">{t('loyalty.reward.tenth', 'For “the tenth one free”, type 9.')}</p>}
          {problem && (
            <Alert variant="destructive" role="alert">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={busy} data-testid="loyalty-reward-save">
              {reward ? t('deals.form.save', 'Save changes') : t('loyalty.reward.add', 'Add a reward')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
