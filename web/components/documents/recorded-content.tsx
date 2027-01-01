'use client';

/**
 * What the version sent for approval contains (WHIT-2039): labelled values and
 * the lines, as the server recorded them, for every kind of request that has no
 * document and no form. The server writes the labels and the amounts; the page
 * says so when there is nothing it can show.
 */

import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@whity/ui/table';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { cn } from '@/lib/utils';

export type RecordedContent = NonNullable<components['schemas']['RoutesBySubjectResponse']['data']['subject']['content']>;
export type RecordedKind = RecordedContent['rows'][number]['kind'];

/** Amounts and numbers read left to right in both languages. */
const isFigure = (kind: RecordedKind) => kind === 'money' || kind === 'number';

export function RecordedValue({ kind, value }: { kind: RecordedKind; value: string }) {
  const dates = useDateDisplay();
  if (kind === 'date') return <>{dates.date(value) ?? '—'}</>;
  if (kind === 'time') return <>{dates.dateTime(value) ?? '—'}</>;
  return isFigure(kind) ? <bdi dir="ltr">{value}</bdi> : <bdi>{value}</bdi>;
}

export function RecordedContentCard({ content, version }: { content: RecordedContent | null; version: number | null }) {
  const t = useTranslation('documents');
  return (
    <Card>
      <CardHeader>
        <CardTitle>{t('subject.content', 'What was sent for approval')}</CardTitle>
        {content !== null && version !== null && <CardDescription>{t('subject.version', 'Version {number}', { number: version })}</CardDescription>}
      </CardHeader>
      <CardContent className="space-y-6">
        {content === null && (
          <p className="text-sm">{t('subject.content.none', 'The details of this request can’t be shown here. Read the record itself, or ask the person who sent it, before you decide.')}</p>
        )}
        {content !== null && content.rows.length > 0 && (
          <dl className="grid gap-4 sm:grid-cols-2">
            {content.rows.map((row, index) => (
              <div key={index} className="min-w-0 space-y-0.5">
                <dt className="text-sm text-muted-foreground">{row.label}</dt>
                <dd data-private="" className="text-sm font-medium break-words whitespace-pre-line">
                  <RecordedValue kind={row.kind} value={row.value} />
                </dd>
              </div>
            ))}
          </dl>
        )}
        {content?.table != null && (
          <Table aria-label={t('subject.content.table', 'Lines')}>
            <TableHeader>
              <TableRow>
                {content.table.columns.map((column, index) => (
                  <TableHead key={index} className={cn(isFigure(column.kind) && 'text-end')}>
                    {column.label}
                  </TableHead>
                ))}
              </TableRow>
            </TableHeader>
            <TableBody>
              {content.table.rows.map((cells, line) => (
                <TableRow key={line}>
                  {content.table?.columns.map((column, index) => (
                    <TableCell key={index} className={cn(isFigure(column.kind) ? 'text-end tabular-nums' : 'min-w-40 whitespace-normal break-words')}>
                      {cells[index] == null ? '—' : <RecordedValue kind={column.kind} value={cells[index] ?? ''} />}
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
        {content?.value_withheld && <p className="text-sm">{t('subject.content.withheld', 'You don’t have the right to see the value.')}</p>}
        {content != null && content.unshown.length > 0 && (
          <p className="text-sm">
            {t('subject.content.unshown', 'This can’t be shown here: {list}. Read it on the record itself, or ask the person who sent it.', { list: content.unshown.join(', ') })}
          </p>
        )}
      </CardContent>
    </Card>
  );
}
