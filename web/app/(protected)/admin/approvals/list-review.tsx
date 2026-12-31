'use client';

/**
 * A list an AI app asks for, one thing at a time (WHIT-2294; drawing "Approving a
 * list on a phone"). First one sentence and the facts, then each item with Keep and
 * Leave out, then a check, where Approve is. Nothing is approved before that.
 *
 * The title and the facts come from the server's own record of the operation, never
 * from the assistant's words. What the server can't tell is said, never left out:
 * a wrong calm sentence is worse than a long list. An item that costs money, sends
 * a message, deletes, can't be undone or isn't known has to be opened before it can
 * be kept, and one that needs checking first has to be read to its end.
 */

import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from 'react';
import { ActorChip } from '@whity/ui/actor-chip';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { TechnicalDetails } from '@whity/ui/display-preferences';
import { cn } from '@whity/ui/utils';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useDateWords } from '@/components/agents/date-words';
import { useForYou } from '@/components/agents/use-for-you';
import { listItemWords, sentWords } from '@/components/agents/list-item-words';
import { OtherLanguages } from '@/components/agents/other-languages';
import type { ReadableChange } from '@/components/agents/proposal-changes';
import { agentName, listTitle, undoWindowWords, type AgentProposal, type ProposalWords } from '@/components/agents/proposals';
import { firstWords, useCounted } from '@/lib/easy-words';
import { keepChoices, readChoices, stillStanding, type ItemChoice, type ListChoices } from '@/lib/list-review-choices';

type Facts = NonNullable<AgentProposal['listFacts']>['items'][number];

/** More than this is folded under "Read all of it". */
const SHORT = 240;
const LINE = 140;

export interface ListReviewProps {
  proposal: AgentProposal;
  /** Whose choices these are. */
  profileId: number;
  words: ProposalWords;
  /** When it was asked, already worded. */
  askedAt: string;
  busy: boolean;
  onApprove: (kept: number[]) => void;
  onDecline: () => void;
}

/** What a choice was made about: the item, and what was known of it. When either is different, the choice goes. */
function printOf(proposal: AgentProposal, facts: Facts | undefined): string {
  return facts ? [facts.fingerprint, facts.money, facts.message, facts.deletes, proposal.tier, proposal.undoWindowSeconds ?? 0].join('|') : '';
}

/** Whether the item must be opened before it can be kept. */
export function needsOpening(proposal: AgentProposal, facts: Facts | undefined): boolean {
  return (
    facts === undefined ||
    proposal.tier !== 1 ||
    !proposal.undoWindowSeconds ||
    proposal.toolInfo?.named !== true ||
    facts.money !== 'no' ||
    facts.message !== 'no' ||
    facts.deletes !== 'no'
  );
}

