/**
 * #2864: "Print or save as PDF" on a blocks screen.
 *
 * What prints is what the screen shows: the blocks that are rendered, in
 * screen order, with the data each fetched and the values the selectors hold.
 * A hidden block, a closed tab and a form print nothing; a block still loading
 * holds the print back.
 */

import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import {
  PrintCollector,
  PrintCollectorProvider,
  PrintScreenButton,
  chartParts,
  comparePrintPaths,
  staticPrintParts,
  tablePart,
} from '@/components/plugin/blocks/print-snapshot';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
// The chart primitive draws with a canvas library jsdom does not have; the
// printout only needs the data, so the on-screen chart is a stub here.
jest.mock('@/components/lazy-heavy', () => ({
  Chart: () => <div data-testid="chart" />,
  DocumentViewer: () => null,
  MathText: () => null,
}));

const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  ...jest.requireActual('@/lib/toast-context'),
  useToast: () => ({ addToast: mockAddToast, toasts: [], removeToast: jest.fn() }),
}));

const mockApi = apiClient as jest.MockedFunction<typeof apiClient>;

function json(body: unknown, ok = true, status = 200): Response {
  return { ok, status, json: () => Promise.resolve(body), headers: new Headers() } as unknown as Response;
}

function renderCollected(blocks: Block[], collector = new PrintCollector()) {
  render(
    <ToastProvider>
      <PrintCollectorProvider collector={collector}>
        <PrintScreenButton featureId="orders-board" collector={collector} />
        <BlockRenderer blocks={blocks} />
      </PrintCollectorProvider>
    </ToastProvider>
  );
  return collector;
}

beforeEach(() => {
  jest.clearAllMocks();
});

describe('print paths', () => {
  it('sort in screen order, segment by segment as numbers', () => {
    const paths = ['1', '0.10', '0.2', '0', '0.2.1', '10', '2'];
    expect([...paths].sort(comparePrintPaths)).toEqual(['0', '0.2', '0.2.1', '0.10', '1', '2', '10']);
  });
});

describe('static blocks', () => {
  it('print from what they show', () => {
    expect(staticPrintParts({ type: 'heading', level: 1, text: 'Board' } as Block, { text: 'Board', hint: '' })).toEqual([
      { type: 'heading', text: 'Board', level: 2 },
    ]);
    expect(staticPrintParts({ type: 'stat', label: 'Orders', value: '12' } as Block, { text: '12', hint: 'this week' })).toEqual([
      { type: 'facts', items: [{ label: 'Orders', value: '12 (this week)' }] },
    ]);
    expect(staticPrintParts({ type: 'button', label: 'Go', href: '/x' } as Block, { text: '', hint: '' })).toBeNull();
    expect(staticPrintParts({ type: 'section', children: [] } as Block, { text: '', hint: '' })).toBeNull();
  });

  it('keeps a table within the limits and says how many rows were left out', () => {
    const rows = Array.from({ length: 1002 }, (_, i) => [String(i)]);
    const parts = tablePart(['N'], rows, undefined, (count) => `${count} more`);
    expect(parts[0]).toMatchObject({ type: 'table', columns: ['N'] });
    expect((parts[0] as { rows: string[][] }).rows).toHaveLength(1000);
    expect(parts[1]).toEqual({ type: 'note', text: '2 more' });
  });
});

describe('charts on paper', () => {
  const rows = [
    { week: 'W50', orders: 30, returns: 2 },
    { week: 'W51', orders: 42, returns: 5 },
    { week: 'W52', orders: 12, returns: 1 },
  ];
  const series = [
    { key: 'orders', label: 'Orders', color: 1 as const },
    { key: 'returns', label: 'Returns', color: 2 as const },
  ];

  it('print one chart per series, with no colour, the largest bar in ink', () => {
    const parts = chartParts({ chartType: 'bar', series, xField: 'week' }, rows, String);
    expect(parts).toHaveLength(2);
    expect(parts[0]).toEqual({
      type: 'chart',
      title: 'Orders',
      bars: [
        { label: 'W50', value: 30, display: '30' },
        { label: 'W51', value: 42, display: '42' },
        { label: 'W52', value: 12, display: '12' },
      ],
      highlight: 1,
    });
    expect(JSON.stringify(parts)).not.toContain('color');
  });

  it('a line chart puts the latest point in ink', () => {
    const parts = chartParts({ chartType: 'line', series: [series[0]], xField: 'week' }, rows, String);
    expect(parts[0]).toMatchObject({ highlight: 2 });
  });

  it('too many points print as a table', () => {
    const many = Array.from({ length: 41 }, (_, i) => ({ week: `W${i}`, orders: i }));
    const parts = chartParts({ chartType: 'bar', series: [series[0]], xField: 'week' }, many, String);
    expect(parts[0]).toMatchObject({ type: 'table', columns: ['week', 'Orders'] });
  });
});

