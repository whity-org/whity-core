'use client';

/**
 * The pipeline board (design section 42 §7.2 and §7.7, CR.19, CR.26):
 *
 * - One column per open stage, in the reading direction, with the count and
 *   the total value of its open deals, one line per currency (CR.10), and the
 *   weighted total beside it.
 * - Cards: the title, the company or person, the value in its own currency,
 *   the owner's avatar, the expected close ("Closes 12 Dec", red when past)
 *   and "Quiet for n days".
 * - Moving: drag a card to another column or another place in its column;
 *   while dragging, Won and Lost areas appear at the foot. Every drag has a
 *   keyboard path (focus a card, Space to pick up, arrows to move, Space to
 *   drop, Escape to cancel; CV.9) and a button path (each card's Move to…).
 *   A move shows Undo.
 * - Phone (under 640px): no columns. A stage picker with counts, the stage's
 *   deals as 48px rows, and Move as a sheet of the stages, Won and Lost.
 *
 * Columns show their first 50 cards; the totals always count all.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { crmApi, crmErrorText, type CrmDeal, type CrmPipeline, type CrmPipelineSummary } from '@/lib/crm/api';
import { Avatar } from '@whity/ui/avatar';
import { Board, BoardCard, BoardColumn, BoardSlot } from '@whity/ui/board';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageDirection, useTranslation } from '@whity/features/i18n';
import { LoseDialog, WinDialog } from './deal-dialogs';
import { Percent, useLocalName } from './deal-bits';

const PER_COLUMN = 50;
const REFRESH_MS = 30_000;

type Columns = Record<number, { data: CrmDeal[]; total: number }>;
type Over = { stageId: number; index: number } | { zone: 'won' | 'lost' } | null;
type Picked = { deal: CrmDeal; stageIndex: number; index: number } | null;

export interface BoardFilter {
  owner: 'me' | null;
  q: string;
}

export function DealBoard({ pipeline, filter, canWrite }: { pipeline: CrmPipeline; filter: BoardFilter; canWrite: boolean }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const name = useLocalName();
  const direction = useLanguageDirection();
  const stages = pipeline.stages;
  const [problem, setProblem] = useState<string | null>(null);
  const [dragging, setDragging] = useState<CrmDeal | null>(null);
  const [over, setOver] = useState<Over>(null);
  const [picked, setPicked] = useState<Picked>(null);
  const [closing, setClosing] = useState<{ deal: CrmDeal; as: 'won' | 'lost' } | null>(null);
  const [phoneStage, setPhoneStage] = useState<number>(stages[0]?.id ?? 0);
  const [moving, setMoving] = useState<CrmDeal | null>(null);
  const [announce, setAnnounce] = useState('');

  const columns = useFetch(async (): Promise<Columns> => {
    const lists = await Promise.all(
      stages.map((s) =>
        crmApi.deals({ pipelineId: pipeline.id, stageId: s.id, status: 'open', sort: 'board', owner: filter.owner, q: filter.q, limit: PER_COLUMN })
      )
    );
    return Object.fromEntries(stages.map((s, i) => [s.id, lists[i]]));
  }, [pipeline.id, stages.map((s) => s.id).join(','), filter.owner, filter.q]);
  const summary = useFetch(() => crmApi.summary(pipeline.id, filter.owner), [pipeline.id, filter.owner]);

  const refresh = useCallback(() => {
    columns.refetch();
    summary.refetch();
  }, [columns, summary]);

  // A light refresh while the tab is open (AP.28's rule): others' moves appear.
  const refreshRef = useRef(refresh);
  useEffect(() => {
    refreshRef.current = refresh;
  }, [refresh]);
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible' && dragging === null && picked === null) refreshRef.current();
    }, REFRESH_MS);
    return () => window.clearInterval(timer);
  }, [dragging, picked]);

  const stageName = (id: number) => {
    const s = stages.find((x) => x.id === id);
    return s ? name(s.names, s.name) : '';
  };

  /** Moves `deal` to `stageId`, landing at `index` among the column's other cards. */
  const move = async (deal: CrmDeal, stageId: number, index: number | null) => {
    setProblem(null);
    const others = (columns.data?.[stageId]?.data ?? []).filter((d) => d.id !== deal.id);
    const at = index === null ? others.length : Math.max(0, Math.min(index, others.length));
    const body = {
      stage_id: stageId,
      ...(at > 0 ? { before_id: others[at - 1].id } : {}),
      ...(at < others.length ? { after_id: others[at].id } : {}),
    };
    try {
      await crmApi.move(deal.id, body);
      refresh();
      if (deal.stage_id !== stageId) {
        const from = deal.stage_id;
        const text = t('deals.board.moved', '{title} moved to {stage}.', { title: deal.title, stage: stageName(stageId) });
        setAnnounce(text);
        toast.addToast(text, 'success', 6000, {
          label: t('action.undo', 'Undo'),
          onClick: () => void crmApi.move(deal.id, { stage_id: from }).then(refresh, (e) => setProblem(crmErrorText(e))),
        });
      }
    } catch (e) {
      setProblem(crmErrorText(e));
    }
  };

  // ── pointer dragging ──────────────────────────────────────────────────

  const indexAt = (list: HTMLElement, clientY: number): number => {
    const cards = Array.from(list.querySelectorAll<HTMLElement>('[data-deal-card]')).filter((el) => el.dataset.dealCard !== String(dragging?.id));
    const i = cards.findIndex((el) => {
      const r = el.getBoundingClientRect();
      return clientY < r.top + r.height / 2;
    });
    return i === -1 ? cards.length : i;
  };

  const endDrag = () => {
    setDragging(null);
    setOver(null);
  };

  const dropOnColumn = (stageId: number) => {
    const deal = dragging;
    const target = over;
    endDrag();
    if (deal && target && 'stageId' in target && target.stageId === stageId) void move(deal, stageId, target.index);
  };

  // ── keyboard moving (CV.9) ────────────────────────────────────────────

  const onCardKey = (e: React.KeyboardEvent, deal: CrmDeal, stageIndex: number, index: number) => {
    if (!canWrite) return;
    const forward = direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
    const back = direction === 'rtl' ? 'ArrowRight' : 'ArrowLeft';
    if (picked === null) {
      if (e.key === ' ') {
        e.preventDefault();
        setPicked({ deal, stageIndex, index });
        setAnnounce(t('deals.board.picked', 'Picked up {title}. Use the arrows to move it, Space to drop, Escape to cancel.', { title: deal.title }));
      }
      return;
    }
    if (picked.deal.id !== deal.id) return;
    const column = (i: number) => (columns.data?.[stages[i].id]?.data ?? []).filter((d) => d.id !== deal.id);
    if (e.key === 'Escape') {
      e.preventDefault();
      setPicked(null);
      setAnnounce(t('deals.board.cancelled', 'Move cancelled.'));
    } else if (e.key === forward || e.key === back) {
      e.preventDefault();
      const next = Math.max(0, Math.min(stages.length - 1, picked.stageIndex + (e.key === forward ? 1 : -1)));
      setPicked({ ...picked, stageIndex: next, index: Math.min(picked.index, column(next).length) });
      setAnnounce(stageName(stages[next].id));
    } else if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
      e.preventDefault();
      const max = column(picked.stageIndex).length;
      setPicked({ ...picked, index: Math.max(0, Math.min(max, picked.index + (e.key === 'ArrowDown' ? 1 : -1))) });
    } else if (e.key === ' ' || e.key === 'Enter') {
      e.preventDefault();
      const target = picked;
      setPicked(null);
      void move(target.deal, stages[target.stageIndex].id, target.index);
    }
  };

  // ── pieces ────────────────────────────────────────────────────────────

  const columnSummary = (s: CrmPipelineSummary['stages'][number] | undefined) => {
    const totals = s?.totals ?? [];
    if (totals.length === 0) return <span>{t('deals.board.empty', 'Nothing here yet')}</span>;
    return (
      <span className="grid gap-0.5">
        {totals.map((x) => (
          <span key={x.currency} className="flex flex-wrap items-baseline gap-x-2">
            <Money minor={x.value_minor} currency={x.currency} />
            <span className="text-xs">
              {t('deals.board.weighted', 'weighted')} <Money minor={x.weighted_minor} currency={x.currency} />
            </span>
          </span>
        ))}
      </span>
    );
  };

  const moveMenu = (deal: CrmDeal) => (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="sm" aria-label={t('deals.board.moveTo', 'Move {title} to…', { title: deal.title })} data-testid={`deal-card-move-${deal.id}`}>
          <Icon name="more" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {stages
          .filter((s) => s.id !== deal.stage_id)
          .map((s) => (
            <DropdownMenuItem key={s.id} onSelect={() => void move(deal, s.id, null)}>
              {t('deals.board.moveToStage', 'Move to {stage}', { stage: name(s.names, s.name) })}
            </DropdownMenuItem>
          ))}
        <DropdownMenuSeparator />
        <DropdownMenuItem onSelect={() => setClosing({ deal, as: 'won' })}>{t('deals.won', 'Won')}</DropdownMenuItem>
        <DropdownMenuItem onSelect={() => setClosing({ deal, as: 'lost' })}>{t('deals.lost', 'Lost')}</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );

  const pickedHere = (stageIndex: number) => picked !== null && picked.stageIndex === stageIndex;

  return (
    <div className="space-y-4">
      <p className="sr-only" aria-live="polite">
        {announce}
      </p>
      {problem && (
        <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive">
          {problem}
        </p>
      )}

      {/* Desktop and tablet: the columns. */}
      <div className="max-sm:hidden" data-testid="deal-board">
        <Board aria-label={name(pipeline.names, pipeline.name)}>
          {stages.map((stage, stageIndex) => {
            const list = columns.data?.[stage.id]?.data ?? [];
            const total = summary.data?.stages.find((x) => x.stage_id === stage.id);
            const slotAt =
              over !== null && 'stageId' in over && over.stageId === stage.id ? over.index : pickedHere(stageIndex) ? picked!.index : null;
            // The card being moved stays where it is (faded while dragged:
            // a browser abandons a drag whose card leaves the page); the slot
            // counts only the other cards.
            const movingId = dragging?.id ?? picked?.deal.id ?? null;
            const others = list.filter((d) => d.id !== movingId);
            return (
              <BoardColumn
                key={stage.id}
                title={name(stage.names, stage.name)}
                count={total?.count ?? list.length}
                summary={columnSummary(total)}
                data-testid={`deal-column-${stage.id}`}
                onDragOver={(e) => {
                  if (!dragging) return;
                  e.preventDefault();
                  const listEl = e.currentTarget.querySelector<HTMLElement>('[role="list"]');
                  setOver({ stageId: stage.id, index: listEl ? indexAt(listEl, e.clientY) : list.length });
                }}
                onDrop={(e) => {
                  e.preventDefault();
                  dropOnColumn(stage.id);
                }}
              >
                {list.map((deal, i) => (
                  <div key={deal.id} className="grid gap-2">
                    {deal.id !== movingId && slotAt === others.indexOf(deal) && <BoardSlot />}
                    <div
                      data-deal-card={deal.id}
                      draggable={canWrite}
                      onDragStart={(e) => {
                        e.dataTransfer.effectAllowed = 'move';
                        e.dataTransfer.setData('text/plain', String(deal.id));
                        setDragging(deal);
                      }}
                      onDragEnd={endDrag}
                      tabIndex={0}
                      onKeyDown={(e) => onCardKey(e, deal, stageIndex, i)}
                      aria-roledescription={t('deals.board.cardRole', 'deal card')}
                      aria-label={deal.title}
                      className={`rounded-control outline-none focus-visible:ring-2 focus-visible:ring-ring ${dragging?.id === deal.id ? 'opacity-40' : ''}`}
                    >
                      <DealCard deal={deal} lifted={picked?.deal.id === deal.id} onOpen={() => router.push(`/sales/deals/${deal.id}`)} menu={canWrite ? moveMenu(deal) : null} />
                    </div>
                  </div>
                ))}
                {slotAt !== null && slotAt >= others.length && <BoardSlot />}
                {(columns.data?.[stage.id]?.total ?? 0) > list.length && (
                  <p className="px-1 text-sm text-muted-foreground">
                    {t('deals.board.more', '{count} more in the list', { count: (columns.data?.[stage.id]?.total ?? 0) - list.length })}
                  </p>
                )}
              </BoardColumn>
            );
          })}
        </Board>

        {dragging !== null && (
          <div className="sticky bottom-4 z-10 mt-4 grid grid-cols-2 gap-3" data-testid="deal-close-zones">
            {(['won', 'lost'] as const).map((zone) => (
              <div
                key={zone}
                onDragOver={(e) => {
                  e.preventDefault();
                  setOver({ zone });
                }}
                onDragLeave={() => setOver(null)}
                onDrop={(e) => {
                  e.preventDefault();
                  const deal = dragging;
                  endDrag();
                  if (deal) setClosing({ deal, as: zone });
                }}
                className={`flex min-h-16 items-center justify-center rounded-card border-2 border-dashed text-base font-semibold ${
                  over !== null && 'zone' in over && over.zone === zone
                    ? zone === 'won'
                      ? 'border-success bg-success/10 text-success'
                      : 'border-destructive bg-destructive/10 text-destructive'
                    : 'border-input bg-card text-muted-foreground'
                }`}
              >
                {zone === 'won' ? t('deals.board.dropWon', 'Drop here: won') : t('deals.board.dropLost', 'Drop here: lost')}
              </div>
            ))}
          </div>
        )}
      </div>

      {/* Phone: one stage at a time (CR.26). */}
      <div className="space-y-3 sm:hidden" data-testid="deal-board-phone">
        <div className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1" role="tablist" aria-label={t('deals.stages', 'Stages')}>
          {stages.map((stage) => {
            const count = summary.data?.stages.find((x) => x.stage_id === stage.id)?.count ?? columns.data?.[stage.id]?.total ?? 0;
            const current = stage.id === phoneStage;
            return (
              <button
                key={stage.id}
                type="button"
                role="tab"
                aria-selected={current}
                onClick={() => setPhoneStage(stage.id)}
                className={`flex min-h-12 shrink-0 items-center gap-2 rounded-full border px-4 text-base ${
                  current ? 'border-primary bg-primary/10 text-primary' : 'border-border bg-card text-foreground'
                }`}
              >
                {name(stage.names, stage.name)}
                <span className="font-mono text-sm tabular-nums">{count}</span>
              </button>
            );
          })}
        </div>
        <ul className="divide-y divide-border rounded-card border border-border bg-card">
          {(columns.data?.[phoneStage]?.data ?? []).map((deal) => (
            <li key={deal.id} className="flex min-h-12 items-center gap-3 px-4 py-2">
              <button type="button" className="min-w-0 flex-1 text-start" onClick={() => router.push(`/sales/deals/${deal.id}`)}>
                <UserText className="block truncate text-base font-medium">{deal.title}</UserText>
                <span className="flex flex-wrap items-center gap-x-2 text-sm text-muted-foreground">
                  {(deal.company_name ?? deal.contact_name) && <UserText>{deal.company_name ?? deal.contact_name ?? ''}</UserText>}
                  <Money minor={deal.value_minor} currency={deal.currency} />
                </span>
              </button>
              {canWrite && (
                <Button variant="outline" size="sm" onClick={() => setMoving(deal)} data-testid={`deal-row-move-${deal.id}`}>
                  {t('deals.board.move', 'Move')}
                </Button>
              )}
            </li>
          ))}
          {columns.data !== null && (columns.data[phoneStage]?.data ?? []).length === 0 && (
            <li className="px-4 py-6 text-center text-muted-foreground">{t('deals.board.empty', 'Nothing here yet')}</li>
          )}
        </ul>
      </div>

      <Sheet open={moving !== null} onOpenChange={(o) => !o && setMoving(null)}>
        <SheetContent side="bottom" className="gap-2 rounded-t-2xl p-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))]" data-testid="deal-move-sheet">
          <SheetHeader className="p-0">
            <SheetTitle>{moving ? t('deals.board.moveSheet', 'Move {title}', { title: moving.title }) : ''}</SheetTitle>
            <SheetDescription className="sr-only">{t('deals.board.moveSheetHint', 'Choose a stage, or mark it won or lost.')}</SheetDescription>
          </SheetHeader>
          {stages
            .filter((s) => s.id !== moving?.stage_id)
            .map((s) => (
              <Button
                key={s.id}
                variant="outline"
                size="lg"
                className="justify-start"
                onClick={() => {
                  const deal = moving;
                  setMoving(null);
                  if (deal) void move(deal, s.id, null);
                }}
              >
                {name(s.names, s.name)}
              </Button>
            ))}
          <div className="grid grid-cols-2 gap-2 pt-2">
            <Button variant="outline" size="lg" onClick={() => moving && (setClosing({ deal: moving, as: 'won' }), setMoving(null))}>
              <Icon name="check" />
              {t('deals.won', 'Won')}
            </Button>
            <Button variant="outline" size="lg" onClick={() => moving && (setClosing({ deal: moving, as: 'lost' }), setMoving(null))}>
              <Icon name="close" />
              {t('deals.lost', 'Lost')}
            </Button>
          </div>
        </SheetContent>
      </Sheet>

      {closing?.as === 'won' && (
        <WinDialog
          deal={closing.deal}
          onOpenChange={(o) => !o && setClosing(null)}
          onDone={() => {
            setClosing(null);
            toast.addToast(t('deals.wonToast', 'Marked won. Well done.'), 'success');
            refresh();
          }}
        />
      )}
      {closing?.as === 'lost' && (
        <LoseDialog
          deal={closing.deal}
          onOpenChange={(o) => !o && setClosing(null)}
          onDone={() => {
            setClosing(null);
            toast.addToast(t('deals.lostToast', 'Marked lost.'), 'success');
            refresh();
          }}
        />
      )}
    </div>
  );
}

