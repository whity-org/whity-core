'use client';

/**
 * Print or save a blocks screen as a dated PDF snapshot (#2864).
 *
 * What prints is what the person sees: every block that is on screen right now
 * says what it shows, in a small print vocabulary, and the button sends that to
 * `POST /api/v1/screens/{id}/print`, which adds who made it and when and prints
 * it through Whity Render. Nothing is fetched again: each value on the page came
 * from the person's own session, so the PDF never shows more than they can see,
 * and it shows the selections, tabs and visibility rules exactly as the screen
 * applied them.
 *
 * How the parts are collected. Each block reports its parts to the nearest
 * {@link PrintCollector} under its PATH in the tree (`0.2.1`), set by
 * {@link PrintScope} where the renderer walks its children. A block that is not
 * rendered (hidden by `visibleWhen`, an inactive tab, an access gate's other
 * branch) reports nothing, and one that unmounts takes its parts back. Printing
 * sorts the parts by path, which is the order on screen. Forms, inputs,
 * buttons, modals and drawers do not print: a snapshot records what the screen
 * showed, not what it lets a person do.
 */

import * as React from 'react';
import { IconPrinter } from '@tabler/icons-react';
import { Button } from '@whity/ui/button';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { PluginDataState } from '@/lib/use-plugin-data';
import type { Block, ChartBlock } from '@/lib/plugin-features';

/** One part of the printout, as `ScreenSnapshotPrinter` (core) accepts it. */
export type PrintPart =
  | { type: 'heading'; text: string; level: 2 | 3 }
  | { type: 'text'; text: string }
  | { type: 'note'; text: string }
  | { type: 'facts'; items: { label: string; value: string }[] }
  | { type: 'table'; caption?: string; columns: string[]; rows: string[][] }
  | { type: 'list'; title?: string; ordered?: boolean; items: string[] }
  | {
      type: 'chart';
      title?: string;
      valueLabel?: string;
      bars: { label: string; value: number; display?: string }[];
      highlight?: number;
    }
  /** Still loading: never sent, it holds the print until the block is ready. */
  | { type: 'pending' };

export interface PrintSelection {
  label: string;
  value: string;
}

/** The limits core enforces, mirrored so a large screen prints rather than fails. */
export const PRINT_LIMITS = {
  parts: 300,
  tableRows: 1000,
  tableColumns: 12,
  facts: 24,
  listItems: 500,
  bars: 40,
  text: 4000,
  short: 200,
} as const;

/** `"0.10.2"` before `"0.2"`? No: compared as numbers, segment by segment. */
export function comparePrintPaths(a: string, b: string): number {
  const as = a === '' ? [] : a.split('.').map(Number);
  const bs = b === '' ? [] : b.split('.').map(Number);
  for (let i = 0; i < Math.min(as.length, bs.length); i += 1) {
    if (as[i] !== bs[i]) return as[i] - bs[i];
  }
  return as.length - bs.length;
}

/** What the screen shows, gathered from the blocks that are rendered now. */
export class PrintCollector {
  private readonly parts = new Map<string, PrintPart[]>();
  private readonly selections = new Map<string, PrintSelection>();

  /**
   * `slot` tells apart two reporters at one path: the tree walker reports a
   * block's own declaration ('node') and its renderer the data it fetched
   * ('data'), and neither may erase the other.
   */
  set(path: string, parts: PrintPart[] | null, slot = 'data'): void {
    const key = `${path}|${slot}`;
    if (parts === null || parts.length === 0) this.parts.delete(key);
    else this.parts.set(key, parts);
  }

  setSelection(name: string, selection: PrintSelection | null): void {
    if (selection === null) this.selections.delete(name);
    else this.selections.set(name, selection);
  }

  /** The parts in screen order; `pending` when any block is still loading. */
  snapshot(): { pending: boolean; content: Exclude<PrintPart, { type: 'pending' }>[]; selections: PrintSelection[] } {
    const paths = [...this.parts.keys()].sort((a, b) => {
      const [pa, sa] = a.split('|');
      const [pb, sb] = b.split('|');
      return comparePrintPaths(pa, pb) || (sa === sb ? 0 : sa === 'node' ? -1 : 1);
    });
    let pending = false;
    const content: Exclude<PrintPart, { type: 'pending' }>[] = [];
    for (const path of paths) {
      for (const part of this.parts.get(path) ?? []) {
        if (part.type === 'pending') pending = true;
        else content.push(fitPart(part));
      }
    }
    return { pending, content: content.slice(0, PRINT_LIMITS.parts), selections: [...this.selections.values()].slice(0, 12) };
  }
}