describe('collecting a screen', () => {
  it('gathers the rendered blocks in screen order, the open tab only, and no form', async () => {
    mockApi.mockImplementation(async (url) => {
      if (String(url).startsWith('/api/v1/demo/orders')) {
        return json({ data: [{ ref: 'SO-1', who: 'Amro Saleh' }, { ref: 'SO-2', who: 'Awss Haddad' }] });
      }
      return json({ data: [] });
    });
    const blocks: Block[] = [
      { type: 'heading', level: 1, text: 'Orders board' } as Block,
      {
        type: 'card',
        title: 'Latest',
        children: [
          { type: 'dataTable', source: '/api/v1/demo/orders', columns: [{ key: 'ref', label: 'Order' }, { key: 'who', label: 'Customer' }] } as Block,
        ],
      } as Block,
      {
        type: 'tabs',
        children: [
          { type: 'tab', label: 'Open', children: [{ type: 'text', value: 'Open tab body' }] },
          { type: 'tab', label: 'Closed', children: [{ type: 'text', value: 'Closed tab body' }] },
        ],
      } as Block,
      {
        type: 'form',
        submit: { method: 'POST', endpoint: '/api/v1/demo/save' },
        children: [{ type: 'heading', level: 2, text: 'Inside a form' } as Block, { type: 'submitButton', label: 'Save' } as Block],
      } as Block,
      { type: 'keyValue', items: [{ label: 'Branch', value: 'Example Bakery' }] } as Block,
    ];
    const collector = renderCollected(blocks);

    await waitFor(() => expect(collector.snapshot().pending).toBe(false));
    await screen.findByText('SO-1');
    const { content } = collector.snapshot();

    expect(content).toEqual([
      { type: 'heading', text: 'Orders board', level: 2 },
      { type: 'heading', text: 'Latest', level: 2 },
      { type: 'table', columns: ['Order', 'Customer'], rows: [['SO-1', 'Amro Saleh'], ['SO-2', 'Awss Haddad']] },
      { type: 'heading', text: 'Open', level: 3 },
      { type: 'text', text: 'Open tab body' },
      { type: 'facts', items: [{ label: 'Branch', value: 'Example Bakery' }] },
    ]);
  });
});

describe('the button', () => {
  it('holds the print while a block is still loading', async () => {
    mockApi.mockImplementation(() => new Promise(() => undefined));
    renderCollected([{ type: 'dataTable', source: '/api/v1/demo/orders', columns: [{ key: 'ref', label: 'Order' }] } as Block]);

    await userEvent.click(screen.getByRole('button', { name: 'Print or save as PDF' }));

    expect(mockAddToast).toHaveBeenCalledWith('Some of this screen is still loading. Try again in a moment.', 'info');
    expect(mockApi).not.toHaveBeenCalledWith(expect.stringContaining('/print'), expect.anything());
  });

  it('sends what the screen shows and the selections, and opens the PDF', async () => {
    const open = jest.spyOn(window, 'open').mockReturnValue(null);
    const createObjectURL = jest.fn(() => 'blob:pdf');
    Object.defineProperty(URL, 'createObjectURL', { value: createObjectURL, configurable: true });
    Object.defineProperty(URL, 'revokeObjectURL', { value: jest.fn(), configurable: true });
    const click = jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    mockApi.mockImplementation(async (url) => {
      if (String(url).includes('/print')) {
        return {
          ok: true,
          status: 200,
          blob: () => Promise.resolve(new Blob(['%PDF'])),
          headers: new Headers({ 'Content-Disposition': 'inline; filename="orders-board-2026-12-18.pdf"' }),
        } as unknown as Response;
      }
      return json({ data: [{ id: 'b1', name: 'Example Bakery Downtown' }] });
    });
    renderCollected([
      { type: 'selector', name: 'branch', label: 'Branch', source: '/api/v1/demo/branches', valueField: 'id', labelField: 'name' } as Block,
      { type: 'heading', level: 2, text: 'Today' } as Block,
    ]);

    // Choose a branch the way a person does.
    await waitFor(() => expect(screen.getByRole('combobox', { name: 'Branch' })).not.toBeDisabled());
    await userEvent.click(screen.getByRole('combobox', { name: 'Branch' }));
    await userEvent.click(await screen.findByRole('option', { name: 'Example Bakery Downtown' }));

    await act(async () => {
      await userEvent.click(screen.getByRole('button', { name: 'Print or save as PDF' }));
    });

    const call = mockApi.mock.calls.find(([url]) => String(url).includes('/print'));
    expect(call?.[0]).toBe('/api/v1/screens/orders-board/print');
    const sent = JSON.parse(String((call?.[1] as RequestInit).body));
    expect(sent).toEqual({
      lang: 'en',
      selections: [{ label: 'Branch', value: 'Example Bakery Downtown' }],
      content: [{ type: 'heading', text: 'Today', level: 2 }],
    });
    // The tab was blocked here (window.open returned null), so it downloads.
    await waitFor(() => expect(click).toHaveBeenCalled());
    expect(createObjectURL).toHaveBeenCalled();
    open.mockRestore();
    click.mockRestore();
  });

  it('says what went wrong in the server’s words', async () => {
    jest.spyOn(window, 'open').mockReturnValue(null);
    mockApi.mockImplementation(async (url) =>
      String(url).includes('/print') ? json({ error: 'PDFs are turned off on this workspace' }, false, 503) : json({ data: [] })
    );
    renderCollected([{ type: 'heading', level: 2, text: 'Today' } as Block]);

    await userEvent.click(screen.getByRole('button', { name: 'Print or save as PDF' }));

    await waitFor(() => expect(mockAddToast).toHaveBeenCalledWith('PDFs are turned off on this workspace', 'error'));
  });
});
