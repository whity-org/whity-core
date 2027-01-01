'use client';

/**
 * "Download everything" (WHIT-1367, design section 36, MW.5) on an owner's
 * workspace page: ask for a copy, wait for it, download it for a week.
 *
 * The page can be left while it is made; the owners are told when it is ready.
 */

import { useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { formatBytes, formatCount } from '@/lib/billing/usage';
import { refusalCode } from '@/lib/workspaces/my-workspaces';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import type { components } from '@whity/api-client';
import { AreaError } from '@whity/ui/page-states';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type ExportState = components['schemas']['WorkspaceExportStateResponse']['data'];
type Copy = components['schemas']['WorkspaceExport'];

const LOOK_AGAIN_MS = 15_000;

/** Kept while the owner signs in again (see {@link useFreshSignInReturn}). */
interface Pending {
  action: 'export';
  workspaceId: number;
  check: IdentityCheck;
}

export function DownloadEverything({ workspaceId }: { workspaceId: number }) {
  const t = useTranslation('common');
  const checkProblem = useIdentityCheckProblem();
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const [newest, setNewest] = useState<ExportState | null>(null);
  const { data, error, refetch, refetchSilent } = useFetch<ExportState>(async () => {
    const { data: body, response } = await api.GET('/api/v1/me/workspaces/{workspaceId}/export', {
      params: { path: { workspaceId } },
      cache: 'no-store',
    });
    if (!response.ok || !body) throw new Error(`export ${response.status}`);
    setNewest(null);
    return body.data;
  }, [workspaceId]);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(
    setPending,
    (kept) => kept.action === 'export' && kept.workspaceId === workspaceId,
  );
  const [busy, setBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);

  const state = newest ?? data;
  const copy = state?.export ?? null;
  const isBeingMade = copy !== null && (copy.status === 'waiting' || copy.status === 'making');

  useEffect(() => {
    if (!isBeingMade) return;
    const timer = setInterval(() => void refetchSilent(), LOOK_AGAIN_MS);
    return () => clearInterval(timer);
  }, [isBeingMade, refetchSilent]);

  const refused = (problem: unknown) => {
    setPending(null);
    switch (refusalCode(problem)) {
      case 'export_running':
      case 'export_too_soon':
        // Another owner was first: the card says so once it is read again.
        void refetchSilent();
        return;
      default:
        addToast(checkProblem(problem) ?? t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.'), 'error');
    }
  };

  const ask = async () => {
    setBusy(true);
    let problem: unknown = null;
    const started = await startIdentityCheck(async () => {
      const answer = await api.POST('/api/v1/me/workspaces/{workspaceId}/export/identity-check', {
        params: { path: { workspaceId } },
      });
      problem = answer.error;
      return answer;
    });
    setBusy(false);
    if ('error' in started) {
      refused(problem);
      return;
    }
    setPending({ action: 'export', workspaceId, check: started.check });
  };

  const confirm = async (code: string) => {
    setBusy(true);
    setCodeError(null);
    try {
      const { data: body, error: problem, response } = await api.POST('/api/v1/me/workspaces/{workspaceId}/export', {
        params: { path: { workspaceId } },
        body: { code },
      });
      if (response.ok && body) {
        setPending(null);
        setNewest(body.data);
      } else if (isIdentityCheckFailure(problem)) {
        setCodeError(t('myWorkspaces.leave.wrongCode', 'That code is not right or has expired.'));
      } else {
        refused(problem);
      }
    } catch {
      refused(null);
    } finally {
      setBusy(false);
    }
  };

  const nextAt = state?.next_allowed_at ?? null;

  return (
    <Card data-testid="my-workspace-export">
      <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-48 space-y-1">
          <CardTitle>{t('myWorkspaces.export.title', 'Download everything')}</CardTitle>
          <CardDescription>
            {t(
              'myWorkspaces.export.text',
              'A ZIP of the workspace’s records, files and issued documents. It leaves out passwords and keys, and what you can’t read yourself, such as other people’s private chats.',
            )}
          </CardDescription>
        </div>
        {state !== null && !isBeingMade && (
          <Button variant="outline" loading={busy} disabled={nextAt !== null} onClick={() => void ask()}>
            {copy === null
              ? t('myWorkspaces.export.ask', 'Make a copy')
              : t('myWorkspaces.export.again', 'Make a new copy')}
          </Button>
        )}
      </CardHeader>
      <CardContent className="space-y-3 text-sm">
        {error ? (
          <AreaError
            message={t('myWorkspaces.export.loadError', 'Your copies could not be loaded.')}
            retryLabel={t('myWorkspaces.retry', 'Try again')}
            onRetry={() => void refetch()}
          />
        ) : state === null ? (
          <Skeleton className="h-10 w-full" />
        ) : (
          copy !== null && <CopyState copy={copy} workspaceId={workspaceId} />
        )}
        {nextAt !== null && (
          <p className="text-muted-foreground">
            {t('myWorkspaces.export.next', 'One copy a day. You can make the next one from {time}.', {
              time: dates.dateTime(nextAt) ?? '',
            })}
          </p>
        )}
      </CardContent>
      <ConfirmItsYouDialog
        check={pending?.check ?? null}
        busy={busy}
        error={codeError}
        resume={pending}
        signInOutcome={signInOutcome}
        onCancel={() => {
          setPending(null);
          setCodeError(null);
        }}
        onClearError={() => setCodeError(null)}
        onConfirm={(code) => void confirm(code)}
      />
    </Card>
  );
}

function CopyState({ copy, workspaceId }: { copy: Copy; workspaceId: number }) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const when = (at: string | null): string => dates.dateTime(at) ?? '';

  switch (copy.status) {
    case 'waiting':
    case 'making':
      return (
        <p role="status" data-testid="export-making">
          {t(
            'myWorkspaces.export.making',
            'Your copy is being made. A large workspace can take a few hours. You can leave this page: we tell you here and by email when it’s ready.',
          )}
        </p>
      );
    case 'ready':
      return (
        <div className="space-y-3" data-testid="export-ready">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="min-w-0 flex-1 basis-48">
              {t('myWorkspaces.export.ready', 'Ready: {size}, with {records} records and {files} files. Yours to download until {time}.', {
                size: formatBytes(copy.byte_size ?? 0),
                records: formatCount(copy.record_count ?? 0),
                files: formatCount(copy.file_count ?? 0),
                time: when(copy.expires_at),
              })}
            </p>
            <Button asChild>
              <a href={`/api/v1/me/workspaces/${workspaceId}/export/${copy.id}/file`} download>
                {t('myWorkspaces.export.download', 'Download')}
              </a>
            </Button>
          </div>
          {(copy.missing_files > 0 || copy.missing_plugins.length > 0) && (
            <div className="space-y-1" data-testid="export-missing">
              <p>{t('myWorkspaces.export.missing', 'Not everything is in it:')}</p>
              <ul className="list-disc space-y-1 ps-5">
                {copy.missing_files > 0 && (
                  <li>
                    {t('myWorkspaces.export.missingFiles', 'Files that could not be read: {count}. The README in the copy names them.', {
                      count: formatCount(copy.missing_files),
                    })}
                  </li>
                )}
                {copy.missing_plugins.length > 0 && (
                  <li>
                    {t('myWorkspaces.export.missingPlugins', 'Data of these plugins: {plugins}.', {
                      plugins: copy.missing_plugins.join(t('roles.summary.separator', ', ')),
                    })}
                  </li>
                )}
              </ul>
            </div>
          )}
        </div>
      );
    case 'failed':
      return (
        <p data-testid="export-failed">
          {copy.failure === 'no_space'
            ? t('myWorkspaces.export.noSpace', 'The last copy could not be made: the server has too little free space for it. Ask whoever runs this {product} to make room, then try again.')
            : t('myWorkspaces.export.failed', 'The last copy could not be made. Nothing in the workspace changed. Try again.')}
        </p>
      );
    case 'expired':
      return (
        <p className="text-muted-foreground" data-testid="export-expired">
          {t('myWorkspaces.export.expired', 'The last copy, of {time}, was removed after 7 days.', { time: when(copy.requested_at) })}
        </p>
      );
  }
}