const PrintCollectorContext = React.createContext<PrintCollector | null>(null);
const PrintPathContext = React.createContext<string>('');

/** Collects what the blocks inside it show, for a print button beside them. */
export function PrintCollectorProvider({ collector, children }: { collector: PrintCollector; children: React.ReactNode }) {
  return <PrintCollectorContext.Provider value={collector}>{children}</PrintCollectorContext.Provider>;
}

/** Types whose content never prints: what a person does, not what the screen shows. */
const NOT_PRINTED = new Set(['form', 'modal', 'drawer', 'button', 'actionButton', 'submitButton', 'icon']);

/**
 * The `index`th child of the current block: its parts sort after its parent's
 * and before its next sibling's. A child that never prints gets no collector.
 */
export function PrintScope({ index, block, children }: { index: number; block?: Block; children: React.ReactNode }) {
  const parent = React.useContext(PrintPathContext);
  const collector = React.useContext(PrintCollectorContext);
  const path = parent === '' ? String(index) : `${parent}.${index}`;
  const excluded = block !== undefined && NOT_PRINTED.has(block.type);
  return (
    <PrintCollectorContext.Provider value={excluded ? null : collector}>
      <PrintPathContext.Provider value={path}>{children}</PrintPathContext.Provider>
    </PrintCollectorContext.Provider>
  );
}

/** Whether anything is collecting: skip building parts on a screen that never prints. */
export function usePrintCollecting(): boolean {
  return React.useContext(PrintCollectorContext) !== null;
}

/** Report this block's parts under its path, and take them back when it goes. */
export function usePrintPart(parts: PrintPart[] | null, slot: 'node' | 'data' = 'data'): void {
  const collector = React.useContext(PrintCollectorContext);
  const path = React.useContext(PrintPathContext);
  const key = collector === null ? '' : JSON.stringify(parts);
  React.useEffect(() => {
    if (collector === null) return undefined;
    collector.set(path, key === '' || key === 'null' ? null : (JSON.parse(key) as PrintPart[]), slot);
    return () => collector.set(path, null, slot);
  }, [collector, path, key, slot]);
}

/** A heading that only prints (an open tab's label). */
export function PrintHeading({ text }: { text: string }): null {
  usePrintPart(text !== '' ? [{ type: 'heading', text: clip(text, PRINT_LIMITS.short), level: 3 }] : null);
  return null;
}

/** Report a selector's current choice, printed under the title. */
export function usePrintSelection(name: string, selection: PrintSelection | null): void {
  const collector = React.useContext(PrintCollectorContext);
  const label = selection?.label ?? null;
  const value = selection?.value ?? null;
  React.useEffect(() => {
    if (collector === null) return undefined;
    collector.setSelection(name, label !== null && value !== null ? { label, value } : null);
    return () => collector.setSelection(name, null);
  }, [collector, name, label, value]);
}

/**
 * A data-bound block's parts from its fetch state: nothing printable while it
 * loads (the print waits), a plain line when it failed or is empty, and its
 * data when ready. `toParts` only runs when something is collecting.
 */
export function usePrintData<T>(
  state: PluginDataState<T>,
  toParts: (data: T) => PrintPart[],
  emptyText?: string
): void {
  const t = useTranslation('plugin');
  const collecting = usePrintCollecting();
  let parts: PrintPart[] | null = null;
  if (collecting) {
    if (state.status === 'loading') parts = [{ type: 'pending' }];
    else if (state.status === 'error') parts = [{ type: 'note', text: t('print.notLoaded', 'This part could not be loaded when the snapshot was made.') }];
    else if (state.status === 'empty') parts = [{ type: 'note', text: emptyText ?? t('blocks.data.empty', 'No data available.') }];
    else parts = toParts(state.data);
  }
  usePrintPart(parts);
}

function clip(text: string, max: number): string {
  return text.length > max ? `${text.slice(0, max - 1)}…` : text;
}

/**
 * Every string within core's limits, whoever built the part: a value longer
 * than core accepts would refuse the whole print, so it is shortened instead.
 */
