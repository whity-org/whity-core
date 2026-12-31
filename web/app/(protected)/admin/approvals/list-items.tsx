'use client';

/**
 * The calls of a list an AI app asked for together (WHIT-1766): every one by
 * name, or by number when nothing names it, with what it carries. While it waits
 * each has a tick, all on; afterwards each says what became of it.
 *
 * The list grows with the page, however long: Approve stands under all of it,
 * so nobody approves an item that was cut off (WHIT-2008).
 */

import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { cn } from '@whity/ui/utils';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { AnswerLinks, AnswerLost } from '@/components/agents/answer-links';
import { useDateWords } from '@/components/agents/date-words';
import { OtherLanguages } from '@/components/agents/other-languages';
import { otherTexts, proposalChanges, readableText } from '@/components/agents/proposal-changes';
import { SentInFull } from '@/components/agents/sent-in-full';
import type { AgentProposal } from '@/components/agents/proposals';

export interface ListItemsProps {
  proposal: AgentProposal;
  /** The numbers the person unticked. */
  leftOut?: ReadonlySet<number>;
  /** Given while the list can still be changed. */
  onLeftOutChange?: (leftOut: Set<number>) => void;
}

export function ListItems({ proposal, leftOut = new Set(), onLeftOutChange }: ListItemsProps) {
  const t = useTranslation('admin');
  const language = useFormattingLocale();
  const dates = useDateWords();
  const items = proposal.items ?? [];
  const choosing = onLeftOutChange !== undefined;

  const label = t('approvals.items.label', 'What is in this list');

  const outcome: Record<string, string> = {
    done: t('approvals.items.done', 'Done'),
    refused: t('approvals.items.refused', 'Not done'),
    failed: t('approvals.items.failed', 'Went wrong'),
    not_run: t('approvals.items.notRun', 'Not started'),
    left_out: t('approvals.items.leftOut', 'Left out'),
    running: t('approvals.items.running', 'In progress'),
    unsure: t('approvals.items.unsure', 'Not sure'),
  };

  const toggle = (item: number, keep: boolean) => {
    const next = new Set(leftOut);
    if (keep) next.delete(item);
    else next.add(item);
    onLeftOutChange?.(next);
  };

  return (
    <div className="grid grid-cols-[minmax(0,1fr)] gap-2">
      {choosing && (
        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="m-0 text-sm text-muted-foreground" aria-live="polite">
            {t('approvals.items.kept', '{kept} of {count} ticked. Untick what you don’t want.')
              .replace('{kept}', String(items.length - leftOut.size))
              .replace('{count}', String(items.length))}
          </p>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => onLeftOutChange(leftOut.size === 0 ? new Set(items.map((row) => row.item)) : new Set())}
          >
            {leftOut.size === 0 ? t('approvals.items.untickAll', 'Untick all') : t('approvals.items.tickAll', 'Tick all')}
          </Button>
        </div>
      )}
      <ul aria-label={label} className="m-0 list-none divide-y divide-border rounded-control border border-divider p-0">
        {items.map((row) => {
          const number = t('approvals.items.number', 'Item {n}').replace('{n}', String(row.item));
          const name = row.name ? readableText(row.name, language) : null;
          const id = `proposal-${proposal.id}-item-${row.item}`;
          // What the preview says, without the row that is the name already. With
          // no preview, all the call carries: a name says which record, not what is
          // done to it. Only the id goes, when the name stands for it (WHIT-2008).
          const { id: record, ...rest } = (row.arguments ?? {}) as Record<string, unknown>;
          const carried = name || record === undefined ? rest : { id: record, ...rest };
          const nameOthers = row.name ? otherTexts({ after: row.name }, language) : undefined;
          const details = proposalChanges({ ...proposal, diff: row.diff, arguments: carried }, language, dates).filter(
            (change) => change.before != null || change.after !== name || JSON.stringify(change.others) !== JSON.stringify(nameOthers),
          );
          const body = (
            <span className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)] gap-0.5 py-2">
              <span className="wrap-anywhere">{name ? <bdi>{name}</bdi> : number}</span>
              {details.map((change, index) => (
                <span key={index} className="text-sm wrap-anywhere text-muted-foreground">
                  {change.label}:{' '}
                  {change.before != null && (
                    <>
                      <bdi>{change.before}</bdi> <span className="inline-block rtl:-scale-x-100">→</span>{' '}
                    </>
                  )}
                  <bdi>{change.after}</bdi>
                </span>
              ))}
              <AnswerLost lost={row.answerLost} />
              <AnswerLinks links={row.links} />
              {row.status === 'unsure' && (
                <span className="text-sm">{t('approvals.items.unsureWhy', 'Not sure it was done. Check before asking again.')}</span>
              )}
              {!choosing && row.message && (row.status === 'refused' || row.status === 'failed') && (
                <span className="text-sm wrap-anywhere text-muted-foreground">
                  <bdi>{row.message}</bdi>
                </span>
              )}
            </span>
          );
          // Beside the tick's label, not in it: opening one must not untick the item.
          const others = [
            ...(nameOthers ? [{ key: 'name', label: null, others: nameOthers }] : []),
            ...details.flatMap((change, index) => (change.others ? [{ key: String(index), label: change.label, others: change.others }] : [])),
          ];
          return (
            <li key={row.item} className="flex min-h-12 flex-wrap items-center gap-x-3 px-3">
              {choosing ? (
                <label htmlFor={id} className="flex min-h-12 min-w-0 flex-1 cursor-pointer items-center gap-3">
                  <Checkbox id={id} checked={!leftOut.has(row.item)} onCheckedChange={(checked) => toggle(row.item, checked === true)} />
                  {body}
                </label>
              ) : (
                <>
                  {body}
                  {row.status in outcome && (
                    <Badge
                      variant={row.status === 'done' && !row.answerLost ? 'success' : undefined}
                      className={row.status === 'done' && !row.answerLost ? undefined : 'bg-muted text-muted-foreground'}
                    >
                      {row.answerLost ? t('approvals.items.lost', 'Answer lost') : outcome[row.status]}
                    </Badge>
                  )}
                </>
              )}
              {(others.length > 0 || Boolean(row.diff)) && (
                <div className={cn('grid w-full min-w-0 gap-1 pb-2 empty:hidden', choosing && 'ps-8')}>
                  {others.map((one) => (
                    <div key={one.key} className="min-w-0">
                      <OtherLanguages others={one.others} label={one.label ?? undefined} />
                    </div>
                  ))}
                  <SentInFull call={{ tool: proposal.tool, diff: row.diff, arguments: row.arguments }} name={name ?? number} />
                </div>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
