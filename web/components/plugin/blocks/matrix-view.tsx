'use client';

import * as React from 'react';
import Link from 'next/link';
import {
  IconAlertTriangle,
  IconCircleCheck,
  IconCircleX,
  IconMinus,
  type Icon,
} from '@tabler/icons-react';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import {
  cellKey,
  formatMatrixNumber,
  matrixCellHref,
  stepBounds,
  type MatrixCell,
  type MatrixModel,
  type MatrixStatus,
  type MatrixStep,
} from '@/components/plugin/blocks/matrix-model';

/**
 * The `matrix` block's ready state (#2859): rows × columns with a toned cell
 * per value, sticky row and column headers, horizontal scroll, and a "Show as
 * table" view of the same cells as plain rows.
 *
 * Tones are tokens only. The sequential scale is lightness steps of the main
 * colour (register 2.7) mixed into the card, the darkest step the main colour
 * with its own foreground — the same steps the calendar year view uses (CV.7).
 * The status scale is the status tints, and every status cell also carries an
 * icon and its word (visually for the legend, `sr-only` in the cell), so a
 * tone is never the only thing that says what a cell means.
 *
 * Plugin strings (axis values, labels) are data and rendered verbatim; only
 * the renderer's own chrome is keyed.
 */

const STEP_STYLE: Record<MatrixStep, React.CSSProperties> = {
  0: {},
  1: { background: 'color-mix(in oklab, var(--primary) 15%, var(--card))' },
  2: { background: 'color-mix(in oklab, var(--primary) 35%, var(--card))' },
  3: { background: 'color-mix(in oklab, var(--primary) 60%, var(--card))' },
  4: { background: 'var(--primary)', color: 'var(--primary-foreground)' },
};

const STATUS_CLASS: Record<MatrixStatus, string> = {
  good: 'bg-success-tint text-success-text',
  warning: 'bg-warning-tint text-warning-text',
  bad: 'bg-error-tint text-error-text',
  none: 'bg-muted text-muted-foreground',
};

const STATUS_ICON: Record<MatrixStatus, Icon> = {
  good: IconCircleCheck,
  warning: IconAlertTriangle,
  bad: IconCircleX,
  none: IconMinus,
};

function useStatusWords(): Record<MatrixStatus, string> {
  const t = useTranslation('plugin');
  return {
    good: t('blocks.matrix.status.good', 'Good'),
    warning: t('blocks.matrix.status.warning', 'Needs attention'),
    bad: t('blocks.matrix.status.bad', 'Off track'),
    none: t('blocks.matrix.status.none', 'No status'),
  };
}

export interface MatrixViewProps {
  model: MatrixModel;
  scale: 'sequential' | 'status';
  rowLabel?: string;
  columnLabel?: string;
  cellHref?: string;
}

export function MatrixView({ model, scale, rowLabel, columnLabel, cellHref }: MatrixViewProps) {
  const t = useTranslation('plugin');
  const [asTable, setAsTable] = React.useState(false);

  return (
    <div className="space-y-2" data-slot="block-matrix">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <MatrixLegend model={model} scale={scale} />
        <span className="flex-1" />
        <Button
          type="button"
          variant="outline"
          size="sm"
          aria-pressed={asTable}
          onClick={() => setAsTable((v) => !v)}
          data-testid="block-matrix-toggle"
        >
          {asTable
            ? t('blocks.matrix.showMatrix', 'Show as matrix')
            : t('blocks.matrix.showTable', 'Show as table')}
        </Button>
      </div>
      {asTable ? (
        <MatrixTable model={model} scale={scale} rowLabel={rowLabel} columnLabel={columnLabel} />
      ) : (
        <MatrixGrid model={model} scale={scale} rowLabel={rowLabel} cellHref={cellHref} />
      )}
    </div>
  );
}

