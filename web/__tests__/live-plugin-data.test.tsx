/**
 * #2862: live updates for plugin data.
 *
 *  - The line carries plugin nudges ({plugin, topic, scope}) to the blocks that
 *    follow that exact `plugin:topic`, and to nobody else.
 *  - A nudge refetches the block QUIETLY: the numbers stay on screen until the
 *    new ones arrive, and a refetch that fails keeps the old ones.
 *  - `refreshSeconds` polls while the line is not open; while it is, a block
 *    that follows a topic waits for the nudge.
 *  - Data older than a few minutes says how old it is.
 */

import React from 'react';
import { act, render, renderHook, screen, waitFor } from '@testing-library/react';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import { DataAge, STALE_AFTER_MS } from '@/components/plugin/blocks/live-data';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';
import { onNudge, onPluginNudge, receiveNudge, setLiveConnected, type PluginNudge } from '@/lib/live-updates';
import { usePluginData } from '@/lib/use-plugin-data';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));

let mockLanguage: string | null = null;
jest.mock('@whity/features/i18n', () => {
  const actual = jest.requireActual('@whity/features/i18n');
  return { ...actual, useLanguageCode: () => mockLanguage };
});

const mockApiClient = apiClient as jest.MockedFunction<typeof apiClient>;

function answer(body: unknown, ok = true): Response {
  return { ok, status: ok ? 200 : 500, json: () => Promise.resolve({ data: body }) } as unknown as Response;
}

function stat(extra: Record<string, unknown>): Block[] {
  return [{ type: 'dataStat', source: '/api/v1/exams/summary', label: 'Passed', valueField: 'passed', ...extra } as Block];
}

function renderBlocks(blocks: Block[]) {
  return render(<BlockRenderer blocks={blocks} />, { wrapper: ({ children }) => <ToastProvider>{children}</ToastProvider> });
}

const nudge = (n: Record<string, unknown>) => act(() => receiveNudge(JSON.stringify(n)));

beforeEach(() => {
  jest.clearAllMocks();
  mockLanguage = null;
  act(() => setLiveConnected(false));
});

afterEach(() => {
  jest.useRealTimers();
});

describe('plugin nudges on the line', () => {
  it('reach plugin listeners, and chat nudges do not', () => {
    const plugin: (PluginNudge | null)[] = [];
    const chat: unknown[] = [];
    const offPlugin = onPluginNudge((n) => plugin.push(n));
    const offChat = onNudge((n) => chat.push(n));

    receiveNudge(JSON.stringify({ plugin: 'exam_board', topic: 'results', scope: '42' }));
    receiveNudge(JSON.stringify({ chat: 3, kind: 'message' }));
    receiveNudge(JSON.stringify({ plugin: 'exam_board' }));
    receiveNudge('not json');
    offPlugin();
    offChat();

    expect(plugin).toEqual([{ plugin: 'exam_board', topic: 'results', scope: '42' }]);
    expect(chat).toEqual([{ chat: 3, kind: 'message' }]);
  });
});

describe('a block that follows a live topic', () => {
  it('fetches again on its own topic, and not on another plugin\'s of the same name', async () => {
    mockApiClient.mockResolvedValue(answer({ passed: 12 }));
    renderBlocks(stat({ liveTopic: 'exam_board:results' }));
    await screen.findByText('12');
    expect(mockApiClient).toHaveBeenCalledTimes(1);

    nudge({ plugin: 'other_plugin', topic: 'results' });
    nudge({ plugin: 'exam_board', topic: 'intake' });
    expect(mockApiClient).toHaveBeenCalledTimes(1);

    mockApiClient.mockResolvedValue(answer({ passed: 13 }));
    nudge({ plugin: 'exam_board', topic: 'results', scope: '7' });
    await screen.findByText('13');
    expect(mockApiClient).toHaveBeenCalledTimes(2);
    expect(mockApiClient.mock.calls[1][0]).toBe('/api/v1/exams/summary');
  });

  it('keeps its numbers on screen while it fetches again', async () => {
    mockApiClient.mockResolvedValueOnce(answer({ passed: 12 }));
    const { container } = renderBlocks(stat({ liveTopic: 'exam_board:results' }));
    await screen.findByText('12');

    let finish: (r: Response) => void = () => undefined;
    mockApiClient.mockReturnValueOnce(new Promise<Response>((resolve) => (finish = resolve)));
    nudge({ plugin: 'exam_board', topic: 'results' });
    expect(container.querySelector('[data-slot="block-data-loading"]')).toBeNull();
    expect(screen.getByText('12')).toBeInTheDocument();

    await act(async () => finish(answer({ passed: 14 })));
    await screen.findByText('14');
  });

  it('a block without a topic ignores nudges', async () => {
    mockApiClient.mockResolvedValue(answer({ passed: 12 }));
    renderBlocks(stat({}));
    await screen.findByText('12');
    nudge({ plugin: 'exam_board', topic: 'results' });
    expect(mockApiClient).toHaveBeenCalledTimes(1);
  });
});

