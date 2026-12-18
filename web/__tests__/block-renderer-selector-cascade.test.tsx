/**
 * #2861: cascading selectors, a default selection and filters kept in the URL.
 *
 * term → faculty → courses: the faculty selector narrows its own source from
 * the term, the term starts on the row flagged current, a new term clears the
 * faculty, and on a feature screen (a host that passes `urlQuery`) every
 * selection is mirrored to — and read back from — the query string.
 */

import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import {
  BlockRenderer,
  collectSelectors,
  dependentsOf,
} from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
const mockApiClient = apiClient as jest.MockedFunction<typeof apiClient>;

function stubResponse(body: unknown): Response {
  return { ok: true, status: 200, json: () => Promise.resolve(body) } as unknown as Response;
}

beforeAll(() => {
  window.HTMLElement.prototype.hasPointerCapture = jest.fn();
  window.HTMLElement.prototype.setPointerCapture = jest.fn();
  window.HTMLElement.prototype.releasePointerCapture = jest.fn();
  window.HTMLElement.prototype.scrollIntoView = jest.fn();
});

const TERMS = [
  { id: '2025-2', name: 'Spring 2025', is_current: false },
  { id: '2026-1', name: 'Autumn 2026', is_current: true },
];
const FACULTIES: Record<string, Array<{ id: string; name: string }>> = {
  '2025-2': [{ id: '7', name: 'Baking' }],
  '2026-1': [{ id: '12', name: 'Pastry' }, { id: '13', name: 'Bread' }],
};

beforeEach(() => {
  jest.clearAllMocks();
  window.history.replaceState(null, '', '/admin/x/courses');
  mockApiClient.mockImplementation((url: string) => {
    if (url.startsWith('/api/v1/terms')) return Promise.resolve(stubResponse({ data: TERMS }));
    if (url.startsWith('/api/v1/faculties')) {
      const term = new URL(url, 'http://localhost').searchParams.get('term') ?? '';
      return Promise.resolve(stubResponse({ data: FACULTIES[term] ?? [...FACULTIES['2025-2'], ...FACULTIES['2026-1']] }));
    }
    if (url.startsWith('/api/v1/courses')) return Promise.resolve(stubResponse({ data: [{ title: 'Sourdough' }] }));
    return Promise.resolve(stubResponse({ data: [] }));
  });
});

function renderWrapped(ui: React.ReactElement) {
  return render(ui, { wrapper: ({ children }) => <ToastProvider>{children}</ToastProvider> });
}

function cascade(extra: { term?: Record<string, unknown>; faculty?: Record<string, unknown> } = {}): Block[] {
  return [
    {
      type: 'selector', name: 'term', label: 'Term', source: '/api/v1/terms',
      valueField: 'id', labelField: 'name', defaultField: 'is_current', ...extra.term,
    } as Block,
    {
      type: 'selector', name: 'faculty', label: 'Faculty', source: '/api/v1/faculties',
      valueField: 'id', labelField: 'name', params: [{ param: 'term', from: 'term' }], allowAll: true,
      ...extra.faculty,
    } as Block,
    {
      type: 'dataTable', source: '/api/v1/courses', columns: [{ key: 'title', label: 'Title' }],
      params: [{ param: 'faculty', from: 'faculty' }],
    } as Block,
  ];
}

const calledWith = (url: string) => mockApiClient.mock.calls.some(([u]) => u === url);

async function choose(label: RegExp, option: string) {
  await waitFor(() => expect(screen.getByRole('combobox', { name: label })).not.toBeDisabled());
  await userEvent.click(screen.getByRole('combobox', { name: label }));
  await userEvent.click(await screen.findByRole('option', { name: option }));
}

describe('collectSelectors / dependentsOf', () => {
  it('finds selectors in any slot and follows the cascade transitively, loops included', () => {
    const specs = collectSelectors([
      { type: 'modal', id: 'm', title: 'M', children: [{ type: 'selector', name: 'a', params: [{ param: 'p', from: 'c' }] }] },
      { type: 'selector', name: 'b', params: [{ param: 'p', from: 'a' }, { param: 'q', from: 'row.id' }], syncToUrl: false },
      { type: 'selector', name: 'c', params: [{ param: 'p', from: 'b' }] },
    ]);
    expect(specs).toEqual([
      { name: 'a', parents: ['c'], syncToUrl: true },
      { name: 'b', parents: ['a'], syncToUrl: false },
      { name: 'c', parents: ['b'], syncToUrl: true },
    ]);
    expect(dependentsOf('a', specs)).toEqual(['b', 'c']);
  });
});