export function fitPart(part: Exclude<PrintPart, { type: 'pending' }>): Exclude<PrintPart, { type: 'pending' }> {
  const S = PRINT_LIMITS.short;
  const T = PRINT_LIMITS.text;
  switch (part.type) {
    case 'heading':
      return { ...part, text: clip(part.text, S) };
    case 'text':
    case 'note':
      return { ...part, text: clip(part.text, T) };
    case 'facts':
      return { ...part, items: part.items.slice(0, PRINT_LIMITS.facts).map((it) => ({ label: clip(it.label, S), value: clip(it.value, T) })) };
    case 'list':
      return { ...part, ...(part.title ? { title: clip(part.title, S) } : {}), items: part.items.slice(0, PRINT_LIMITS.listItems).map((it) => clip(it, T)) };
    case 'table':
      return part;
    case 'chart':
      return {
        ...part,
        ...(part.title ? { title: clip(part.title, S) } : {}),
        bars: part.bars.map((b) => ({ ...b, label: clip(b.label, S), ...(b.display !== undefined ? { display: clip(b.display, S) } : {}) })),
      };
  }
}

/** A table part within core's limits; rows past the limit are counted in a note. */
export function tablePart(
  columns: string[],
  rows: string[][],
  caption?: string,
  more?: (count: number) => string
): PrintPart[] {
  const cols = columns.slice(0, PRINT_LIMITS.tableColumns).map((c) => clip(c, PRINT_LIMITS.short));
  const kept = rows.slice(0, PRINT_LIMITS.tableRows).map((row) =>
    cols.map((_, i) => clip(row[i] ?? '', PRINT_LIMITS.text))
  );
  const parts: PrintPart[] = [
    { type: 'table', columns: cols, rows: kept, ...(caption ? { caption: clip(caption, PRINT_LIMITS.short) } : {}) },
  ];
  if (rows.length > kept.length && more) parts.push({ type: 'note', text: more(rows.length - kept.length) });
  return parts;
}

/**
 * A chart on paper (decision register, section 6): one chart per series, no
 * legend, the one bar that matters in ink. That bar is the latest point of a
 * line or area chart (the series over time) and the largest of a bar or pie
 * chart. Over {@link PRINT_LIMITS.bars} points, the values print as a table.
 */
export function chartParts(
  block: Pick<ChartBlock, 'chartType' | 'series' | 'xField'>,
  rows: Record<string, string | number>[],
  format: (value: number) => string
): PrintPart[] {
  const label = (row: Record<string, string | number>, i: number): string =>
    clip(block.xField !== undefined ? String(row[block.xField] ?? '') : String(i + 1), PRINT_LIMITS.short);
  if (rows.length > PRINT_LIMITS.bars) {
    return tablePart(
      [block.xField ?? '', ...block.series.map((s) => s.label)],
      rows.map((row, i) => [label(row, i), ...block.series.map((s) => format(Number(row[s.key]) || 0))])
    );
  }
  return block.series.map((series): PrintPart => {
    const values = rows.map((row) => {
      const n = Number(row[series.key]);
      return Number.isFinite(n) ? n : 0;
    });
    const highlight =
      block.chartType === 'line' || block.chartType === 'area'
        ? values.length - 1
        : values.reduce((best, v, i) => (v > values[best] ? i : best), 0);
    return {
      type: 'chart',
      title: clip(series.label, PRINT_LIMITS.short),
      bars: rows.map((row, i) => ({ label: label(row, i), value: values[i], display: format(values[i]) })),
      ...(values.length > 0 ? { highlight } : {}),
    };
  });
}

/**
 * A static block's parts, from its declaration and the text it shows (`text`
 * and `hint` are its bound values: a heading bound to a record prints the
 * record's name). Null for blocks that print nothing of their own (containers
 * without a title, data blocks, inputs).
 */
export function staticPrintParts(block: Block, shown: { text: string; hint: string }): PrintPart[] | null {
  // A malformed block reaches the tree walker before the renderer's own checks
  // turn it into a placeholder; it prints nothing rather than throwing.
  try {
    return declaredParts(block, shown);
  } catch {
    return null;
  }
}