export function ListReview({ proposal, profileId, words, askedAt, busy, onApprove, onDecline }: ListReviewProps) {
  const t = useTranslation('admin');
  const forYou = useForYou();
  const language = useFormattingLocale();
  const dates = useDateWords();
  const counted = useCounted();
  const titleId = useId();
  const items = useMemo(() => proposal.items ?? [], [proposal.items]);
  const facts = useMemo(() => new Map((proposal.listFacts?.items ?? []).map((one) => [one.item, one])), [proposal.listFacts]);
  const [saved, setSaved] = useState<ListChoices>(() => readChoices(profileId, proposal.id));
  const [step, setStep] = useState<'start' | 'item' | 'check'>('start');
  const [index, setIndex] = useState(0);
  const [reading, setReading] = useState(false);
  const [changed, setChanged] = useState<number[]>([]);

  // A choice stands only for the item as it was read. Checked on every render, so
  // an answer of the server can never leave an old choice standing.
  const { choices, changed: justChanged } = stillStanding(saved, new Map(items.map((row) => [row.item, printOf(proposal, facts.get(row.item))])));
  if (justChanged.length > 0) {
    setSaved(choices);
    setChanged([...new Set([...changed, ...justChanged])]);
    setStep('start');
  }
  useEffect(() => keepChoices(profileId, proposal.id, saved), [profileId, proposal.id, saved]);

  // Each step begins at its heading, also for a screen reader and the keyboard.
  const heading = useRef<HTMLHeadingElement>(null);
  const card = useRef<HTMLElement>(null);
  const moved = useRef(false);
  useEffect(() => {
    if (moved.current) {
      heading.current?.focus({ preventScroll: true });
      // The bar at the top would cover a heading the browser itself counts as in view.
      const top = card.current;
      if (top && top.getBoundingClientRect().top < (parseFloat(getComputedStyle(top).scrollMarginTop) || 0)) top.scrollIntoView?.({ block: 'start' });
    }
    moved.current = false;
  }, [step, index]);
  const go = (next: typeof step, at = index) => {
    moved.current = true;
    setStep(next);
    setIndex(at);
    setReading(false);
  };

  const number = (item: number) => t('approvals.items.number', 'Item {n}').replace('{n}', String(item));
  const wordsOf = (row: (typeof items)[number]) => listItemWords(proposal, row, language, dates);
  const nameOf = (row: (typeof items)[number]) => wordsOf(row).name ?? number(row.item);
  const info = proposal.toolInfo;
  const titleFor = (count: number): string => {
    const title = info ? listTitle(info, count, words) : proposal.summary;
    const place = proposal.listFacts?.place;
    return place ? t('approvals.guide.titleIn', '{title} to “{place}”').replace('{title}', title).replace('{place}', place) : title;
  };

  const mustOpen = (item: number) => needsOpening(proposal, facts.get(item)) && choices[item]?.opened !== true;
  const set = (item: number, change: Partial<ItemChoice>) => {
    const now = choices[item] ?? { keep: null, opened: false, fingerprint: printOf(proposal, facts.get(item)) };
    return { ...choices, [item]: { ...now, ...change } };
  };
  const decidedCount = items.filter((row) => (choices[row.item]?.keep ?? null) !== null).length;
  const kept = items.filter((row) => choices[row.item]?.keep === true).map((row) => row.item);
  const open = items.filter((row) => (choices[row.item]?.keep ?? null) === null);

  const goThrough = () => {
    const next = items.findIndex((row) => (choices[row.item]?.keep ?? null) === null);
    if (next < 0) go('check');
    else go('item', next);
  };
  const shortList = () => {
    // Only what is known to be ordinary is ticked beforehand (SC.5).
    let next = choices;
    for (const row of items) {
      if ((next[row.item]?.keep ?? null) === null && !mustOpen(row.item)) {
        next = { ...next, [row.item]: { keep: true, opened: next[row.item]?.opened ?? false, fingerprint: printOf(proposal, facts.get(row.item)) } };
      }
    }
    setSaved(next);
    go('check');
  };

  const button = 'w-full max-sm:min-h-12 max-sm:text-[1.0625rem]';
  const windowWords = undoWindowWords(proposal.undoWindowSeconds, words);

  /** All of them, or which ones: nothing the server says is left out. */
  const named = (match: (one: Facts) => boolean, all: string, some: { one: string; two: string; few: string; other: string }): string | null => {
    const rows = items.filter((row) => {
      const one = facts.get(row.item);
      return one !== undefined && match(one);
    });
    if (rows.length === 0) return null;
    if (rows.length === items.length) return all;
    return `${counted(rows.length, some).replace('{n}', String(rows.length))} ${rows.map((row) => firstWords(nameOf(row), 80)).join(words.arabic ? '؛ ' : '; ')}`;
  };

  const factLines = (): string[] => {
    const every = (key: 'money' | 'message' | 'deletes', value: Facts['money']) => items.every((row) => facts.get(row.item)?.[key] === value);
    const high = items.filter((row) => facts.get(row.item)?.highPriority).length;
    const lines: (string | null)[] = [
      high === 0
        ? null
        : counted(high, {
            one: t('approvals.guide.high.one', '{n} is high priority'),
            two: t('approvals.guide.high.two', '{n} are high priority'),
            few: t('approvals.guide.high.few', '{n} are high priority'),
            other: t('approvals.guide.high.other', '{n} are high priority'),
          }).replace('{n}', String(high)),
      named((one) => one.money === 'yes', t('approvals.guide.money.all', 'Each one moves money or orders something'), {
        one: t('approvals.guide.money.one', '{n} moves money or orders something:'),
        two: t('approvals.guide.money.two', '{n} move money or order something:'),
        few: t('approvals.guide.money.few', '{n} move money or order something:'),
        other: t('approvals.guide.money.other', '{n} move money or order something:'),
      }),
      named((one) => one.message === 'yes', t('approvals.guide.message.all', 'Each one sends a message'), {
        one: t('approvals.guide.message.one', '{n} sends a message:'),
        two: t('approvals.guide.message.two', '{n} send a message:'),
        few: t('approvals.guide.message.few', '{n} send a message:'),
        other: t('approvals.guide.message.other', '{n} send a message:'),
      }),
      named((one) => one.deletes === 'yes', t('approvals.guide.deletes.all', 'Each one deletes something'), {
        one: t('approvals.guide.deletes.one', '{n} deletes something:'),
        two: t('approvals.guide.deletes.two', '{n} delete something:'),
        few: t('approvals.guide.deletes.few', '{n} delete something:'),
        other: t('approvals.guide.deletes.other', '{n} delete something:'),
      }),
    ];
    if (every('money', 'no') && every('message', 'no')) lines.push(t('approvals.guide.calm', 'None costs money or sends a message'));
    else if (every('money', 'no')) lines.push(t('approvals.guide.noMoney', 'None costs money'));
    if (every('money', 'unknown') && every('message', 'unknown') && every('deletes', 'unknown')) {
      lines.push(t('approvals.guide.unknownAll', 'Whity can’t tell if these cost money, send a message or delete something. Open each one.'));
    } else {
      lines.push(
        named((one) => one.money === 'unknown', t('approvals.guide.unknownMoney', 'Whity can’t tell if these cost money'), {
          one: t('approvals.guide.unknownMoney.one', 'Whity can’t tell if {n} costs money:'),
          two: t('approvals.guide.unknownMoney.two', 'Whity can’t tell if {n} cost money:'),
          few: t('approvals.guide.unknownMoney.few', 'Whity can’t tell if {n} cost money:'),
          other: t('approvals.guide.unknownMoney.other', 'Whity can’t tell if {n} cost money:'),
        }),
        named((one) => one.message === 'unknown', t('approvals.guide.unknownMessage', 'Whity can’t tell if these send a message to anyone'), {
          one: t('approvals.guide.unknownMessage.one', 'Whity can’t tell if {n} sends a message:'),
          two: t('approvals.guide.unknownMessage.two', 'Whity can’t tell if {n} send a message:'),
          few: t('approvals.guide.unknownMessage.few', 'Whity can’t tell if {n} send a message:'),
          other: t('approvals.guide.unknownMessage.other', 'Whity can’t tell if {n} send a message:'),
        }),
        named((one) => one.deletes === 'unknown', t('approvals.guide.unknownDeletes', 'Whity can’t tell if these delete something'), {
          one: t('approvals.guide.unknownDeletes.one', 'Whity can’t tell if {n} deletes something:'),
          two: t('approvals.guide.unknownDeletes.two', 'Whity can’t tell if {n} delete something:'),
          few: t('approvals.guide.unknownDeletes.few', 'Whity can’t tell if {n} delete something:'),
          other: t('approvals.guide.unknownDeletes.other', 'Whity can’t tell if {n} delete something:'),
        }),
      );
    }
    if (info?.named !== true) lines.push(t('approvals.guide.unnamed', 'The app gave this no plain name, so read what each one does'));
    if (items.every((row) => !row.diff)) lines.push(t('approvals.guide.noPreview', 'Whity can’t show what these change, only what was sent'));
    lines.push(
      windowWords
        ? t('approvals.guide.undoEach', 'Each can be undone for {window}').replace('{window}', windowWords)
        : t('approvals.guide.noUndo', 'None of these can be undone in Whity'),
    );
    return lines.filter((line): line is string => line !== null);
  };

  const changedRows = items.filter((row) => changed.includes(row.item) && (choices[row.item]?.keep ?? null) === null);

  let body: ReactNode;
  if (step === 'start') {
    body = (
      <>
        <Heading id={titleId} innerRef={heading}>{titleFor(items.length)}</Heading>
        {changedRows.length > 0 && (
          <p role="status" className="m-0 rounded-control border border-warning/60 px-3 py-2">
            {t('approvals.guide.changed', 'Changed since you chose, so choose again: {names}').replace(
              '{names}',
              changedRows.map((row) => firstWords(nameOf(row), 80)).join(words.arabic ? '؛ ' : '; '),
            )}
          </p>
        )}
        <ul aria-label={t('approvals.guide.facts', 'What to know first')} className="m-0 grid list-none gap-2 rounded-control border border-divider px-3 py-3">
          {factLines().map((line) => (
            <li key={line}>{line}</li>
          ))}
        </ul>
        <p className="m-0 text-muted-foreground">{t('approvals.guide.nothingYet', 'Nothing happens until you approve.')}</p>
        <div className="grid gap-2">
          <Button className={button} disabled={busy} onClick={goThrough}>
            {decidedCount === 0
              ? t('approvals.guide.goThrough', 'Go through them')
              : t('approvals.guide.goOn', 'Go on: {done} of {count} chosen').replace('{done}', String(decidedCount)).replace('{count}', String(items.length))}
          </Button>
          <Button variant="outline" className={button} disabled={busy} onClick={shortList}>
            {t('approvals.guide.shortList', 'See the short list')}
          </Button>
          <Button variant="ghost" className={button} disabled={busy} onClick={onDecline}>
            {t('approvals.guide.declineAll', 'Decline all')}
          </Button>
        </div>
      </>
    );
  } else if (step === 'item' && items[index]) {
    const row = items[index];
    const one = facts.get(row.item);
    const { name, nameOthers, details } = wordsOf(row);
    const { sent, ids } = sentWords(proposal, row, { highPriority: one?.highPriority === true }, language, dates);
    // With a preview, what it says comes first; without one, what was sent is all there is.
    const top = row.diff ? details : [];
    const rest = row.diff ? sent : details;
    const folded = rest.reduce((sum, value) => sum + value.after.length, 0) > SHORT;
    const hidden = folded && !reading;
    // Read to its end first: whatever needs checking, as on any other card.
    const readFirst = hidden && needsOpening(proposal, one) && choices[row.item]?.opened !== true;
    const detail = (row.arguments as Record<string, unknown> | null)?.detail;
    const lead = [
      one?.highPriority ? t('approvals.guide.item.high', 'High priority.') : null,
      hidden && typeof detail === 'string' ? firstWords(detail, LINE) : null,
    ].filter(Boolean);
    const warnings = [
      one?.money === 'yes' ? t('approvals.guide.item.money', 'Moves money or orders something') : null,
      one?.message === 'yes' ? t('approvals.guide.item.message', 'Sends a message') : null,
      one?.deletes === 'yes' ? t('approvals.guide.item.deletes', 'Deletes something') : null,
    ].filter((line): line is string => line !== null);
    const choose = (keep: boolean) => {
      const next = set(row.item, { keep, ...(hidden ? {} : { opened: true }) });
      setSaved(next);
      setChanged(changed.filter((item) => item !== row.item));
      const after = [...items.keys()].map((step) => (index + 1 + step) % items.length).find((at) => (next[items[at].item]?.keep ?? null) === null);
      if (after === undefined) go('check');
      else go('item', after);
    };
    body = (
      <>
        <div className="grid gap-2">
          <p className="m-0 text-sm text-muted-foreground" aria-live="polite">
            {t('approvals.guide.position', '{index} of {count}').replace('{index}', String(index + 1)).replace('{count}', String(items.length))}
          </p>
          <div aria-hidden="true" className="flex gap-1">
            {items.map((each) => {
              const keep = choices[each.item]?.keep ?? null;
              return <span key={each.item} className={cn('h-1.5 flex-1 rounded-full', keep === null ? 'bg-border' : keep ? 'bg-primary' : 'bg-muted-foreground')} />;
            })}
          </div>
        </div>
        <div className="grid grid-cols-[minmax(0,1fr)] gap-2 rounded-control border border-divider px-3 py-3">
          <p className="m-0 text-sm text-muted-foreground">{info ? (words.arabic && info.plainNameAr) || info.plainName : number(row.item)}</p>
          <Heading id={titleId} innerRef={heading}>{name ? <bdi>{name}</bdi> : number(row.item)}</Heading>
          {nameOthers && <OtherLanguages others={nameOthers} />}
          {warnings.map((line) => (
            <p key={line} className="m-0 font-medium">{line}</p>
          ))}
          {lead.length > 0 && <p className="m-0"><bdi>{lead.join(' ')}</bdi></p>}
          <Rows rows={top} />
          {!hidden && <Rows rows={rest} />}
          {ids.length > 0 && (
            <TechnicalDetails>
              <Rows rows={ids} />
            </TechnicalDetails>
          )}
          {folded && (
            <Button
              variant="link"
              className="justify-self-start px-0 max-sm:min-h-12"
              aria-expanded={reading}
              onClick={() => {
                setReading(!reading);
                setSaved(set(row.item, { opened: true }));
              }}
            >
              {reading ? t('approvals.showLess', 'Show less') : t('approvals.guide.readAll', 'Read all of it')}
            </Button>
          )}
        </div>
        {readFirst && <p id={`${titleId}-why`} className="m-0 text-sm text-muted-foreground">{t('approvals.guide.readFirst', 'Read all of it to keep it.')}</p>}
        <div className="grid grid-cols-2 gap-2">
          <Button variant="outline" className={button} disabled={busy} onClick={() => choose(false)}>
            {t('approvals.guide.leaveOut', 'Leave out')}
          </Button>
          <Button className={button} disabled={busy || readFirst} aria-describedby={readFirst ? `${titleId}-why` : undefined} onClick={() => choose(true)}>
            {t('approvals.guide.keep', 'Keep')}
          </Button>
        </div>
        <Button variant="ghost" className={button} disabled={busy} onClick={() => (index === 0 ? go('start') : go('item', index - 1))}>
          {t('approvals.guide.back', 'Back')}
        </Button>
      </>
    );
  } else {
    body = (
      <>
        <Heading id={titleId} innerRef={heading}>
          {kept.length > 0
            ? t('approvals.guide.ask', '{title}?').replace('{title}', titleFor(kept.length))
            : open.length > 0
              ? t('approvals.guide.nothingKept', 'Nothing is kept yet')
              : t('approvals.guide.leftAllOut', 'You left them all out')}
        </Heading>
        <ul aria-label={t('approvals.items.label', 'What is in this list')} className="m-0 list-none divide-y divide-border rounded-control border border-divider p-0">
          {items.map((row, at) => {
            const id = `proposal-${proposal.id}-check-${row.item}`;
            const keep = choices[row.item]?.keep ?? null;
            const locked = mustOpen(row.item);
            return (
              <li key={row.item} className="flex min-h-12 items-center gap-3 px-3">
                <label htmlFor={id} className={cn('flex min-h-12 min-w-0 flex-1 items-center gap-3 py-2', locked ? 'text-muted-foreground' : 'cursor-pointer')}>
                  <Checkbox id={id} checked={keep === true} disabled={busy || locked} onCheckedChange={(checked) => setSaved(set(row.item, { keep: checked === true }))} />
                  <span className="grid min-w-0 gap-0.5">
                    <span className="wrap-anywhere"><bdi>{nameOf(row)}</bdi></span>
                    <span className="text-sm text-muted-foreground">
                      {locked && keep !== false
                        ? t('approvals.guide.openFirst', 'Open it first')
                        : keep
                          ? t('approvals.guide.kept', 'Keep')
                          : t('approvals.guide.leftOut', 'Left out')}
                    </span>
                  </span>
                </label>
                <Button
                  variant="link"
                  className="shrink-0 px-0 max-sm:min-h-12"
                  disabled={busy}
                  aria-label={t('approvals.guide.openNamed', 'Open: {name}').replace('{name}', nameOf(row))}
                  onClick={() => go('item', at)}
                >
                  {t('approvals.guide.open', 'Open')}
                </Button>
              </li>
            );
          })}
        </ul>
        {open.length > 0 && (
          <p id={`${titleId}-open`} role="status" className="m-0 text-sm text-muted-foreground">
            {counted(open.length, {
              one: t('approvals.guide.stillOpen.one', '{n} still needs you to open it and choose.'),
              two: t('approvals.guide.stillOpen.two', '{n} still need you to open them and choose.'),
              few: t('approvals.guide.stillOpen.few', '{n} still need you to open them and choose.'),
              other: t('approvals.guide.stillOpen.other', '{n} still need you to open them and choose.'),
            }).replace('{n}', String(open.length))}
          </p>
        )}
        <p className="m-0 text-sm text-muted-foreground">
          {windowWords
            ? t('approvals.guide.undoEach', 'Each can be undone for {window}').replace('{window}', windowWords)
            : t('approvals.guide.noUndo', 'None of these can be undone in Whity')}
        </p>
        <div className="grid gap-2">
          {kept.length === 0 && open.length === 0 ? (
            <Button variant="outline" className={button} disabled={busy} onClick={onDecline}>
              {t('approvals.guide.declineAll', 'Decline all')}
            </Button>
          ) : open.length > 0 ? (
            <Button className={button} disabled={busy} onClick={goThrough}>
              {t('approvals.guide.goThroughRest', 'Go through the rest')}
            </Button>
          ) : (
            <Button className={button} disabled={busy} onClick={() => onApprove(kept)}>
              {t('approvals.list.approveN', 'Approve {count}').replace('{count}', String(kept.length))}
            </Button>
          )}
          <Button
            variant="ghost"
            className={button}
            disabled={busy}
            onClick={() => {
              // What was read stays read; only the choices start again.
              setSaved(Object.fromEntries(Object.entries(choices).filter(([, one]) => one.opened).map(([item, one]) => [item, { ...one, keep: null }])));
              go('item', 0);
            }}
          >
            {t('approvals.guide.again', 'Go through them again')}
          </Button>
          <Button variant="ghost" className={button} disabled={busy} onClick={() => go('start')}>
            {t('approvals.guide.back', 'Back')}
          </Button>
        </div>
      </>
    );
  }

  return (
    <article
      ref={card}
      aria-labelledby={titleId}
      data-slot="list-review"
      className="scroll-mt-[calc(var(--shell-top,0px)+0.5rem)] grid max-w-[560px] grid-cols-[minmax(0,1fr)] gap-4 rounded-card border-[1.5px] border-dashed border-brand/60 bg-card p-4 wrap-anywhere text-card-foreground max-sm:text-[1.0625rem]"
    >
      <header className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
        <ActorChip kind="agent" name={agentName(proposal, words)} onBehalfOf labels={{ forYou: forYou(proposal) }} />
        {askedAt && <span>{askedAt}</span>}
      </header>
      {body}
      {proposal.permissions.length > 0 && (
        <TechnicalDetails>
          <span className="text-sm text-muted-foreground">
            {t('approvals.uses', 'Uses')}{' '}
            {proposal.permissions.map((permission) => (
              <code key={permission} className="me-1 rounded-sm bg-muted px-1 font-mono text-xs text-foreground">{permission}</code>
            ))}
          </span>
        </TechnicalDetails>
      )}
    </article>
  );
}

function Heading({ id, innerRef, children }: { id: string; innerRef: React.Ref<HTMLHeadingElement>; children: ReactNode }) {
  return (
    <h3 id={id} ref={innerRef} tabIndex={-1} className="m-0 text-lg leading-snug font-semibold text-balance outline-none">
      {children}
    </h3>
  );
}

function Rows({ rows }: { rows: ReadableChange[] }) {
  if (rows.length === 0) return null;
  return (
    <dl className="m-0 grid grid-cols-[minmax(0,1fr)] gap-2">
      {rows.map((change, index) => (
        <div key={index} className="min-w-0">
          <dt className="text-sm text-muted-foreground">{change.label}</dt>
          <dd className="m-0">
            {change.before != null && (
              <>
                <bdi className="text-muted-foreground line-through">{change.before}</bdi> <span className="inline-block rtl:-scale-x-100">→</span>{' '}
              </>
            )}
            <bdi className="whitespace-pre-wrap">{change.after}</bdi>
            <OtherLanguages others={change.others} />
          </dd>
        </div>
      ))}
    </dl>
  );
}