describe('BlockRenderer — #2861 cascading selectors', () => {
  it('starts on the default row and narrows the dependent selector from it', async () => {
    renderWrapped(<BlockRenderer blocks={cascade()} />);

    await waitFor(() => expect(calledWith('/api/v1/faculties?term=2026-1')).toBe(true));
    expect(screen.getByRole('combobox', { name: /term/i })).toHaveTextContent('Autumn 2026');
  });

  it('a fixed default applies only when the options offer it', async () => {
    renderWrapped(<BlockRenderer blocks={cascade({ term: { defaultField: undefined, default: '2025-2' } })} />);
    await waitFor(() => expect(calledWith('/api/v1/faculties?term=2025-2')).toBe(true));
  });

  it('choosing another parent clears the dependent selection and re-fetches its options', async () => {
    renderWrapped(<BlockRenderer blocks={cascade()} />);

    await choose(/faculty/i, 'Pastry');
    await waitFor(() => expect(calledWith('/api/v1/courses?faculty=12')).toBe(true));

    mockApiClient.mockClear();
    await choose(/term/i, 'Spring 2025');

    await waitFor(() => expect(calledWith('/api/v1/faculties?term=2025-2')).toBe(true));
    // The faculty was cleared, so the courses are no longer filtered by it.
    await waitFor(() => expect(calledWith('/api/v1/courses')).toBe(true));
    expect(mockApiClient.mock.calls.some(([u]) => String(u).includes('faculty=12'))).toBe(false);
  });

  it('"All" clears the filter', async () => {
    renderWrapped(<BlockRenderer blocks={cascade()} />);

    await choose(/faculty/i, 'Pastry');
    await waitFor(() => expect(calledWith('/api/v1/courses?faculty=12')).toBe(true));
    mockApiClient.mockClear();

    await choose(/faculty/i, 'All');
    await waitFor(() => expect(calledWith('/api/v1/courses')).toBe(true));
    expect(screen.getByRole('combobox', { name: /faculty/i })).toHaveTextContent('All');
  });

  it('leaves the URL alone where the host does not pass urlQuery', async () => {
    const replace = jest.spyOn(window.history, 'replaceState');
    renderWrapped(<BlockRenderer blocks={cascade()} />);
    await waitFor(() => expect(calledWith('/api/v1/faculties?term=2026-1')).toBe(true));
    expect(replace).not.toHaveBeenCalled();
    replace.mockRestore();
  });
});

describe('BlockRenderer — #2861 selections kept in the URL', () => {
  it('opens pre-filtered from the URL: the first fetches already carry the values', async () => {
    window.history.replaceState(null, '', '/admin/x/courses?term=2025-2&faculty=7');
    renderWrapped(<BlockRenderer blocks={cascade()} urlQuery="term=2025-2&faculty=7" />);

    await waitFor(() => expect(calledWith('/api/v1/courses?faculty=7')).toBe(true));
    expect(calledWith('/api/v1/faculties?term=2025-2')).toBe(true);
    // The URL's term wins over the default, and nothing was fetched unfiltered.
    expect(calledWith('/api/v1/faculties?term=2026-1')).toBe(false);
    expect(calledWith('/api/v1/courses')).toBe(false);
    expect(window.location.search).toBe('?term=2025-2&faculty=7');
  });

  it('writes each choice back to the URL, keeping unrelated params, and a cleared one leaves', async () => {
    window.history.replaceState(null, '', '/admin/x/courses?tab=2');
    renderWrapped(<BlockRenderer blocks={cascade()} urlQuery="tab=2" />);

    // The default is written too, so the bookmark says which term it shows.
    await waitFor(() => expect(window.location.search).toBe('?tab=2&term=2026-1'));

    await choose(/faculty/i, 'Bread');
    await waitFor(() => expect(window.location.search).toBe('?tab=2&term=2026-1&faculty=13'));

    await choose(/term/i, 'Spring 2025');
    await waitFor(() => expect(window.location.search).toBe('?tab=2&term=2025-2'));
    expect(window.location.pathname).toBe('/admin/x/courses');
  });

  it('round-trips "All" as an empty param, so a reload keeps it instead of the default', async () => {
    window.history.replaceState(null, '', '/admin/x/courses?term=');
    renderWrapped(<BlockRenderer blocks={cascade({ term: { allowAll: true } })} urlQuery="term=" />);

    await waitFor(() => expect(calledWith('/api/v1/faculties')).toBe(true));
    expect(calledWith('/api/v1/faculties?term=2026-1')).toBe(false);
    expect(screen.getByRole('combobox', { name: /term/i })).toHaveTextContent('All');
    expect(window.location.search).toBe('?term=');
  });

  it('follows the URL when the host hands it a new one (a link to the same screen)', async () => {
    window.history.replaceState(null, '', '/admin/x/courses?term=2026-1&faculty=12');
    const { rerender } = renderWrapped(<BlockRenderer blocks={cascade()} urlQuery="term=2026-1&faculty=12" />);
    await waitFor(() => expect(calledWith('/api/v1/courses?faculty=12')).toBe(true));

    window.history.replaceState(null, '', '/admin/x/courses?term=2026-1&faculty=13');
    rerender(<BlockRenderer blocks={cascade()} urlQuery="term=2026-1&faculty=13" />);
    await waitFor(() => expect(calledWith('/api/v1/courses?faculty=13')).toBe(true));
  });

  it('a selector with syncToUrl: false stays out of the URL', async () => {
    renderWrapped(<BlockRenderer blocks={cascade({ term: { syncToUrl: false } })} urlQuery="term=2025-2" />);

    // Not read from the URL either: the default applies.
    await waitFor(() => expect(calledWith('/api/v1/faculties?term=2026-1')).toBe(true));
    await choose(/faculty/i, 'Pastry');
    await waitFor(() => expect(window.location.search).toBe('?faculty=12'));
  });
});