function declaredParts(block: Block, shown: { text: string; hint: string }): PrintPart[] | null {
  switch (block.type) {
    case 'section':
    case 'card':
      return block.title ? [{ type: 'heading', text: clip(block.title, PRINT_LIMITS.short), level: 2 }] : null;
    case 'heading':
      return shown.text !== '' ? [{ type: 'heading', text: clip(shown.text, PRINT_LIMITS.short), level: block.level <= 2 ? 2 : 3 }] : null;
    case 'text':
    case 'markdown':
    case 'code':
      return shown.text !== '' ? [{ type: 'text', text: clip(shown.text, PRINT_LIMITS.text) }] : null;
    case 'badge':
      return shown.text !== '' ? [{ type: 'text', text: clip(shown.text, PRINT_LIMITS.text) }] : null;
    case 'alert':
      return [{ type: 'note', text: clip(block.title ? `${block.title}: ${block.body}` : block.body, PRINT_LIMITS.text) }];
    case 'stat': {
      const value = shown.hint !== '' ? `${shown.text} (${shown.hint})` : shown.text;
      return [{ type: 'facts', items: [{ label: clip(block.label, PRINT_LIMITS.short), value: clip(value, PRINT_LIMITS.text) }] }];
    }
    case 'keyValue':
      return block.items.length > 0
        ? [{ type: 'facts', items: block.items.slice(0, PRINT_LIMITS.facts).map((it) => ({ label: clip(it.label, PRINT_LIMITS.short), value: clip(it.value, PRINT_LIMITS.text) })) }]
        : null;
    case 'list':
      return block.items.length > 0
        ? [{ type: 'list', ordered: block.ordered === true, items: block.items.slice(0, PRINT_LIMITS.listItems).map((it) => clip(it, PRINT_LIMITS.text)) }]
        : null;
    case 'table':
      return block.columns.length > 0
        ? tablePart(block.columns.map((c) => c.label), block.rows.map((row) => block.columns.map((c) => row[c.key] ?? '')))
        : null;
    default:
      return null;
  }
}

/** The literal and its record binding that a static block shows as its main text. */
export function primaryText(block: Block): { literal: string; ref: string | undefined } {
  const pair = declaredText(block);
  return {
    literal: typeof pair.literal === 'string' ? pair.literal : '',
    ref: typeof pair.ref === 'string' ? pair.ref : undefined,
  };
}

function declaredText(block: Block): { literal: unknown; ref: unknown } {
  switch (block.type) {
    case 'heading':
      return { literal: block.text, ref: block.textFrom };
    case 'text':
      return { literal: block.value, ref: block.valueFrom };
    case 'badge':
      return { literal: block.label, ref: block.labelFrom };
    case 'stat':
      return { literal: block.value, ref: block.valueFrom };
    case 'markdown':
    case 'code':
      return { literal: block.content, ref: undefined };
    default:
      return { literal: '', ref: undefined };
  }
}

/** The PDF's file name from the response, else the screen and today. */
function fileNameOf(disposition: string | null, fallback: string): string {
  const match = disposition?.match(/filename="?([^";]+)"?/i);
  return match ? match[1] : fallback;
}

/**
 * "Print or save as PDF": an outline button (the screen's main action, if any,
 * keeps the filled one). It opens the PDF in a new tab, where the browser's own
 * viewer prints or saves it; if the tab is blocked, it downloads instead.
 */
export function PrintScreenButton({ featureId, collector }: { featureId: string; collector: PrintCollector }) {
  const t = useTranslation('plugin');
  const language = useLanguageCode();
  const { addToast } = useToast();
  const [busy, setBusy] = React.useState(false);

  const print = async (): Promise<void> => {
    const snapshot = collector.snapshot();
    if (snapshot.pending) {
      addToast(t('print.stillLoading', 'Some of this screen is still loading. Try again in a moment.'), 'info');
      return;
    }
    if (snapshot.content.length === 0) {
      addToast(t('print.nothing', 'There is nothing on this screen to print yet.'), 'info');
      return;
    }
    // Opened now, while the click still counts as the person's, so the
    // browser does not block it; filled once the PDF arrives.
    const tab = typeof window !== 'undefined' ? window.open('', '_blank') : null;
    setBusy(true);
    try {
      const response = await apiFetch(`/api/v1/screens/${encodeURIComponent(featureId)}/print`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ lang: language === 'ar' ? 'ar' : 'en', selections: snapshot.selections, content: snapshot.content }),
      });
      if (!response.ok) {
        tab?.close();
        const body: unknown = await response.json().catch(() => null);
        const message =
          typeof body === 'object' && body !== null && typeof (body as { error?: unknown }).error === 'string'
            ? (body as { error: string }).error
            : t('print.failed', 'The PDF could not be made. Try again in a moment.');
        addToast(message, 'error');
        return;
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      if (tab !== null && !tab.closed) {
        tab.location.href = url;
      } else {
        const link = document.createElement('a');
        link.href = url;
        link.download = fileNameOf(response.headers.get('Content-Disposition'), `${featureId}.pdf`);
        document.body.appendChild(link);
        link.click();
        link.remove();
      }
      // The tab has loaded it by then; the address is no use after.
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch {
      tab?.close();
      addToast(t('print.failed', 'The PDF could not be made. Try again in a moment.'), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Button type="button" variant="outline" onClick={() => void print()} disabled={busy} data-slot="print-screen">
      <IconPrinter className="size-4" aria-hidden />
      {busy ? t('print.making', 'Making the PDF…') : t('print.button', 'Print or save as PDF')}
    </Button>
  );
}
