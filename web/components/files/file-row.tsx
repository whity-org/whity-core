'use client';

/** One file in a list, the same everywhere files are added (WHIT-2078): its picture, its name, how it is, and what can be done. */

import type { ReactNode } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useFormattingLocale } from '@whity/features/i18n';
import { cn } from '@whity/ui/utils';
import { fileSize, isPicture, kindName } from '@/lib/files/check-file';

/** "1.2 MB", kept left to right inside an Arabic sentence. */
export function useFileSize(): (bytes: number) => string {
  const apart = useLeftToRight();

  // The number and its unit stay on one line.
  return (bytes) => apart(fileSize(bytes).replace(' ', '\u00a0'));
}

export function useLeftToRight(): (words: string) => string {
  const arabic = useFormattingLocale() === 'ar';

  return (words) => (arabic ? `\u2066${words}\u2069` : words);
}

export function FileList({ label, children }: { label: string; children: ReactNode }) {
  return (
    <ul aria-label={label} className="divide-y divide-border overflow-hidden rounded-card border border-border bg-card">
      {children}
    </ul>
  );
}

const THUMB = { plain: 'bg-muted text-muted-foreground', problem: 'bg-error-tint text-error-text', warning: 'bg-warning-tint text-warning-text' };

export function FileRow({
  name,
  url,
  tone = 'plain',
  status,
  children,
  actions,
  testId,
}: {
  name: string;
  /** A copy in this page, to show a picture small. */
  url?: string;
  tone?: keyof typeof THUMB;
  /** The small line under the name. */
  status?: ReactNode;
  /** What is wrong, or to be looked at. */
  children?: ReactNode;
  actions?: ReactNode;
  testId?: string;
}) {
  const picture = isPicture(name);

  return (
    <li
      data-testid={testId}
      className="grid min-h-16 grid-cols-[2.75rem_minmax(0,1fr)] items-center gap-x-3 gap-y-1 px-3 py-2.5 text-sm max-sm:text-base sm:grid-cols-[2.75rem_minmax(0,1fr)_auto]"
    >
      <span className={cn('grid size-11 place-items-center overflow-hidden rounded-control-sm', THUMB[tone], tone !== 'plain' && 'self-start')} data-private="">
        {tone === 'problem' ? (
          <Icon name="alert" size={20} aria-hidden />
        ) : picture && url !== undefined ? (
          // eslint-disable-next-line @next/next/no-img-element -- a copy in this browser's memory, which Next can't resize
          <img src={url} alt="" className="size-full object-cover" />
        ) : (
          <Icon name={picture ? 'image' : 'document'} size={20} aria-hidden />
        )}
      </span>
      <div className="min-w-0 space-y-0.5">
        <p className="font-medium [overflow-wrap:anywhere]">{name !== '' && <bdi>{name}</bdi>}</p>
        {status}
        {children}
      </div>
      {actions !== undefined && <div className="flex flex-wrap gap-x-1 max-sm:col-start-2 max-sm:-ms-1.5">{actions}</div>}
    </li>
  );
}

/** "PDF · 1.2 MB · Attached". */
export function FileFacts({ name, size, children }: { name?: string; size?: number; children?: ReactNode }) {
  const inWords = useFileSize();
  const parts: ReactNode[] = [name !== undefined ? kindName(name) : '', size !== undefined && size > 0 ? inWords(size) : ''].filter(Boolean).map((part) => <bdi key={part}>{part}</bdi>);
  if (children !== undefined) parts.push(children);

  // The dot stands before each part. At the start of a line it falls outside, so no line begins or ends with one.
  return (
    <div className="overflow-hidden text-xs text-muted-foreground max-sm:text-sm">
      <div className="-ms-4 flex flex-wrap items-center">
        {parts.map((part, at) => (
          <span key={at} className="relative ps-4">
            <span aria-hidden className="absolute inset-y-0 start-0 w-4 text-center">
              ·
            </span>
            {part}
          </span>
        ))}
      </div>
    </div>
  );
}

/** An action named with its file for a screen reader: "Remove Trade licence.pdf". */
export function FileAction({ label, name, onClick }: { label: string; name: string; onClick: () => void }) {
  return (
    <Button type="button" variant="ghost" size="sm" className="text-sm text-link max-sm:min-h-12 max-sm:min-w-12 max-sm:px-1.5 max-sm:text-base" aria-label={name === '' ? undefined : `${label} ${name}`} onClick={onClick}>
      {label}
    </Button>
  );
}
