/**
 * The shared import screen (WHIT-1326, design section 34 §6.5): it draws
 * every kind from the server's description alone. The kinds offered make the
 * picker; a kind's targets name the columns; its required targets and options
 * hold the check back until they are met; then upload, check and run go to
 * the kind's own `path`.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

const GET = jest.fn();
const apiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: jest.fn() },
  apiFetch: (...a: unknown[]) => apiFetch(...a),
}));

let language = 'en';
jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), useLanguageCode: () => language }));

import { ImportScreen } from '@/components/import/import-screen';

const text = (en: string, ar = en) => ({ en, ar });
const words = { title: text('Import things'), create: text('New things'), update: text('Updated'), run: text('Import {count} things') };

const stock = {
  key: 'example.stock',
  label: text('Stock'),
  description: text('What each shelf holds.'),
  path: '/api/v1/example/imports/stock',
  area: 'example',
  back: { href: '/example', label: text('Go to things') },
  targets: [
    { key: 'code', label: text('Code'), hint: null },
    { key: 'shelf', label: text('Shelf'), hint: null },
  ],
  required: ['code'],
  options: [
    {
      key: 'shelf_id',
      type: 'select',
      label: text('Shelf for rows that name none'),
      hint: null,
      choices: [
        { value: 3, label: text('Top shelf') },
        { value: 4, label: text('Bottom shelf') },
      ],
      default: null,
      required_unless: 'shelf',
      value_type: 'int',
      placeholder: null,
    },
  ],
  words,
};
const notes = {
  ...stock,
  key: 'example.notes',
  label: text('Notes'),
  description: text('Notes.'),
  path: '/api/v1/example/imports/notes',
  options: [],
  words: { ...words, title: text('Import notes') },
};

const job = (over: Record<string, unknown> = {}) => ({
  id: 9,
  file_name: 'stock.csv',
  status: 'uploaded',
  row_count: 2,
  columns: [
    { index: 0, header: 'Code', examples: ['A1'], empty: false, suggestion: { target: 'code', confidence: 'sure' } },
    { index: 1, header: 'Qty', examples: ['4'], empty: false, suggestion: null },
  ],
  targets: [
    { key: 'code', label: 'Code' },
    { key: 'shelf', label: 'Shelf' },
  ],
  options: null,
  summary: null,
  imported_at: null,
  undone_at: null,
  undo_until: null,
  can_undo: false,
  created_at: '2026-11-22T10:00:00Z',
  ...over,
});

const json = (data: unknown, status = 200) => new Response(JSON.stringify({ data }), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
  language = 'en';
  GET.mockReset();
  apiFetch.mockReset();
  jest.useRealTimers();
});

it('offers every kind the server describes and starts on none when there are several', async () => {
  GET.mockResolvedValue({ data: { data: [stock, notes] }, response: new Response(null, { status: 200 }) });

  render(<ImportScreen />);

  expect(await screen.findByTestId('import-kind-example.stock')).toHaveTextContent('Stock');
  expect(screen.getByTestId('import-kind-example.notes')).toHaveTextContent('Notes');
  expect(screen.queryByTestId('import-read')).not.toBeInTheDocument();

  fireEvent.click(screen.getByTestId('import-kind-example.notes'));
  expect(screen.getByRole('heading', { name: 'Import notes' })).toBeInTheDocument();
  expect(screen.getByTestId('import-read')).toBeInTheDocument();
});

it('holds the check until the kind’s option or its column is chosen', async () => {
  GET.mockResolvedValue({ data: { data: [stock] }, response: new Response(null, { status: 200 }) });
  apiFetch.mockImplementation(async (url: string) => (url === '/api/v1/example/imports/stock' ? json(job(), 201) : json(null, 404)));

  render(<ImportScreen kind="example.stock" />);

  const input = await screen.findByLabelText('Spreadsheet');
  fireEvent.change(input, { target: { files: [new File(['Code,Qty\nA1,4'], 'stock.csv', { type: 'text/csv' })] } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('import-read'));
  });

  // No place for the whole file and no Shelf column: Whity asks, and checks nothing.
  expect(await screen.findByTestId('import-problem')).toHaveTextContent('Choose “Shelf for rows that name none”, or the column with the Shelf.');
  expect(apiFetch).toHaveBeenCalledTimes(1);
  expect(screen.getByTestId('import-run')).toBeDisabled();
  // The kind's own choice is drawn under the matching.
  expect(screen.getByText('Shelf for rows that name none')).toBeInTheDocument();
});

it('names a missing required column in the reader’s words', async () => {
  GET.mockResolvedValue({ data: { data: [notes] }, response: new Response(null, { status: 200 }) });
  apiFetch.mockResolvedValue(
    json(job({ columns: [{ index: 0, header: 'Qty', examples: ['4'], empty: false, suggestion: null }] }), 201)
  );

  render(<ImportScreen />);

  const input = await screen.findByLabelText('Spreadsheet');
  fireEvent.change(input, { target: { files: [new File(['Qty\n4'], 'notes.csv', { type: 'text/csv' })] } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('import-read'));
  });

  expect(await screen.findByTestId('import-problem')).toHaveTextContent('Choose the column with the Code.');
  await waitFor(() => expect(apiFetch).toHaveBeenCalledTimes(1));
});

it('checks with the matching and runs on the kind’s path when nothing is missing', async () => {
  GET.mockResolvedValue({ data: { data: [notes] }, response: new Response(null, { status: 200 }) });
  apiFetch.mockImplementation(async (url: string) => {
    if (url === '/api/v1/example/imports/notes') return json(job(), 201);
    if (url === '/api/v1/example/imports/notes/9/check') {
      return json(job({ status: 'checked', summary: { create: 2, update: 1, skip: 0, rows: [] } }));
    }
    if (url === '/api/v1/example/imports/notes/9/run') {
      return json(job({ status: 'imported', can_undo: true, summary: { create: 2, update: 1, skip: 0 } }));
    }
    return json(null, 404);
  });

  render(<ImportScreen />);

  const input = await screen.findByLabelText('Spreadsheet');
  fireEvent.change(input, { target: { files: [new File(['Code\nA1'], 'notes.csv', { type: 'text/csv' })] } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('import-read'));
  });

  expect(await screen.findByTestId('import-create', {}, { timeout: 3000 })).toHaveTextContent('2');
  const check = apiFetch.mock.calls.find(([url]) => url === '/api/v1/example/imports/notes/9/check');
  expect(JSON.parse(String((check?.[1] as RequestInit).body))).toEqual({ mapping: { '0': 'code' } });

  const run = screen.getByTestId('import-run');
  expect(run).toHaveTextContent('Import 3 things');
  await act(async () => {
    fireEvent.click(run);
  });
  expect(await screen.findByTestId('import-undo')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Go to things' })).toHaveAttribute('href', '/example');
});

describe('why it was refused, or a row left out (#3480)', () => {
  const refused = (details: Record<string, unknown>) =>
    new Response(JSON.stringify({ error: 'Two columns go to Code; choose one', details }), { status: 422, headers: { 'Content-Type': 'application/json' } });
  const checkWith = async (answer: () => Response) => {
    GET.mockResolvedValue({ data: { data: [notes] }, response: new Response(null, { status: 200 }) });
    apiFetch.mockImplementation(async (url: string) =>
      url.endsWith('/check') ? answer() : json(job({ targets: [{ key: 'field:colour', label: 'Colour' }] }), 201)
    );
    render(<ImportScreen />);
    fireEvent.change(await screen.findByLabelText('Spreadsheet'), { target: { files: [new File(['Code\nA1'], 'notes.csv', { type: 'text/csv' })] } });
    await act(async () => {
      fireEvent.click(screen.getByTestId('import-read'));
    });
  };
  const skipping = (row: Record<string, unknown>) => () =>
    json(job({ status: 'checked', summary: { create: 0, update: 0, skip: 1, rows: [{ row: 4, action: 'skip', name: 'A1', ...row }] } }));
  // The tests have no Arabic words, so what counts is that the screen's own sentence is asked for.
  const later = { timeout: 3000 };

  it('has its own words for a reader of another language, with the names of the fields', async () => {
    language = 'ar';
    await checkWith(() => refused({ code: 'column_twice', to: 'code' }));
    expect(await screen.findByText('Two columns go to Code. Choose one.', {}, later)).toBeInTheDocument();
  });

  it('keeps the server’s sentence for English readers and for a code nobody has words for', async () => {
    await checkWith(() => refused({ code: 'column_twice', to: 'code' }));
    expect(await screen.findByText('Two columns go to Code; choose one', {}, later)).toBeInTheDocument();
  });

  it('words a row left out, naming one of the workspace’s own fields', async () => {
    language = 'ar';
    await checkWith(skipping({ reason: 'Colour is too much', why: { code: 'too_long', field: 'field:colour', max: 60 } }));
    expect(await screen.findByText('Row 4: Colour is longer than 60 characters', {}, later)).toBeInTheDocument();
  });

  it('shows the sentence of a row checked before the codes were kept', async () => {
    language = 'ar';
    await checkWith(skipping({ reason: 'No name' }));
    expect(await screen.findByText('Row 4: No name', {}, later)).toBeInTheDocument();
  });
});

describe('after an undo', () => {
  const undoWith = async (summary: Record<string, unknown>) => {
    GET.mockResolvedValue({ data: { data: [notes] }, response: new Response(null, { status: 200 }) });
    apiFetch.mockImplementation(async (url: string) => {
      const counts = { create: 2, update: 1, skip: 0, rows: [] };
      if (url === '/api/v1/example/imports/notes') return json(job(), 201);
      if (url.endsWith('/9/check')) return json(job({ status: 'checked', summary: counts }));
      if (url.endsWith('/9/run')) return json(job({ status: 'imported', can_undo: true, summary: counts }));
      if (url.endsWith('/9/undo')) return json(job({ status: 'undone', summary: { ...counts, ...summary } }));
      return json(null, 404);
    });
    render(<ImportScreen />);
    fireEvent.change(await screen.findByLabelText('Spreadsheet'), { target: { files: [new File(['Code\nA1'], 'notes.csv', { type: 'text/csv' })] } });
    await act(async () => {
      fireEvent.click(screen.getByTestId('import-read'));
    });
    await screen.findByTestId('import-create', {}, { timeout: 3000 });
    await act(async () => {
      fireEvent.click(screen.getByTestId('import-run'));
    });
    const undo = await screen.findByTestId('import-undo');
    await act(async () => {
      fireEvent.click(undo);
    });
    return screen.findByTestId('import-undone');
  };

  it('says everything is as before when it is', async () => {
    expect(await undoWith({})).toHaveTextContent('Everything is as it was before it.');
    expect(screen.queryByTestId('import-kept-changed')).not.toBeInTheDocument();
  });

  it('counts and names what stayed', async () => {
    const said = await undoWith({
      kept: {
        changed: 3,
        archived: 1,
        rows: [
          { name: 'Northwind', result: 'changed', reason: 'Changed after the import' },
          { name: 'Orbit', result: 'archived', reason: 'Something was added to it' },
        ],
      },
    });
    expect(said).not.toHaveTextContent('Everything is as it was before it.');
    expect(screen.getByTestId('import-kept-changed')).toHaveTextContent('Changed after the import, so the newer values stay: 3');
    expect(screen.getByTestId('import-kept-changed')).toHaveTextContent('Northwind');
    expect(screen.getByTestId('import-kept-changed')).toHaveTextContent('And 2 more');
    expect(screen.getByTestId('import-kept-archived')).toHaveTextContent('Orbit');
  });
});

describe('archived contacts the rows are about', () => {
  it('brings them back unless told not to, and names the ones somebody archived', async () => {
    GET.mockResolvedValue({ data: { data: [notes] }, response: new Response(null, { status: 200 }) });
    const bodies: Record<string, unknown>[] = [];
    apiFetch.mockImplementation(async (url: string, init?: { body?: string }) => {
      if (url === '/api/v1/example/imports/notes') return json(job(), 201);
      if (url.endsWith('/9/check')) {
        const body = JSON.parse(init?.body ?? '{}') as Record<string, unknown>;
        bodies.push(body);
        const archived = {
          by_undo: 1,
          by_hand: 1,
          rows: [
            { row: 2, name: 'Northwind', contact_id: 4, result: 'by_undo' },
            { row: 3, name: 'Orbit', contact_id: 5, result: 'by_hand' },
          ],
        };
        const back = body.bring_back !== false;
        return json(job({ status: 'checked', summary: { create: back ? 1 : 2, update: back ? 1 : 0, skip: 0, rows: [], archived } }));
      }
      return json(null, 404);
    });
    render(<ImportScreen />);
    fireEvent.change(await screen.findByLabelText('Spreadsheet'), { target: { files: [new File(['Code\nA1'], 'notes.csv', { type: 'text/csv' })] } });
    await act(async () => {
      fireEvent.click(screen.getByTestId('import-read'));
    });

    const box = await screen.findByRole('checkbox', { name: 'Bring back the archived contact' }, { timeout: 3000 });
    expect(box).toBeChecked();
    expect(bodies[0]).not.toHaveProperty('bring_back');
    expect(screen.getByTestId('import-archived-by-undo')).toHaveTextContent('Northwind');
    expect(screen.getByTestId('import-archived-by-hand')).toHaveTextContent('Archived by somebody, so not brought back: 1');
    expect(screen.getByTestId('import-archived-by-hand')).toHaveTextContent('Orbit');

    await act(async () => {
      fireEvent.click(box);
    });
    await waitFor(() => expect(screen.getByTestId('import-create')).toHaveTextContent('2'), { timeout: 3000 });
    expect(bodies[bodies.length - 1]).toHaveProperty('bring_back', false);
    expect(screen.getByRole('checkbox', { name: 'Bring back the archived contact' })).not.toBeChecked();
  });
});
