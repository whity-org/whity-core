'use client';

/**
 * Everything in the workspace that waits for an approval, worst first (WHIT-2133):
 * what nobody can answer, then what is latest, then the oldest. An administrator
 * reminds whoever has it, or hands it over to somebody else.
 *
 * Looking after an item is not reading it: without a title it is "A form" or "A
 * document". On a phone each row has one button, and what can be done opens from
 * the bottom of the screen.
 */

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { AccessDeniedPanel, AreaError, EmptyFiltered, LoadingRows } from '@whity/ui/page-states';
import { usePhoneWidth } from '@whity/ui/phone-tab-bar';
import { SearchField } from '@whity/ui/search-field';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import type { components } from '@whity/api-client';
import { AdminHeader } from '@/components/admin/admin-header';
import { FieldSelect } from '@/components/field-select';
import { QuietLine } from '@/components/inbox/quiet-line';
import { Pagination } from '@/components/ui/pagination';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { EndIt, MoveTo } from './route-stuck';

type Waiting = components['schemas']['WaitingApproval'];
type Person = Waiting['people'][number];
type Page = components['schemas']['WaitingApprovalsResponse'];

const EVERYBODY = 'everybody';
const SEARCH_WAIT_MS = 250;

const keyOf = (row: Waiting) => `${row.route_id}:${row.step_id}:${row.people[0]?.item_id ?? 0}`;

function useWaiting(words: string, late: boolean, person: string, page: number) {
  const [view, setView] = useState<Page | null>(null);
  const [failed, setFailed] = useState<'denied' | 'failed' | null>(null);
  const [version, setVersion] = useState(0);
  const again = useCallback(() => setVersion((current) => current + 1), []);

  useEffect(() => {
    let current = true;
    const wait = setTimeout(
      () => {
        void (async () => {
          try {
            const query = { ...(words === '' ? {} : { q: words }), ...(late ? { late: true } : {}), ...(person === EVERYBODY ? {} : { person: Number(person) }), page };
            const { data, response } = await api.GET('/api/v1/routes/waiting', { params: { query } });
            if (!current) return;
            if (!response.ok || data === undefined) {
              setFailed(response.status === 403 ? 'denied' : 'failed');
              return;
            }
            setFailed(null);
            setView(data);
          } catch {
            if (current) setFailed('failed');
          }
        })();
      },
      words === '' ? 0 : SEARCH_WAIT_MS
    );
    return () => {
      current = false;
      clearTimeout(wait);
    };
  }, [words, late, person, page, version]);

  return { view, failed, again };
}

