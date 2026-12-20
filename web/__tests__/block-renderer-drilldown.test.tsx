/**
 * #2860: a decision dashboard's numbers say whether they are OK and where to
 * go next. `dataStat` gains a status (a word with an icon, never colour alone),
 * a target, a sparkline and a drill-down link; `dataList` items and `chart`
 * points gain drill-down links, templated from the row exactly as a
 * `rowActions` href is. Chart links are also reachable by keyboard through
 * "Show as table".
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({
  apiFetch: jest.fn(),
}));

const mockPush = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: mockPush }),
}));

/** jsdom has no layout engine; give recharts' container a fixed size. */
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

function respond(body: unknown): void {
  mockApiClient.mockResolvedValue({
    ok: true,
    status: 200,
    json: () => Promise.resolve({ data: body }),
  } as unknown as Response);
}

beforeEach(() => {
  mockApiClient.mockReset();
  mockPush.mockReset();
});

const stat = (props: Partial<Extract<Block, { type: 'dataStat' }>>): Block[] => [
  {
    type: 'dataStat',
    source: '/api/v1/acme/kpis/attendance',
    label: 'Attendance',
    valueField: 'value',
    ...props,
  },
];

describe('dataStat — status, target, sparkline, link (#2860)', () => {
  it('says the status in words with an icon, and the target', async () => {
    respond({ value: '64%', status: 'warning', target: '70%' });
    const { container } = render(<BlockRenderer blocks={stat({ statusField: 'status', targetField: 'target' })} />);

    await waitFor(() => expect(screen.getByText('64%')).toBeInTheDocument());
    const pill = container.querySelector('[data-slot="stat-status"]');
    expect(pill).toHaveTextContent('At risk');
    expect(pill).toHaveAttribute('data-status', 'warning');
    expect(pill?.querySelector('svg')).not.toBeNull();
    expect(screen.getByText('of 70%')).toBeInTheDocument();
  });

  it.each([
    ['good', 'On track'],
    ['bad', 'Off track'],
    ['neutral', 'No status'],
  ])('status %s reads "%s" by default', async (status, word) => {
    respond({ value: '1', status });
    render(<BlockRenderer blocks={stat({ statusField: 'status' })} />);
    await waitFor(() => expect(screen.getByText(word)).toBeInTheDocument());
  });

  it("uses the plugin's own word for a status, and the host's for the rest", async () => {
    respond({ value: '1', status: 'good' });
    render(<BlockRenderer blocks={stat({ statusField: 'status', statusLabels: { good: 'Healthy' } })} />);
    await waitFor(() => expect(screen.getByText('Healthy')).toBeInTheDocument());
    expect(screen.queryByText('On track')).toBeNull();
  });

  it('shows no status for a value outside the four', async () => {
    respond({ value: '1', status: 'great' });
    const { container } = render(<BlockRenderer blocks={stat({ statusField: 'status' })} />);
    await waitFor(() => expect(screen.getByText('1')).toBeInTheDocument());
    expect(container.querySelector('[data-slot="stat-status"]')).toBeNull();
  });

  it('draws a sparkline from a list of numbers, skipping what is not a number', async () => {
    respond({ value: '64%', history: [58, '61', 'x', 64] });
    const { container } = render(<BlockRenderer blocks={stat({ sparklineField: 'history' })} />);
    await waitFor(() => expect(screen.getByRole('img', { name: 'Recent values: 58, 61, 64' })).toBeInTheDocument());
    expect(container.querySelector('[data-slot="stat-sparkline"] polyline')?.getAttribute('points')?.split(' ')).toHaveLength(3);
  });

  it('draws no sparkline from fewer than two numbers', async () => {
    respond({ value: '64%', history: [64] });
    const { container } = render(<BlockRenderer blocks={stat({ sparklineField: 'history' })} />);
    await waitFor(() => expect(screen.getByText('64%')).toBeInTheDocument());
    expect(container.querySelector('[data-slot="stat-sparkline"]')).toBeNull();
  });

  it('links the tile, filling {field} from the object URL-encoded', async () => {
    respond({ value: '64%', id: 'a b/c' });
    render(<BlockRenderer blocks={stat({ href: '/plugins/acme/sections/{id}' })} />);
    const link = await screen.findByRole('link');
    expect(link).toHaveAttribute('href', '/plugins/acme/sections/a%20b%2Fc');
    expect(link).toHaveTextContent('Attendance');
  });

  it('renders no link for a non-internal href', async () => {
    respond({ value: '64%' });
    render(<BlockRenderer blocks={stat({ href: '//evil.example/x' })} />);
    await waitFor(() => expect(screen.getByText('64%')).toBeInTheDocument());
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('without the new props renders exactly as before', async () => {
    respond({ value: '64%' });
    const { container } = render(<BlockRenderer blocks={stat({})} />);
    await waitFor(() => expect(screen.getByText('64%')).toBeInTheDocument());
    expect(container.querySelector('[data-slot="stat-status"], [data-slot="stat-target"], [data-slot="stat-sparkline"], [data-slot="stat-link"]')).toBeNull();
  });
});

describe('dataList — item links (#2860)', () => {
  it('links each item to its own row, keeping the link through sort', async () => {
    respond([
      { id: '2', name: 'Bakery B' },
      { id: '1', name: 'Bakery A' },
    ]);
    render(
      <BlockRenderer
        blocks={[{ type: 'dataList', source: '/api/v1/acme/sections', itemField: 'name', sortable: true, href: '/plugins/acme/sections/{id}' }]}
      />
    );

    await waitFor(() => expect(screen.getByRole('link', { name: 'Bakery B' })).toHaveAttribute('href', '/plugins/acme/sections/2'));
    await userEvent.click(screen.getByRole('button', { name: /sort/i }));
    const links = screen.getAllByRole('link');
    expect(links.map((a) => a.textContent)).toEqual(['Bakery A', 'Bakery B']);
    expect(links[0]).toHaveAttribute('href', '/plugins/acme/sections/1');
  });

  it('without href renders plain items', async () => {
    respond([{ name: 'Bakery A' }]);
    render(<BlockRenderer blocks={[{ type: 'dataList', source: '/api/v1/acme/sections', itemField: 'name' }]} />);
    await waitFor(() => expect(screen.getByText('Bakery A')).toBeInTheDocument());
    expect(screen.queryByRole('link')).toBeNull();
  });
});

describe('chart — point links (#2860)', () => {
  const chart: Block[] = [
    {
      type: 'chart',
      source: '/api/v1/acme/sections/by-status',
      chartType: 'bar',
      xField: 'status',
      series: [{ key: 'count', label: 'Sections', color: 1 }],
      href: '/plugins/acme/sections?status={status}',
    },
  ];

  it('reaches every point link by keyboard through "Show as table"', async () => {
    respond([
      { status: 'open', count: 3 },
      { status: 'closed', count: 5 },
    ]);
    render(<BlockRenderer blocks={chart} />);

    const toggle = await screen.findByRole('button', { name: 'Show as table' });
    toggle.focus();
    await userEvent.keyboard('{Enter}');

    const table = screen.getByRole('table');
    expect(within(table).getByRole('link', { name: 'open' })).toHaveAttribute('href', '/plugins/acme/sections?status=open');
    expect(within(table).getByRole('link', { name: 'closed' })).toHaveAttribute('href', '/plugins/acme/sections?status=closed');
    expect(within(table).getByText('5')).toBeInTheDocument();

    await userEvent.tab();
    expect(within(table).getByRole('link', { name: 'open' })).toHaveFocus();

    await userEvent.click(screen.getByRole('button', { name: 'Show as chart' }));
    expect(screen.queryByRole('table')).toBeNull();
    expect(screen.getByRole('img', { name: 'Sections' })).toBeInTheDocument();
  });

  it('without href offers no table toggle', async () => {
    respond([{ status: 'open', count: 3 }]);
    const [first] = chart;
    const plain = { ...(first as Extract<Block, { type: 'chart' }>), href: undefined };
    render(<BlockRenderer blocks={[plain]} />);
    await waitFor(() => expect(screen.getByRole('img', { name: 'Sections' })).toBeInTheDocument());
    expect(screen.queryByRole('button', { name: 'Show as table' })).toBeNull();
  });
});