function MatrixGrid({
  model,
  scale,
  rowLabel,
  cellHref,
}: {
  model: MatrixModel;
  scale: 'sequential' | 'status';
  rowLabel?: string;
  cellHref?: string;
}) {
  const t = useTranslation('plugin');
  const words = useStatusWords();
  const noValue = t('blocks.matrix.noValue', 'No value');

  return (
    <div
      className="max-h-[70vh] overflow-auto rounded-lg ring-1 ring-foreground/10"
      data-slot="block-matrix-grid"
    >
      <table className="border-separate border-spacing-0.5 text-sm">
        <thead>
          <tr>
            <th
              scope="col"
              className="sticky start-0 top-0 z-20 bg-card px-3 py-2 text-start text-xs font-medium text-muted-foreground"
            >
              {rowLabel !== undefined ? <bdi>{rowLabel}</bdi> : null}
            </th>
            {model.columns.map((column) => (
              <th
                key={column}
                scope="col"
                className="sticky top-0 z-10 bg-card px-3 py-2 text-center text-xs font-medium text-muted-foreground"
              >
                <bdi>{column}</bdi>
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {model.rows.map((row) => (
            <tr key={row}>
              <th
                scope="row"
                className="sticky start-0 z-10 bg-card px-3 py-2 text-start text-xs font-medium text-foreground"
              >
                <bdi>{row}</bdi>
              </th>
              {model.columns.map((column) => {
                const cell = model.cells.get(cellKey(row, column));
                return (
                  <td key={column} className="p-0">
                    <MatrixCellBox
                      cell={cell}
                      scale={scale}
                      href={cell !== undefined && cellHref !== undefined ? matrixCellHref(cellHref, cell) : undefined}
                      statusWord={cell !== undefined ? words[cell.status] : undefined}
                      noValue={noValue}
                    />
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function MatrixCellBox({
  cell,
  scale,
  href,
  statusWord,
  noValue,
}: {
  cell: MatrixCell | undefined;
  scale: 'sequential' | 'status';
  href?: string;
  statusWord?: string;
  noValue: string;
}) {
  const base = 'flex h-12 min-w-16 items-center justify-center gap-1 rounded-control px-2 tabular-nums';

  if (cell === undefined) {
    return (
      <div className={cn(base, 'bg-muted/40 text-muted-foreground')} data-slot="block-matrix-cell" data-empty="">
        <span aria-hidden="true">–</span>
        <span className="sr-only">{noValue}</span>
      </div>
    );
  }

  const StatusIcon = STATUS_ICON[cell.status];
  const content = (
    <>
      {scale === 'status' ? <StatusIcon className="size-4 shrink-0" aria-hidden /> : null}
      {cell.display !== '' ? (
        <span dir="ltr"><bdi>{cell.display}</bdi></span>
      ) : scale === 'sequential' ? (
        <span className="sr-only">{noValue}</span>
      ) : null}
      {scale === 'status' ? <span className="sr-only">{statusWord}</span> : null}
    </>
  );

  const className = cn(base, scale === 'status' ? STATUS_CLASS[cell.status] : cell.step === 0 ? 'bg-muted/40' : undefined);
  const style = scale === 'sequential' ? STEP_STYLE[cell.step] : undefined;
  const data = {
    'data-slot': 'block-matrix-cell',
    'data-step': scale === 'sequential' ? String(cell.step) : undefined,
    'data-status': scale === 'status' ? cell.status : undefined,
  };

  if (href !== undefined && href.startsWith('/') && !href.startsWith('//')) {
    return (
      <Link
        href={href}
        className={cn(className, 'underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring')}
        style={style}
        {...data}
      >
        {content}
      </Link>
    );
  }
  return (
    <div className={className} style={style} {...data}>
      {content}
    </div>
  );
}

function MatrixLegend({ model, scale }: { model: MatrixModel; scale: 'sequential' | 'status' }) {
  const t = useTranslation('plugin');
  const words = useStatusWords();

  if (scale === 'status') {
    return (
      <ul className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground" data-slot="block-matrix-legend">
        {(['good', 'warning', 'bad', 'none'] as const).map((status) => {
          const StatusIcon = STATUS_ICON[status];
          return (
            <li key={status} className="flex items-center gap-1">
              <span className={cn('inline-flex size-5 items-center justify-center rounded', STATUS_CLASS[status])} aria-hidden="true">
                <StatusIcon className="size-3.5" />
              </span>
              <span>{words[status]}</span>
            </li>
          );
        })}
      </ul>
    );
  }

  if (model.domain === null) return null;
  const bounds = stepBounds(model.domain);
  return (
    <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground" data-slot="block-matrix-legend">
      <span>{t('blocks.matrix.legend', 'Lower to higher:')}</span>
      {([1, 2, 3, 4] as const).map((step) => {
        const [low, high] = bounds[step - 1];
        return (
          <span key={step} className="flex items-center gap-1">
            <span className="inline-block size-4 rounded border border-border" style={STEP_STYLE[step]} aria-hidden="true" />
            <span dir="ltr">
              {formatMatrixNumber(low)}–{formatMatrixNumber(high)}
            </span>
          </span>
        );
      })}
    </div>
  );
}

function MatrixTable({
  model,
  scale,
  rowLabel,
  columnLabel,
}: {
  model: MatrixModel;
  scale: 'sequential' | 'status';
  rowLabel?: string;
  columnLabel?: string;
}) {
  const t = useTranslation('plugin');
  const words = useStatusWords();
  const headers = [
    rowLabel ?? t('blocks.matrix.row', 'Row'),
    columnLabel ?? t('blocks.matrix.column', 'Column'),
    t('blocks.matrix.value', 'Value'),
    ...(scale === 'status' ? [t('blocks.matrix.status', 'Status')] : []),
  ];

  const cells: MatrixCell[] = [];
  for (const row of model.rows) {
    for (const column of model.columns) {
      const cell = model.cells.get(cellKey(row, column));
      if (cell !== undefined) cells.push(cell);
    }
  }

  return (
    <div className="overflow-x-auto rounded-lg ring-1 ring-foreground/10" data-slot="block-matrix-table">
      <table className="w-full border-collapse text-sm">
        <thead>
          <tr className="border-b border-border bg-muted/40">
            {headers.map((header, i) => (
              <th key={i} scope="col" className="px-3 py-2 text-start text-xs font-medium text-muted-foreground">
                <bdi>{header}</bdi>
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {cells.map((cell) => (
            <tr key={cellKey(cell.row, cell.column)} className="h-12 border-b border-border last:border-0">
              <td className="px-3 py-2"><bdi>{cell.row}</bdi></td>
              <td className="px-3 py-2"><bdi>{cell.column}</bdi></td>
              <td className="px-3 py-2 tabular-nums"><span dir="ltr"><bdi>{cell.display}</bdi></span></td>
              {scale === 'status' ? <td className="px-3 py-2">{words[cell.status]}</td> : null}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