describe('refreshSeconds', () => {
  it('polls while the line is not open, and leaves it to the nudge while it is', async () => {
    jest.useFakeTimers();
    mockApiClient.mockResolvedValue(answer({ passed: 12 }));
    renderBlocks(stat({ liveTopic: 'exam_board:results', refreshSeconds: 60 }));
    await screen.findByText('12');
    expect(mockApiClient).toHaveBeenCalledTimes(1);

    await act(async () => {
      jest.advanceTimersByTime(60_000);
    });
    await waitFor(() => expect(mockApiClient).toHaveBeenCalledTimes(2));

    // The line opens: anything may have changed before it, so one fetch now…
    act(() => setLiveConnected(true));
    await waitFor(() => expect(mockApiClient).toHaveBeenCalledTimes(3));
    // …and no more polling every minute.
    await act(async () => {
      jest.advanceTimersByTime(5 * 60_000);
    });
    expect(mockApiClient).toHaveBeenCalledTimes(3);
  });
});

describe('usePluginData reload', () => {
  it('keeps the last good data and its time when a quiet fetch fails', async () => {
    mockApiClient.mockResolvedValueOnce(answer({ passed: 12 }));
    const { result } = renderHook(() => usePluginData('/api/v1/exams/summary', (b) => b as { passed: number }));
    await waitFor(() => expect(result.current.status).toBe('ready'));
    const first = result.current.status === 'ready' ? result.current.fetchedAt : 0;

    mockApiClient.mockResolvedValueOnce(answer(null, false));
    act(() => {
      if (result.current.status === 'ready') result.current.reload();
    });
    expect(result.current.status).toBe('ready');
    await waitFor(() => expect(mockApiClient).toHaveBeenCalledTimes(2));
    await act(async () => undefined);

    expect(result.current).toMatchObject({ status: 'ready', data: { passed: 12 }, fetchedAt: first });
  });

  it('the Refresh button still shows loading', async () => {
    mockApiClient.mockResolvedValueOnce(answer({ passed: 12 }));
    const { result } = renderHook(() => usePluginData('/api/v1/exams/summary', (b) => b as { passed: number }));
    await waitFor(() => expect(result.current.status).toBe('ready'));
    mockApiClient.mockReturnValueOnce(new Promise<Response>(() => undefined));
    act(() => {
      if (result.current.status === 'ready') result.current.refresh();
    });
    expect(result.current.status).toBe('loading');
  });
});

describe('how old the data is', () => {
  it('says nothing while the data is fresh', () => {
    const { container } = render(<DataAge fetchedAt={Date.now() - 60_000} />);
    expect(container.textContent).toBe('');
  });

  it('says how many minutes once it is older than a few', () => {
    render(<DataAge fetchedAt={Date.now() - STALE_AFTER_MS - 2 * 60_000} />);
    expect(screen.getByText('Updated 5 minutes ago')).toBeInTheDocument();
  });

  it('counts in hours after an hour', () => {
    render(<DataAge fetchedAt={Date.now() - 3 * 3_600_000} />);
    expect(screen.getByText('Updated 3 hours ago')).toBeInTheDocument();
  });

  it('keeps Western digits in Arabic', () => {
    mockLanguage = 'ar';
    const { container } = render(<DataAge fetchedAt={Date.now() - 5 * 60_000} />);
    expect(container.textContent).toMatch(/5/);
    expect(container.textContent).not.toMatch(/[٠-٩]/);
  });

  it('appears on a data-bound block whose data has aged', async () => {
    jest.useFakeTimers({ now: new Date('2026-12-18T09:00:00Z') });
    mockApiClient.mockResolvedValue(answer({ passed: 12 }));
    const { container } = renderBlocks(stat({}));
    await screen.findByText('12');
    expect(container.querySelector('[data-slot="block-data-age"]')).toBeNull();

    await act(async () => {
      jest.advanceTimersByTime(4 * 60_000);
    });
    expect(container.querySelector('[data-slot="block-data-age"]')?.textContent).toBe('Updated 4 minutes ago');
  });
});