export function WaitingApprovals() {
  const t = useTranslation('documents');
  const [words, setWords] = useState('');
  // The administrators' notice of what became late leads here with it chosen.
  const [late, setLate] = useState(useSearchParams().get('show') === 'late');
  const [person, setPerson] = useState(EVERYBODY);
  const [page, setPage] = useState(1);
  const search = words.trim();
  const { view, failed, again } = useWaiting(search, late, person, page);
  const [open, setOpen] = useState<{ row: Waiting; act: 'people' | 'move' | 'end'; person?: Person } | null>(null);
  const remind = useRemind(again);
  const filtered = search !== '' || late || person !== EVERYBODY;

  // The last row of the last page was dealt with: show the page before it.
  const pages = view === null ? 1 : Math.max(1, Math.ceil(view.pagination.total / view.pagination.per_page));
  if (view !== null && view.pagination.page === page && page > pages) setPage(pages);

  function narrow(change: () => void) {
    setPage(1);
    change();
  }

  const list = () => {
    if (failed === 'failed') {
      return <AreaError message={t('waiting.error', 'What is waiting could not be loaded.')} retryLabel={t('waiting.retry', 'Try again')} onRetry={again} />;
    }
    if (view === null) {
      return <LoadingRows headers={[t('waiting.what', 'What'), t('waiting.with', 'With whom')]} label={t('waiting.loading', 'Loading what is waiting')} />;
    }
    if (view.data.length === 0) {
      return filtered ? (
        <EmptyFiltered
          title={t('waiting.emptyFiltered', 'Nothing matches')}
          clearLabel={t('waiting.clear', 'Show everything')}
          onClear={() =>
            narrow(() => {
              setWords('');
              setLate(false);
              setPerson(EVERYBODY);
            })
          }
        />
      ) : (
        <QuietLine>{t('waiting.empty', 'Nothing is waiting for approval.')}</QuietLine>
      );
    }
    return (
      <>
        {view.too_many && <p className="text-sm text-muted-foreground">{t('waiting.tooMany', 'Many titles match. Type more of the title to find the rest.')}</p>}
        <ul className="divide-y divide-border rounded-card border border-border" aria-label={t('waiting.title', 'Waiting for approval')}>
          {view.data.map((row) => (
            <WaitingRow
              key={keyOf(row)}
              row={row}
              reminding={remind.busy}
              onRemind={(one) => void remind.send(row, one)}
              onOpen={(act, one) => setOpen({ row, act, person: one })}
            />
          ))}
        </ul>
        <Pagination
          page={page}
          perPage={view.pagination.per_page}
          total={view.pagination.total}
          onPageChange={setPage}
          entriesLabel={(total) => (total === 1 ? t('waiting.countOne', '1 waiting') : t('waiting.count', '{count} waiting', { count: total }))}
        />
      </>
    );
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('waiting.title', 'Waiting for approval')}
        description={t('waiting.description', 'Who has it and since when. Remind them, or hand it over to somebody else.')}
      />
      {failed === 'denied' ? (
        <AccessDeniedPanel
          title={t('waiting.denied.title', 'You can’t see what waits for everybody')}
          description={t('waiting.denied.description', 'What waits for you is in your inbox.')}
        />
      ) : (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <div className="min-w-0 flex-1 basis-60">
              <SearchField
                value={words}
                onValueChange={(value) => narrow(() => setWords(value))}
                label={t('waiting.search', 'Search by name or title')}
                placeholder={t('waiting.search', 'Search by name or title')}
                clearLabel={t('waiting.search.clear', 'Clear the search')}
              />
            </div>
            <div className="w-full space-y-1 sm:w-56">
              <label htmlFor="waiting-person" className="text-sm font-medium">
                {t('waiting.person', 'Waiting for')}
              </label>
              <FieldSelect
                id="waiting-person"
                value={person}
                className="w-full max-sm:h-12"
                options={[{ value: EVERYBODY, label: t('waiting.everybody', 'Everybody') }, ...(view?.holders ?? []).map((one) => ({ value: String(one.id), label: one.name === '' ? t('where.somebody', 'Somebody') : one.name }))]}
                onChange={(value) => narrow(() => setPerson(value))}
              />
            </div>
            <label className="flex h-10 items-center gap-2 text-sm font-medium max-sm:h-12">
              <Switch checked={late} onCheckedChange={(checked) => narrow(() => setLate(checked))} />
              {view === null ? t('waiting.onlyLate', 'Only late') : t('waiting.onlyLateCount', 'Only late ({count})', { count: view.late })}
            </label>
          </div>
          <div className="space-y-4">{list()}</div>
        </>
      )}
      {open?.act === 'people' && (
        <PeopleOf
          row={open.row}
          reminding={remind.busy}
          onRemind={(one) => void remind.send(open.row, one)}
          onHandOver={(one) => setOpen({ row: open.row, act: 'move', person: one })}
          onClose={() => setOpen(null)}
        />
      )}
      {open?.act === 'move' && (
        <MoveTo
          routeId={open.row.route_id}
          stepId={open.row.step_id}
          toChange={open.row.sent_back}
          from={open.person === undefined ? undefined : { itemId: open.person.item_id, name: open.person.name }}
          onClose={() => setOpen(null)}
          onChanged={again}
          onEnd={open.person === undefined && open.row.can_end ? () => setOpen({ row: open.row, act: 'end' }) : undefined}
        />
      )}
      {open?.act === 'end' && <EndIt routeId={open.row.route_id} withdraws={open.row.can_move} onClose={() => setOpen(null)} onChanged={again} />}
    </div>
  );
}

