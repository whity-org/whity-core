'use client';

/**
 * What happened to the files of one question since the version a reviewer last acted
 * on (WHIT-2337, docs/design/components/TplReviewFiles). The same rows on the easy
 * review pages and on the full one. The server decides what each file is.
 */
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { FileFacts } from '@/components/files/file-row';
import { SHOWN, useOpenedCopy } from '@/components/guided-review/file-answer';
import { apiFetch } from '@/lib/api/client';

export interface ReviewedFile {
  id: number;
  filename: string | null;
  content_type: string;
  byte_size: number;
}

export interface ChangedFile extends ReviewedFile {
  status: 'new' | 'replaced' | 'removed' | 'unchanged';
  /** On a replaced one: the file the reviewer saw. */
  earlier: ReviewedFile | null;
}

const TAG: Record<ChangedFile['status'], string> = {
  new: 'bg-success-tint text-success-text',
  replaced: 'bg-primary-tint text-primary-tint-foreground',
  removed: 'bg-error-tint text-error-text',
  unchanged: 'bg-muted text-muted-foreground',
};

const ROW = 'grid items-center gap-x-3 gap-y-1 sm:grid-cols-[minmax(0,1fr)_auto]';

export function ChangedFiles({ label, files, address, since }: {
  /** The question, for somebody who hears the list. */
  label: string;
  files: readonly ChangedFile[];
  /** Where this application's files are read from. */
  address: string;
  /** The version they last acted on, and when it was sent. */
  since: { seen_version: number | null; seen_at?: string };
}) {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  const word = {
    new: t('changedFiles.new', 'New'),
    replaced: t('changedFiles.replaced', 'Replaced'),
    removed: t('changedFiles.removed', 'Removed'),
    unchanged: t('changedFiles.unchanged', 'Unchanged'),
  };
  const count = (status: ChangedFile['status']) => files.filter((file) => file.status === status).length;
  const counts = [
    count('new') > 0 && t('changedFiles.count.new', '{count} new', { count: count('new') }),
    count('replaced') > 0 && t('changedFiles.count.replaced', '{count} replaced', { count: count('replaced') }),
    count('removed') > 0 && t('changedFiles.count.removed', '{count} removed', { count: count('removed') }),
    count('unchanged') > 0 && t('changedFiles.count.unchanged', '{count} unchanged', { count: count('unchanged') }),
  ].filter((one) => one !== false);
  const version = since.seen_version;
  const sent = date(since.seen_at);

  return (
    <div data-slot="changed-files" className="grid gap-3">
      <p className="text-sm text-muted-foreground">{counts.join(t('changedFiles.and', ', '))}</p>
      <ul aria-label={label} className="divide-y divide-border overflow-hidden rounded-card border border-border bg-card">
        {files.map((file) => (
          <li key={file.id} className="grid gap-2 px-3.5 py-3">
            <div className={ROW}>
              <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                  <Badge className={`h-auto min-h-5 leading-normal max-sm:text-sm ${TAG[file.status]}`}>{word[file.status]}</Badge>
                  <FileFacts name={file.filename ?? ''} size={file.byte_size} />
                </div>
                <FileName file={file} className="font-semibold" />
              </div>
              <OpenFile file={file} address={address} earlier={file.status === 'removed'} />
            </div>
            {file.earlier !== null && (
              <div className={`${ROW} border-s-[3px] border-border ps-3`}>
                <div className="min-w-0">
                  <p className="text-sm text-muted-foreground">{t('changedFiles.earlier', 'Earlier file')}</p>
                  <FileName file={file.earlier} />
                  <FileFacts name={file.earlier.filename ?? ''} size={file.earlier.byte_size} />
                </div>
                <OpenFile file={file.earlier} address={address} earlier />
              </div>
            )}
          </li>
        ))}
      </ul>
      {version !== null && files.some((file) => file.status === 'replaced' || file.status === 'removed') && (
        <p className="text-sm text-muted-foreground">
          {sent === null
            ? t('changedFiles.from', 'From version {version}.', { version })
            : t('changedFiles.fromDate', 'From version {version}, {date}.', { version, date: sent })}{' '}
          {t('changedFiles.kept', 'Earlier files are kept with the earlier version of the application.')}
        </p>
      )}
    </div>
  );
}

function FileName({ file, className = '' }: { file: ReviewedFile; className?: string }) {
  const t = useTranslation('documents');

  return (
    <p data-private="" className={`[overflow-wrap:anywhere] ${className}`}>
      <bdi>{file.filename ?? t('subject.attachedFile', 'attached file')}</bdi>
    </p>
  );
}

/** In a window of its own; a kind the browser doesn't show is saved with its name. */
function OpenFile({ file, address, earlier }: { file: ReviewedFile; address: string; earlier: boolean }) {
  const t = useTranslation('documents');
  const name = file.filename ?? t('subject.attachedFile', 'attached file');
  const shown = SHOWN.includes(file.content_type);
  const { busy, failed, open } = useOpenedCopy(() => apiFetch(`${address}/${file.id}`), file.content_type, shown, shown ? undefined : name);
  const label = earlier ? t('changedFiles.openEarlier', 'Open earlier file') : t('changedFiles.open', 'Open file');

  return (
    <>
      <Button
        type="button"
        variant="ghost"
        loading={busy}
        aria-label={`${label} ${name}`}
        className="min-h-12 justify-self-start px-2 text-sm text-link max-sm:-ms-2 max-sm:text-base"
        onClick={() => void open()}
      >
        {label}
      </Button>
      {failed && (
        <p role="alert" className="text-sm text-error-text sm:col-span-2">
          {t('changedFiles.failed', 'The file did not open. Try again.')}
        </p>
      )}
    </>
  );
}