function DealCard({ deal, lifted, onOpen, menu }: { deal: CrmDeal; lifted: boolean; onOpen: () => void; menu: React.ReactNode }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const who = deal.company_name ?? deal.contact_name;

  return (
    <BoardCard
      title={deal.title}
      lifted={lifted}
      onOpen={onOpen}
      data-testid={`deal-card-${deal.id}`}
      details={
        <div className="grid gap-1.5">
          {who && <UserText className="text-sm text-muted-foreground">{who}</UserText>}
          <div className="flex items-center justify-between gap-2">
            <Money minor={deal.value_minor} currency={deal.currency} />
            <span className="text-xs text-muted-foreground">
              <Percent value={deal.probability} />
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2 text-sm">
            {deal.expected_close_on && (
              <span className={deal.is_overdue ? 'text-destructive' : 'text-muted-foreground'}>
                {t('deals.board.closes', 'Closes {date}', { date: dates.date(deal.expected_close_on) ?? '' })}
              </span>
            )}
            {deal.status === 'open' &&
              (deal.next_activity_at ? (
                <span className="text-muted-foreground" data-testid="deal-card-next">
                  {t('deals.board.next', 'Next step {date}', { date: dates.date(deal.next_activity_at) ?? '' })}
                </span>
              ) : (
                <span className="text-warning-foreground" data-testid="deal-card-no-next">
                  {t('deals.board.noNext', 'No next step')}
                </span>
              ))}
            {deal.is_stale && (
              <span className="text-warning-foreground" data-testid="deal-card-stale">
                {t('deals.quiet', 'Quiet for {days} days', { days: deal.quiet_days ?? 0 })}
              </span>
            )}
          </div>
          <div className="flex items-center justify-between gap-2">
            {deal.owner_name ? <Avatar name={deal.owner_name} size={24} /> : <span />}
            {menu}
          </div>
        </div>
      }
    />
  );
}
