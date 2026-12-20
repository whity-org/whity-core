/**
 * #2859: the `matrix` (heatmap) block, web renderer.
 *
 * Split like the flow tests: `buildMatrixModel` holds the decisions the
 * contract makes (axis order, first row wins, tone steps, drill-down
 * templating) and is pinned directly; the renderer tests pin the seam — the
 * states, the table semantics screen readers read, the status words, the
 * links, and "Show as table".
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import {
  buildMatrixModel,
  cellKey,
  matrixCellHref,
  sequentialStep,
  stepBounds,
} from '@/components/plugin/blocks/matrix-model';
import type { Block, MatrixBlock } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));

const mockApiClient = apiClient as jest.MockedFunction<typeof apiClient>;

function stubResponse(body: unknown, ok = true): Response {
  return { ok, status: ok ? 200 : 500, json: () => Promise.resolve(body) } as unknown as Response;
}

const CELLS = [
  { team: 'Kitchen', week: 'W1', hours: 10, load: 'good', id: 7 },
  { team: 'Kitchen', week: 'W2', hours: 40, load: 'bad', id: 8 },
  { team: 'Front of house', week: 'W1', hours: 25, load: 'warning', id: 9 },
  // a later duplicate of (Kitchen, W1): ignored
  { team: 'Kitchen', week: 'W1', hours: 99, load: 'bad', id: 10 },
];

const base: MatrixBlock = {
  type: 'matrix',
  source: '/api/v1/acme/cells',
  rowField: 'team',
  columnField: 'week',
  valueField: 'hours',
};

function matrix(overrides: Partial<MatrixBlock> = {}): MatrixBlock {
  return { ...base, ...overrides };
}

function renderTree(blocks: Block[]) {
  return render(
    <ToastProvider>
      <BlockRenderer blocks={blocks} />
    </ToastProvider>
  );
}

beforeEach(() => {
  mockApiClient.mockReset();
});

describe('buildMatrixModel', () => {
  it('orders both axes by first appearance and keeps the first row for a pair', () => {
    const model = buildMatrixModel(CELLS, base);

    expect(model.rows).toEqual(['Kitchen', 'Front of house']);
    expect(model.columns).toEqual(['W1', 'W2']);
    expect(model.cells.get(cellKey('Kitchen', 'W1'))?.value).toBe(10);
    expect(model.cells.has(cellKey('Front of house', 'W2'))).toBe(false);
    expect(model.domain).toEqual({ min: 10, max: 40 });
  });

  it('skips rows with no place on an axis and reads numeric strings', () => {
    const model = buildMatrixModel(
      [
        { team: '', week: 'W1', hours: 5 },
        { team: 'Kitchen', week: null, hours: 5 },
        { team: 'Kitchen', week: 'W1', hours: '12.5' },
        { team: 'Kitchen', week: 'W2', hours: 'n/a' },
      ],
      base
    );

    expect(model.rows).toEqual(['Kitchen']);
    expect(model.cells.get(cellKey('Kitchen', 'W1'))?.display).toBe('12.5');
    expect(model.cells.get(cellKey('Kitchen', 'W2'))).toMatchObject({ value: null, display: '', step: 0 });
  });

  it('formats numbers with Western digits and prefers the label field', () => {
    const model = buildMatrixModel(
      [
        { team: 'A', week: 'W1', hours: 1234.567 },
        { team: 'A', week: 'W2', hours: 3, text: '3 of 4' },
      ],
      matrix({ labelField: 'text' })
    );

    expect(model.cells.get(cellKey('A', 'W1'))?.display).toBe('1,234.57');
    expect(model.cells.get(cellKey('A', 'W2'))?.display).toBe('3 of 4');
  });

  it('splits the range into four steps, and a pinned range overrides the data', () => {
    expect([0, 24, 26, 50, 51, 75, 76, 100].map((v) => sequentialStep(v, 0, 100))).toEqual([1, 1, 2, 2, 3, 3, 4, 4]);
    expect(sequentialStep(null, 0, 100)).toBe(0);
    expect(sequentialStep(5, 5, 5)).toBe(4);
    expect(sequentialStep(-10, 0, 100)).toBe(1);
    expect(sequentialStep(500, 0, 100)).toBe(4);

    const pinned = buildMatrixModel(CELLS, matrix({ min: 0, max: 100 }));
    expect(pinned.domain).toEqual({ min: 0, max: 100 });
    expect(pinned.cells.get(cellKey('Kitchen', 'W2'))?.step).toBe(2);
    expect(stepBounds({ min: 0, max: 100 })).toEqual([[0, 25], [25, 50], [50, 75], [75, 100]]);
  });

  it('reads the status field, treating anything unknown as none', () => {
    const model = buildMatrixModel(
      [...CELLS, { team: 'Front of house', week: 'W2', hours: 1, load: 'excellent' }],
      matrix({ scale: 'status', statusField: 'load' })
    );

    expect(model.cells.get(cellKey('Kitchen', 'W2'))?.status).toBe('bad');
    expect(model.cells.get(cellKey('Front of house', 'W2'))?.status).toBe('none');
  });

  it('templates a drill-down with row, column and the row’s own fields, encoded', () => {
    const model = buildMatrixModel(CELLS, base);
    const cell = model.cells.get(cellKey('Front of house', 'W1'))!;

    expect(matrixCellHref('/admin/x?team={row}&week={column}&id={id}&none={missing}', cell)).toBe(
      '/admin/x?team=Front%20of%20house&week=W1&id=9&none='
    );
  });
});

describe('MatrixRenderer', () => {
  it('draws a table with sticky headers, toned cells and an empty cell', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: CELLS }));
    renderTree([matrix({ rowLabel: 'Team' })]);

    const grid = await screen.findByRole('table');
    expect(within(grid).getAllByRole('columnheader').map((h) => h.textContent)).toEqual(['Team', 'W1', 'W2']);
    expect(within(grid).getAllByRole('rowheader').map((h) => h.textContent)).toEqual(['Kitchen', 'Front of house']);

    const cells = grid.querySelectorAll('[data-slot="block-matrix-cell"]');
    expect(Array.from(cells).map((c) => c.getAttribute('data-step') ?? 'empty')).toEqual(['1', '4', '2', 'empty']);
    expect(cells[3].textContent).toContain('No value');
    // Tokens only: the tone is a style built from --primary, never a raw colour.
    expect((cells[1] as HTMLElement).style.background).toBe('var(--primary)');
    expect(screen.getByText('10–17.5')).toBeInTheDocument();
  });

  it('writes the status in words and draws the status tints', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: CELLS }));
    renderTree([matrix({ scale: 'status', statusField: 'load' })]);

    const grid = await screen.findByRole('table');
    const bad = grid.querySelector('[data-status="bad"]') as HTMLElement;
    expect(bad).toHaveClass('bg-error-tint');
    expect(within(bad).getByText('Off track')).toHaveClass('sr-only');
    // The legend names every status in words.
    for (const word of ['Good', 'Needs attention', 'Off track', 'No status']) {
      expect(screen.getAllByText(word).length).toBeGreaterThan(0);
    }
  });

  it('links each cell to its drill-down page', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: CELLS }));
    renderTree([matrix({ cellHref: '/admin/x?team={row}&week={column}' })]);

    await screen.findByRole('table');
    const links = screen.getAllByRole('link');
    expect(links.map((a) => a.getAttribute('href'))).toEqual([
      '/admin/x?team=Kitchen&week=W1',
      '/admin/x?team=Kitchen&week=W2',
      '/admin/x?team=Front%20of%20house&week=W1',
    ]);
  });

  it('shows the same cells as a table on request', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: CELLS }));
    renderTree([matrix({ scale: 'status', statusField: 'load', rowLabel: 'Team', columnLabel: 'Week' })]);

    await screen.findByRole('table');
    await userEvent.click(screen.getByRole('button', { name: 'Show as table' }));

    const table = screen.getByRole('table');
    expect(within(table).getAllByRole('columnheader').map((h) => h.textContent)).toEqual(['Team', 'Week', 'Value', 'Status']);
    const rows = within(table).getAllByRole('row').slice(1);
    expect(rows.map((r) => Array.from(r.querySelectorAll('td')).map((td) => td.textContent))).toEqual([
      ['Kitchen', 'W1', '10', 'Good'],
      ['Kitchen', 'W2', '40', 'Off track'],
      ['Front of house', 'W1', '25', 'Needs attention'],
    ]);
    expect(screen.getByRole('button', { name: 'Show as matrix' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('shows the plugin’s empty text when no row places a cell', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: [{ team: '', week: 'W1', hours: 1 }] }));
    renderTree([matrix({ emptyText: 'Nothing mapped yet.' })]);

    expect(await screen.findByText('Nothing mapped yet.')).toBeInTheDocument();
  });

  it('shows the error state with a retry', async () => {
    mockApiClient.mockResolvedValue(stubResponse({}, false));
    renderTree([matrix()]);

    await waitFor(() => expect(screen.getByText('Failed to load data.')).toBeInTheDocument());
    expect(screen.getByRole('button', { name: 'Retry' })).toBeInTheDocument();
  });

  it('degrades to the placeholder when the status scale has no status field', () => {
    renderTree([{ ...base, scale: 'status' } as Block]);

    expect(mockApiClient).not.toHaveBeenCalled();
    expect(screen.getByText(/matrix/)).toBeInTheDocument();
  });
});