function useRemind(again: () => void) {
  const t = useTranslation('documents');
  const { addToast } = useToast();
  const [busy, setBusy] = useState<number | null>(null);

  async function send(row: Waiting, person: Person) {
    const failed = t('waiting.remind.failed', 'The reminder could not be sent. Try again.');
    setBusy(person.item_id);
    try {
      const { data, error, response } = await api.POST('/api/v1/routes/{routeId}/remind', { params: { path: { routeId: row.route_id } }, body: { item_id: person.item_id } });
      if (response.ok && data !== undefined) {
        const who = data.data.name;
        addToast(
          data.data.stands_in
            ? t('waiting.remind.standIn', '{name} is away. {standIn} stands in, and was reminded.', { name: person.name, standIn: who })
            : t('waiting.remind.done', '{name} was reminded.', { name: who }),
          'success'
        );
        return;
      }
      const code = (error as { details?: { code?: unknown }; code?: unknown } | null | undefined)?.code ?? (error as { details?: { code?: unknown } } | null | undefined)?.details?.code;
      if (code === 'reminded') {
        addToast(t('waiting.remind.already', '{name} was already reminded in the last day.', { name: person.name }), 'info');
        return;
      }
      addToast(
        code === 'answered'
          ? t('waiting.remind.answered', 'It was answered or moved just now.')
          : code === 'gone'
            ? t('waiting.remind.gone', '{name} has no access any more. Hand it over to somebody else.', { name: person.name })
            : code === 'yours'
              ? t('waiting.remind.yours', 'You stand in for {name}, so it waits for you.', { name: person.name })
              : failed,
        'error'
      );
      if (code === 'answered' || code === 'gone') again();
    } catch {
      addToast(failed, 'error');
    } finally {
      setBusy(null);
    }
  }

  return { busy, send };
}

function useWords(row: Waiting) {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  const form = row.subject_type === 'form_submission';
  const title = row.title ?? (form ? t('waiting.aForm', 'A form') : t('waiting.aDocument', 'A document'));
  const name = (one: Person) => (one.name === '' ? t('where.somebody', 'Somebody') : one.name);
  const others = row.people_total - 1;
  // WHIT-2134: whoever answers for them while they are away.
  const withStandIn = (one: Person) =>
    !one.stand_in
      ? name(one)
      : others === 0 && row.stage === null
        ? t('where.standsIn', '{name}, {standIn} stands in', { name: name(one), standIn: one.stand_in })
        : t('where.standsInAmong', '{name} ({standIn} stands in)', { name: name(one), standIn: one.stand_in });
  const who =
    row.people.length === 0
      ? ''
      : others === 0
        ? withStandIn(row.people[0])
        : others === 1
          ? t('waiting.two', '{one} and {two}', { one: withStandIn(row.people[0]), two: withStandIn(row.people[1] ?? row.people[0]) })
          : t('waiting.andMore', '{name} and {count} more', { name: withStandIn(row.people[0]), count: others });
  const lateWord = (days: number) => (days === 1 ? t('waiting.lateOne', 'Late by 1 day') : t('waiting.late', 'Late by {count} days', { count: days }));
  return { title, name, withStandIn, who, lateWord, since: date(row.since) };
}

function WaitingRow({
  row,
  reminding,
  onRemind,
  onOpen,
}: {
  row: Waiting;
  reminding: number | null;
  onRemind: (person: Person) => void;
  onOpen: (act: 'people' | 'move' | 'end', person?: Person) => void;
}) {
  const t = useTranslation('documents');
  const phone = usePhoneWidth();
  const { title, who, lateWord, since } = useWords(row);
  const one = row.people_total === 1 ? row.people[0] : undefined;
  const acts = row.people.some((person) => person.can_remind || person.can_hand_over);

  return (
    <li className="flex flex-wrap items-center gap-x-4 gap-y-3 p-4" data-testid="waiting-row">
      <div className="min-w-0 flex-1 basis-72 space-y-1">
        <div className="flex flex-wrap items-center gap-2">
          {row.subject_id === null ? (
            <span className="text-base font-medium text-muted-foreground">{title}</span>
          ) : (
            <Link href={`/admin/routes/${row.subject_type}/${row.subject_id}`} className="inline-flex min-w-0 items-center text-base font-medium break-words text-foreground underline-offset-4 hover:underline max-sm:min-h-12">
              <bdi>{title}</bdi>
            </Link>
          )}
          {row.stuck ? (
            <Badge variant="destructive">{t('waiting.stuck', 'Nobody can answer')}</Badge>
          ) : (
            row.late_by > 0 && <Badge variant="warning">{lateWord(row.late_by)}</Badge>
          )}
        </div>
        <p className="text-sm text-muted-foreground">
          {row.sent_back
            ? t('waiting.sentBack', 'Sent back to {who}, who has no access any more', { who })
            : row.stage === null
              ? t('waiting.withWho', 'With {who}', { who })
              : t('waiting.withAt', 'With {who} at "{step}"', { who, step: row.stage })}
          {since !== null && <> · {t('waiting.since', 'since {when}', { when: since })}</>}
        </p>
      </div>
      <div className="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
        {row.stuck ? (
          <>
            {row.can_move && (
              <Button variant="outline" className="max-sm:h-12" onClick={() => onOpen('move')} aria-label={t('waiting.moveIt', 'Move "{title}" to somebody', { title })}>
                {t('where.move', 'Move it to somebody')}
              </Button>
            )}
            {row.can_end && (
              <Button variant="outline" className="max-sm:h-12" onClick={() => onOpen('end')} aria-label={t('waiting.endIt', 'End "{title}"', { title })}>
                {t('where.end', 'End it')}
              </Button>
            )}
          </>
        ) : one === undefined || phone ? (
          acts && (
            <Button variant="outline" className="max-sm:h-12" onClick={() => onOpen('people')} aria-label={t('waiting.chooseFor', 'Remind or hand over: {title}', { title })}>
              {t('waiting.choose', 'Remind or hand over')}
            </Button>
          )
        ) : (
          <PersonActions person={one} title={title} reminding={reminding} onRemind={onRemind} onHandOver={(person) => onOpen('move', person)} />
        )}
      </div>
    </li>
  );
}

