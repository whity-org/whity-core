/**
 * The `matrix` block's data model (#2859), kept free of React so the rules —
 * axis order, the first row for a pair wins, which tone step a value gets —
 * are tested directly rather than through a rendered table.
 *
 * The payload is LONG form: one row per cell. `rowField` and `columnField`
 * place the cell; `valueField` is its number; `labelField` (optional) is the
 * text drawn instead of the number; `statusField` is read on the status scale.
 */

export type MatrixStatus = 'good' | 'warning' | 'bad' | 'none';

export const MATRIX_STATUSES: readonly MatrixStatus[] = ['good', 'warning', 'bad', 'none'];

/** 0 = no number to tone; 1..4 = light to dark on the sequential scale. */
export type MatrixStep = 0 | 1 | 2 | 3 | 4;

export const MATRIX_STEPS = 4;

export interface MatrixCell {
  row: string;
  column: string;
  /** The cell's number, or null when `valueField` is missing or not numeric. */
  value: number | null;
  /** What the cell shows: the label, else the number with Western digits. */
  display: string;
  status: MatrixStatus;
  step: MatrixStep;
  /** Every field of the cell's row as a string, for `cellHref` templating. */
  fields: Record<string, string>;
}

export interface MatrixModel {
  /** Row values in the order they first appear in the payload. */
  rows: string[];
  /** Column values in the order they first appear in the payload. */
  columns: string[];
  /** Keyed by {@link cellKey}. */
  cells: Map<string, MatrixCell>;
  /** The sequential range the steps were computed over; null when no cell has a number. */
  domain: { min: number; max: number } | null;
}

export interface MatrixSpec {
  rowField: string;
  columnField: string;
  valueField: string;
  labelField?: string;
  statusField?: string;
  min?: number;
  max?: number;
}

/** Numbers always in Western digits, whatever the page language. */
const NUMBER = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });

export function formatMatrixNumber(value: number): string {
  return NUMBER.format(value);
}

/** A separator neither axis value is likely to contain; only used as a map key. */
export function cellKey(row: string, column: string): string {
  return `${row}\u0000${column}`;
}

function toNumber(raw: unknown): number | null {
  if (typeof raw === 'number') return Number.isFinite(raw) ? raw : null;
  if (typeof raw === 'string' && raw.trim() !== '') {
    const n = Number(raw);
    return Number.isFinite(n) ? n : null;
  }
  return null;
}

function toStatus(raw: unknown): MatrixStatus {
  const s = typeof raw === 'string' ? raw.trim().toLowerCase() : '';
  return (MATRIX_STATUSES as readonly string[]).includes(s) ? (s as MatrixStatus) : 'none';
}

/**
 * The tone step for a value over [min, max]: the range split into
 * {@link MATRIX_STEPS} equal bands, the lowest band step 1. A range of zero
 * width (every cell the same number) draws every cell at the darkest step, so
 * a uniform matrix still reads as "has values" rather than "empty".
 */
export function sequentialStep(value: number | null, min: number, max: number): MatrixStep {
  if (value === null) return 0;
  if (max <= min) return MATRIX_STEPS as MatrixStep;
  const t = Math.min(1, Math.max(0, (value - min) / (max - min)));
  return Math.max(1, Math.ceil(t * MATRIX_STEPS)) as MatrixStep;
}

/** The lower bound of each step, for the legend: [lower, upper] per step 1..4. */
export function stepBounds(domain: { min: number; max: number }): [number, number][] {
  const width = (domain.max - domain.min) / MATRIX_STEPS;
  return Array.from({ length: MATRIX_STEPS }, (_, i) => [
    domain.min + width * i,
    i === MATRIX_STEPS - 1 ? domain.max : domain.min + width * (i + 1),
  ]);
}

export function buildMatrixModel(data: Record<string, unknown>[], spec: MatrixSpec): MatrixModel {
  const rows: string[] = [];
  const columns: string[] = [];
  const seenRows = new Set<string>();
  const seenColumns = new Set<string>();
  const pending: Omit<MatrixCell, 'step'>[] = [];
  const taken = new Set<string>();

  for (const raw of data) {
    if (raw === null || typeof raw !== 'object') continue;
    const row = String(raw[spec.rowField] ?? '');
    const column = String(raw[spec.columnField] ?? '');
    // A cell with no place on either axis cannot be drawn; skip it rather than
    // invent an empty-named row.
    if (row === '' || column === '') continue;
    if (!seenRows.has(row)) {
      seenRows.add(row);
      rows.push(row);
    }
    if (!seenColumns.has(column)) {
      seenColumns.add(column);
      columns.push(column);
    }
    const key = cellKey(row, column);
    // The FIRST row for a pair is drawn; a later duplicate is ignored.
    if (taken.has(key)) continue;
    taken.add(key);

    const value = toNumber(raw[spec.valueField]);
    const label = spec.labelField !== undefined ? raw[spec.labelField] : undefined;
    const display =
      typeof label === 'string' && label !== '' ? label
        : typeof label === 'number' && Number.isFinite(label) ? formatMatrixNumber(label)
          : value !== null ? formatMatrixNumber(value) : '';
    pending.push({
      row,
      column,
      value,
      display,
      status: spec.statusField !== undefined ? toStatus(raw[spec.statusField]) : 'none',
      fields: Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, String(v ?? '')])),
    });
  }

  const numbers = pending.map((c) => c.value).filter((v): v is number => v !== null);
  const domain =
    numbers.length === 0 && spec.min === undefined && spec.max === undefined
      ? null
      : {
          min: spec.min ?? (numbers.length > 0 ? Math.min(...numbers) : 0),
          max: spec.max ?? (numbers.length > 0 ? Math.max(...numbers) : 0),
        };

  const cells = new Map<string, MatrixCell>();
  for (const c of pending) {
    cells.set(cellKey(c.row, c.column), {
      ...c,
      step: domain === null ? 0 : sequentialStep(c.value, domain.min, domain.max),
    });
  }

  return { rows, columns, cells, domain };
}

/**
 * Resolve a `cellHref` template for one cell: `{row}` and `{column}` are the
 * cell's axis values, any other `{field}` a field of the cell's row, each
 * URL-encoded — the same substitution a `dataTable` row action's `href` makes.
 * `{row}`/`{column}` are reserved and win over a payload field of that name.
 */
export function matrixCellHref(template: string, cell: MatrixCell): string {
  const values: Record<string, string> = { ...cell.fields, row: cell.row, column: cell.column };
  return template.replace(/\{([^}]+)\}/g, (_m, key: string) => encodeURIComponent(values[key] ?? ''));
}
