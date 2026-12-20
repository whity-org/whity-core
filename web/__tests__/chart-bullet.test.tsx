/**
 * #2858: the chart block's bullet type (a value against its target and bands),
 * target lines and stacking, and "Show as table" on every chart (2.1).
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import axe from 'axe-core';
import { Chart } from '@whity/ui/chart';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({
  apiFetch: jest.fn(),
}));

/** recharts' ResponsiveContainer never measures in jsdom: give it a fixed size. */
jest.mock('recharts', () => {
  const actual = jest.requireActual('recharts');
  return {
    ...actual,
    ResponsiveContainer: ({ children }: { children: React.ReactNode }) => (
      <div style={{ width: 400, height: 300 }}>{children}</div>
    ),
  };
});

const mockApiClient = apiClient as jest.MockedFunction<typeof apiClient>;

function stubResponse(body: unknown): Response {
  return { ok: true, status: 200, json: () => Promise.resolve(body) } as unknown as Response;
}

beforeEach(() => {
  mockApiClient.mockReset();
});

const rows = [
  { unit: 'Example Bakery', attainment: 68, target: 70, warning: 60, fair: 75 },
  { unit: 'Example Florist', attainment: 90, target: 80, warning: 60, fair: 75 },
];

describe('Chart — bullet (#2858)', () => {
  const series = [{ key: 'attainment', label: 'Attainment', color: 1 as const }];

  it('draws one row per item with its value, target tick and bands', () => {
    const { container } = render(
      <Chart type="bullet" data={rows} series={series} xKey="unit" targetKey="target" bandKeys={['warning', 'fair']} />
    );

    const list = screen.getByRole('list', { name: 'Attainment' });
    const items = within(list).getAllByRole('listitem');
    expect(items).toHaveLength(2);
    expect(items[0]).toHaveAccessibleName('Example Bakery · Attainment 68 · Target 70');
    expect(container.querySelectorAll('[data-slot="bullet-value"]')).toHaveLength(2);
    expect(container.querySelectorAll('[data-slot="bullet-target"]')).toHaveLength(2);
    expect(container.querySelectorAll('[data-slot="bullet-band"]')).toHaveLength(4);
  });

  it('shares one scale: positions are a share of a round maximum (90 → 100)', () => {
    const { container } = render(
      <Chart type="bullet" data={rows} series={series} xKey="unit" targetKey="target" />
    );
    const value = container.querySelector<HTMLElement>('[data-slot="bullet-value"]');
    const target = container.querySelector<HTMLElement>('[data-slot="bullet-target"]');
    expect(value?.style.width).toBe('68%');
    expect(target?.style.insetInlineStart).toBe('70%');
  });

  it('colours the value from the chart tokens only and runs the track left to right (2.1b)', () => {
    const { container } = render(
      <div dir="rtl">
        <Chart type="bullet" data={rows} series={[{ ...series[0], color: 3 }]} xKey="unit" targetKey="target" />
      </div>
    );
    const value = container.querySelector<HTMLElement>('[data-slot="bullet-value"]');
    expect(value?.style.backgroundColor).toBe('var(--chart-3)');
    expect(value?.parentElement).toHaveAttribute('dir', 'ltr');
  });

  it('leaves out a missing target rather than drawing it at zero', () => {
    const { container } = render(
      <Chart type="bullet" data={[{ unit: 'Example Cafe', attainment: 40 }]} series={series} xKey="unit" targetKey="target" />
    );
    expect(container.querySelector('[data-slot="bullet-target"]')).toBeNull();
    expect(screen.getByRole('listitem')).toHaveAccessibleName('Example Cafe · Attainment 40');
  });

  it('has zero axe violations', async () => {
    const { container } = render(
      <Chart type="bullet" data={rows} series={series} xKey="unit" targetKey="target" bandKeys={['warning']} />
    );
    const results = await axe.run(container);
    expect(results.violations).toEqual([]);
  });

  it('draws target lines and stacked areas without throwing', () => {
    const { container } = render(
      <Chart
        type="area"
        stacked
        data={[{ day: 'Mon', kept: 3, missed: 1 }]}
        xKey="day"
        series={[{ key: 'kept', label: 'Kept', color: 1 }, { key: 'missed', label: 'Missed', color: 2 }]}
        referenceLines={[{ value: 5, label: 'Target' }]}
      />
    );
    expect(container.querySelector('[data-slot="chart"]')).not.toBeNull();
  });
});

describe('BlockRenderer — chart bullet, target lines, table (#2858)', () => {
  const bullet = {
    type: 'chart',
    source: '/api/v1/x/attainment',
    chartType: 'bullet',
    xField: 'unit',
    valueField: 'attainment',
    targetField: 'target',
    bandFields: ['warning', 'fair'],
    series: [{ key: 'attainment', label: 'Attainment', color: 1 }],
  } as Block;

  it('renders a bullet chart from the rows', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: rows }));
    render(<BlockRenderer blocks={[bullet]} />);

    const list = await screen.findByRole('list', { name: 'Attainment' });
    expect(within(list).getAllByRole('listitem')[1]).toHaveAccessibleName('Example Florist · Attainment 90 · Target 80');
  });

  it('Show as table lists value, target and thresholds; Show as chart goes back', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: rows }));
    const user = userEvent.setup();
    render(<BlockRenderer blocks={[bullet]} />);

    await user.click(await screen.findByRole('button', { name: 'Show as table' }));
    const table = screen.getByRole('table');
    const headers = within(table).getAllByRole('columnheader').map((h) => h.textContent);
    expect(headers).toEqual(['Item', 'Attainment', 'Target', 'Threshold 1', 'Threshold 2']);
    const cells = within(within(table).getAllByRole('row')[1]).getAllByRole('cell').map((c) => c.textContent);
    expect(cells).toEqual(['Example Bakery', '68', '70', '60', '75']);

    await user.click(screen.getByRole('button', { name: 'Show as chart' }));
    expect(screen.queryByRole('table')).toBeNull();
    expect(screen.getByRole('list', { name: 'Attainment' })).toBeInTheDocument();
  });

  it('a bullet without its target field renders UnsupportedBlock', () => {
    const noTarget = { ...bullet } as Record<string, unknown>;
    delete noTarget.targetField;
    render(<BlockRenderer blocks={[noTarget as unknown as Block]} />);
    expect(screen.getByText(/Unsupported block/i)).toBeInTheDocument();
  });

  it('a bar chart with target lines and stacking still renders, the table too', async () => {
    mockApiClient.mockResolvedValue(stubResponse({ data: [{ day: 'Mon', kept: 3, missed: 1, goal: 5 }] }));
    const user = userEvent.setup();
    render(
      <BlockRenderer
        blocks={[{
          type: 'chart',
          source: '/api/v1/x/days',
          chartType: 'bar',
          xField: 'day',
          stacked: true,
          referenceLines: [{ valueField: 'goal', label: 'Goal' }, { value: 4, label: 'Floor' }],
          series: [{ key: 'kept', label: 'Kept', color: 1 }, { key: 'missed', label: 'Missed', color: 2 }],
        }]}
      />
    );

    await waitFor(() => expect(screen.getByRole('img', { name: 'Kept, Missed' })).toBeInTheDocument());
    await user.click(screen.getByRole('button', { name: 'Show as table' }));
    const cells = within(within(screen.getByRole('table')).getAllByRole('row')[1]).getAllByRole('cell').map((c) => c.textContent);
    expect(cells).toEqual(['Mon', '3', '1']);
  });
});