function PersonActions({
  person,
  title,
  reminding,
  onRemind,
  onHandOver,
}: {
  person: Person;
  title: string;
  reminding: number | null;
  onRemind: (person: Person) => void;
  onHandOver: (person: Person) => void;
}) {
  const t = useTranslation('documents');
  const { name } = person;
  return (
    <>
      {person.can_remind && (
        <Button
          variant="outline"
          className="max-sm:h-12"
          loading={reminding === person.item_id}
          disabled={reminding !== null}
          onClick={() => onRemind(person)}
          aria-label={t('waiting.remindWho', 'Remind {name} of "{title}"', { name, title })}
        >
          {t('waiting.remind', 'Remind')}
        </Button>
      )}
      {person.can_hand_over && (
        <Button variant="outline" className="max-sm:h-12" onClick={() => onHandOver(person)} aria-label={t('waiting.handOverFrom', 'Hand over "{title}" from {name}', { name, title })}>
          {t('waiting.handOver', 'Hand over')}
        </Button>
      )}
    </>
  );
}

/** Everybody one step waits for, each with what can be done. From the bottom on a phone. */
function PeopleOf({
  row,
  reminding,
  onRemind,
  onHandOver,
  onClose,
}: {
  row: Waiting;
  reminding: number | null;
  onRemind: (person: Person) => void;
  onHandOver: (person: Person) => void;
  onClose: () => void;
}) {
  const t = useTranslation('documents');
  const { title, withStandIn, lateWord } = useWords(row);
  const hidden = row.people_total - row.people.length;
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-slot="waiting-people">
        <DialogHeader>
          <DialogTitle>
            <bdi>{title}</bdi>
          </DialogTitle>
          <DialogDescription>{t('waiting.people', 'A reminder goes once a day. Handing over needs a reason.')}</DialogDescription>
        </DialogHeader>
        <ul className="divide-y divide-border">
          {row.people.map((person) => (
            <li key={person.item_id} className="flex flex-wrap items-center gap-3 py-3">
              <div className="min-w-0 flex-1 basis-40">
                <p className="text-sm font-medium">
                  {/* With a stand-in it is a sentence, read the way the page is. */}
                  {person.stand_in ? withStandIn(person) : <bdi>{withStandIn(person)}</bdi>}
                </p>
                {(person.late_by > 0 || !person.can_answer) && (
                  <p className="text-sm text-muted-foreground">{person.can_answer ? lateWord(person.late_by) : t('waiting.noAccess', 'No access any more')}</p>
                )}
              </div>
              <div className="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
                <PersonActions person={person} title={title} reminding={reminding} onRemind={onRemind} onHandOver={onHandOver} />
              </div>
            </li>
          ))}
        </ul>
        {hidden > 0 && <p className="text-sm text-muted-foreground">{t('waiting.peopleMore', 'And {count} more.', { count: hidden })}</p>}
        <DialogFooter>
          <Button variant="outline" className="max-sm:h-12" onClick={onClose}>
            {t('waiting.close', 'Close')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
