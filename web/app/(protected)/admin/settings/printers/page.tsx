'use client';

import { useEffect, useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { PRINTERS_MANAGE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { ago } from '../connections/connections-shared';
import { AddComputerSheet } from './add-computer-sheet';
import { PrinterSheet } from './printer-sheet';
import { isOpen, kindText, spaced, stateText, type ManagedPrinter, type PrintComputer, type PrintingOverview } from './printers-shared';

/** How often the page looks again while something is about to change by itself. */
const LOOK_AGAIN_MS = 3000;

/**
 * Settings › Printers (WHIT-2155): the computers that print for Whity, so
 * anyone allowed can press Print in a browser or on a phone and the paper comes
 * out at the counter. Off until someone turns it on; each computer is let in by
 * hand, and each printer is off until it has a name and a role.
 */
export default function PrintersPage() {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const { has, loading: capabilitiesLoading } = useCapabilities();
  const allowed = has(PRINTERS_MANAGE);
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<ManagedPrinter | null>(null);
  const [removing, setRemoving] = useState<PrintComputer | null>(null);
  const [turningOff, setTurningOff] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);

  const printing = useFetch<PrintingOverview | null>(async () => {
    if (!allowed) return null;
    const response = await apiFetch('/api/v1/printing');
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: PrintingOverview }).data;
  }, [allowed]);
  const { data, refetchSilent } = printing;

  // A computer that was just let in sends its printers a moment later.
  const watching =
    adding ||
    (data?.jobs ?? []).some(isOpen) ||
    (data?.computers ?? []).some((c) => c.status === 'waiting' || (c.status === 'online' && c.printers.length === 0));
  useEffect(() => {
    if (!watching) return;
    const timer = setInterval(() => void refetchSilent(), LOOK_AGAIN_MS);
    return () => clearInterval(timer);
  }, [watching, refetchSilent]);

  if (!capabilitiesLoading && !allowed) {
    return <AccessDenied description={t('printers.accessDenied', 'You need permission to manage printers to open this page. An owner can give it to you.')} />;
  }

  /** Calls the server and looks again; true when it worked. */
  const run = async (what: string, path: string, method: string, body: unknown, failed: string): Promise<boolean> => {
    setBusy(what);
    try {
      const response = await apiFetch(`/api/v1/printing${path}`, {
        method,
        ...(body === undefined ? {} : { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }),
      });
      if (!response.ok) throw new Error('refused');
      return true;
    } catch {
      addToast(failed, 'error');
      return false;
    } finally {
      setBusy(null);
      void refetchSilent();
    }
  };
  const turn = (on: boolean) => run('switch', '', 'PATCH', { on }, t('printers.switchFailed', 'That wasn’t saved. Try again.'));

  // One filled button on the page: letting a waiting computer in comes first.
  const add = (
    <Button variant={(data?.computers ?? []).some((c) => c.status === 'waiting') ? 'outline' : 'default'} className="gap-1" onClick={() => setAdding(true)} data-testid="add-computer">
      <Icon name="plus" size={16} />
      {t('printers.add.title', 'Add a computer')}
    </Button>
  );

  return (
    <div className="mx-auto max-w-5xl space-y-8 px-4 pb-16 md:px-0">
      <AdminHeader
        title={t('printers.title', 'Printers')}
        description={t('printers.description', 'Press Print in {product} on any device, and it comes out on a printer you choose.')}
        action={data?.on && data.computers.length > 0 ? add : undefined}
      />

      {printing.error !== null && data === null && (
        <Alert variant="destructive">
          <AlertDescription>{t('printers.loadFailed', 'The printers could not be loaded. Reload the page to try again.')}</AlertDescription>
        </Alert>
      )}
      {data === null && printing.error === null && <div className="h-32 animate-pulse rounded-lg bg-muted/40" data-testid="printers-loading" />}

      {data !== null && (
        <>
          <label className="flex min-h-12 items-center gap-3 rounded-lg border border-border px-4 py-3">
            <Switch checked={data.on} disabled={busy === 'switch'} onCheckedChange={(on) => (on ? void turn(true) : setTurningOff(true))} data-testid="printing-on" />
            <span>
              <span className="block font-medium">{t('printers.switch', 'Print from {product}')}</span>
              <span className="block text-sm text-muted-foreground">
                {data.on
                  ? t('printers.switchOn', 'Only on the computers and printers you allow below.')
                  : t('printers.switchOff', 'Off. No computer prints for this workspace.')}
              </span>
            </span>
          </label>

          {data.on && data.computers.length === 0 && (
            <EmptyState
              icon={<Icon name="print" size={24} />}
              title={t('printers.empty.title', 'No computers yet')}
              description={t('printers.empty.description', 'Add the computer your printer is connected to. It has to be on when someone prints.')}
              action={add}
              data-testid="printers-empty"
            />
          )}

          {data.computers.map((computer) => (
            <section key={computer.id} aria-labelledby={`computer-${computer.id}`} className="rounded-lg border border-border" data-testid={`computer-${computer.id}`}>
              <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                <div className="min-w-0 flex-1">
                  <h2 id={`computer-${computer.id}`} className="flex flex-wrap items-center gap-2 text-lg font-semibold">
                    <bdi>{computer.name}</bdi>
                    <Badge variant={computer.status === 'online' ? 'success' : 'secondary'}>
                      {computer.status === 'waiting'
                        ? t('printers.computer.waiting', 'Waiting for you')
                        : computer.status === 'online'
                          ? t('printers.computer.online', 'Online')
                          : t('printers.computer.offline', 'Offline')}
                    </Badge>
                  </h2>
                  {computer.status === 'offline' && computer.last_seen_at !== null && (
                    <p className="text-sm text-muted-foreground">{t('printers.computer.lastSeen', 'Last online {when}', { when: ago(computer.last_seen_at, t, dates) })}</p>
                  )}
                </div>
                {computer.status !== 'waiting' && (
                  <Button variant="outline" onClick={() => setRemoving(computer)} data-testid={`remove-${computer.id}`}>
                    {t('printers.computer.remove', 'Remove')}
                  </Button>
                )}
              </div>

              {computer.status === 'waiting' ? (
                <div className="space-y-4 border-t border-border px-4 py-4">
                  <p>{t('printers.approve.ask', 'Does the computer show this number too?')}</p>
                  <p dir="ltr" className="w-fit font-mono text-2xl font-semibold" data-testid="check-number">{spaced(computer.check_number ?? '')}</p>
                  <p className="text-sm text-muted-foreground">{t('printers.approve.hint', 'If the number is different, or you didn’t add a computer just now, choose “It’s not mine”.')}</p>
                  <div className="flex flex-wrap gap-2">
                    <Button
                      loading={busy === `approve-${computer.id}`}
                      onClick={async () => {
                        if (await run(`approve-${computer.id}`, `/computers/${computer.id}/approve`, 'POST', undefined, t('printers.approve.failed', 'That didn’t work. The computer may have waited too long: add it again.'))) {
                          setAdding(false);
                        }
                      }}
                      data-testid={`approve-${computer.id}`}
                    >
                      {t('printers.approve.yes', 'Same number, let it print')}
                    </Button>
                    <Button
                      variant="outline"
                      onClick={() => void run(`refuse-${computer.id}`, `/computers/${computer.id}`, 'DELETE', undefined, t('printers.remove.failed', 'The computer wasn’t removed. Try again.'))}
                      data-testid={`refuse-${computer.id}`}
                    >
                      {t('printers.approve.no', 'It’s not mine')}
                    </Button>
                  </div>
                </div>
              ) : computer.printers.length === 0 ? (
                <p className="border-t border-border px-4 py-4 text-sm text-muted-foreground">{t('printers.computer.none', 'This computer hasn’t shown any printers yet.')}</p>
              ) : (
                <ul className="divide-y divide-border border-t border-border">
                  {computer.printers.map((printer) => (
                    <PrinterRow
                      key={printer.id}
                      printer={printer}
                      last={data.jobs.find((job) => job.printer_id === printer.id && job.kind === 'test')}
                      offline={computer.status !== 'online'}
                      canTest={data.on && printer.on && !printer.missing}
                      testing={busy === `test-${printer.id}`}
                      onEdit={() => setEditing(printer)}
                      onTest={() =>
                        void run(`test-${printer.id}`, `/printers/${printer.id}/test`, 'POST', { key: crypto.randomUUID() }, t('printers.test.failed', 'The test page wasn’t sent. Try again.'))
                      }
                    />
                  ))}
                </ul>
              )}
            </section>
          ))}

          {data.jobs.length > 0 && (
            <section aria-labelledby="last-prints" className="space-y-3">
              <h2 id="last-prints" className="text-lg font-semibold">{t('printers.jobs.title', 'Last prints')}</h2>
              <ul className="divide-y divide-border rounded-lg border border-border" data-testid="last-prints">
                {data.jobs.map((job) => (
                  <li key={job.id} className="flex min-h-12 flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2 text-sm">
                    <span className="font-medium">{kindText(job.kind, t)}</span>
                    <bdi className="text-muted-foreground">{job.printer}</bdi>
                    <span className="min-w-0 flex-1 sm:text-end">{stateText(job, t)}</span>
                    <span className="whitespace-nowrap text-muted-foreground">{ago(job.created_at, t, dates)}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </>
      )}

      {adding && <AddComputerSheet onClose={() => setAdding(false)} />}
      {editing !== null && data !== null && (
        <PrinterSheet key={editing.id} printer={editing} roles={data.roles} onClose={() => setEditing(null)} onSaved={() => void refetchSilent()} />
      )}
      <ConfirmAction
        open={removing !== null}
        onOpenChange={() => setRemoving(null)}
        title={t('printers.remove.title', 'Remove {name}?', { name: removing?.name ?? '' })}
        description={t('printers.remove.description', 'It stops printing for {product} now, and what waits for it is cancelled. To use it again, add it with a new code.')}
        confirmLabel={t('printers.remove.confirm', 'Remove computer')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={async () => {
          if (removing !== null) {
            await run('remove', `/computers/${removing.id}`, 'DELETE', undefined, t('printers.remove.failed', 'The computer wasn’t removed. Try again.'));
          }
        }}
      />
      <ConfirmAction
        open={turningOff}
        onOpenChange={setTurningOff}
        title={t('printers.off.title', 'Turn off printing?')}
        description={t('printers.off.description', 'Nobody can print from {product} until you turn it on again, and what waits is cancelled. The computers stay connected.')}
        confirmLabel={t('printers.off.confirm', 'Turn off')}
        cancelLabel={t('connections.cancel', 'Cancel')}
        onConfirm={async () => {
          await turn(false);
        }}
      />
    </div>
  );
}

function PrinterRow({
  printer,
  last,
  offline,
  canTest,
  testing,
  onEdit,
  onTest,
}: {
  printer: ManagedPrinter;
  last: PrintingOverview['jobs'][number] | undefined;
  offline: boolean;
  canTest: boolean;
  testing: boolean;
  onEdit: () => void;
  onTest: () => void;
}) {
  const t = useTranslation('admin');
  return (
    <li className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3" data-testid={`printer-${printer.id}`}>
      <div className="min-w-0 flex-1 basis-56">
        <p className="flex flex-wrap items-center gap-2 font-medium">
          <bdi className="truncate">{printer.name ?? printer.system_name}</bdi>
          {printer.missing ? (
            <Badge variant="secondary">{t('printers.printer.missing', 'Not found')}</Badge>
          ) : (
            !printer.on && <Badge variant="secondary">{t('printers.printer.off', 'Off')}</Badge>
          )}
        </p>
        <p className="text-sm text-muted-foreground">
          {last !== undefined && printer.on
            ? `${printer.kind === 'label' ? t('printers.kind.testLabel', 'Test label') : kindText('test', t)}: ${last.state === 'waiting' && offline ? t('printers.job.offline', 'waiting, the computer is offline') : stateText(last, t)}`
            : kindText(printer.kind, t)}
        </p>
      </div>
      <div className="flex gap-2">
        {canTest && (
          <Button variant="outline" loading={testing} disabled={last !== undefined && isOpen(last)} onClick={onTest} data-testid={`test-${printer.id}`}>
            {printer.kind === 'label' ? t('printers.testLabel', 'Print a test label') : t('printers.test', 'Print a test page')}
          </Button>
        )}
        <Button variant="outline" onClick={onEdit} data-testid={`edit-${printer.id}`}>
          {printer.name === null ? t('printers.printer.setUp', 'Set up') : t('printers.printer.change', 'Change')}
        </Button>
      </div>
    </li>
  );
}
