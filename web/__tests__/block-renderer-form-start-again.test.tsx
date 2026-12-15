/**
 * WHIT-1614: a form that CREATES something starts again once it is saved.
 *
 * Left filled in, a second press of the same button sent the same payload
 * again: on a till, the same sale twice. A save that failed keeps what was
 * typed, and a form over something already stored keeps what was saved.
 */

import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';
import { apiFetch as apiClient } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
const mockAddToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockAddToast }) }));
const mockApiClient = apiClient as jest.MockedFunction<typeof apiClient>;

function response(body: unknown, status = 200): Response {
  return { ok: status < 400, status, json: () => Promise.resolve(body) } as unknown as Response;
}

/** Answers reads from `reads` by path, and every write with `write`. */
function serve(write: () => Response, reads: Record<string, unknown> = {}) {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
    Promise.resolve((init?.method ?? 'GET') === 'GET' ? response({ data: reads[url] ?? [] }) : write())
  );
}

function sent(): Array<Record<string, unknown>> {
  return mockApiClient.mock.calls
    .filter(([, init]) => ((init as RequestInit | undefined)?.method ?? 'GET') !== 'GET')
    .map(([, init]) => JSON.parse(String((init as RequestInit).body)) as Record<string, unknown>);
}

function renderBlocks(blocks: unknown[], record?: string) {
  return render(<BlockRenderer blocks={blocks as Block[]} record={record} />);
}

const box = (name: RegExp) => screen.getByRole('textbox', { name });
const press = (name: RegExp) => userEvent.click(screen.getByRole('button', { name }));

const saved = () =>
  waitFor(() => expect(mockAddToast).toHaveBeenCalledWith('Completed successfully', 'success'));

beforeEach(() => {
  mockApiClient.mockReset();
  mockAddToast.mockReset();
});

const till = {
  type: 'form',
  submit: { method: 'POST', endpoint: '/api/v1/shop/sales' },
  children: [
    { type: 'textInput', name: 'code', label: 'Item code', required: true },
    { type: 'textInput', name: 'qty', label: 'How many', default: '1' },
    { type: 'checkbox', name: 'gift', label: 'Gift' },
    { type: 'submitButton', label: 'Take payment' },
  ],
};

describe('a create form', () => {
  it('starts again once it is saved, so a second press sends nothing', async () => {
    serve(() => response({ data: { id: 1 } }, 201));
    renderBlocks([till]);

    await userEvent.type(box(/item code/i), 'BREAD');
    await userEvent.clear(box(/how many/i));
    await userEvent.type(box(/how many/i), '3');
    await userEvent.click(screen.getByRole('checkbox', { name: /gift/i }));
    await press(/take payment/i);

    await waitFor(() => expect(box(/item code/i)).toHaveValue(''));
    expect(box(/how many/i)).toHaveValue('1');
    expect(screen.getByRole('checkbox', { name: /gift/i })).not.toBeChecked();

    await press(/take payment/i);
    expect(await screen.findByText(/item code is required/i)).toBeInTheDocument();
    expect(sent()).toEqual([{ code: 'BREAD', qty: '3', gift: true }]);
  });

  it.each([
    ['a plain refusal', () => response({ error: 'No stock left' }, 409)],
    ['a list of issues', () => response({ issues: [{ message: 'No stock left' }] }, 422)],
  ])('keeps what was typed after %s', async (_name, write) => {
    serve(write);
    renderBlocks([till]);

    await userEvent.type(box(/item code/i), 'BREAD');
    await press(/take payment/i);

    await waitFor(() => expect(mockAddToast).toHaveBeenCalledWith(expect.any(String), 'error'));
    expect(box(/item code/i)).toHaveValue('BREAD');
  });

  it('lets go of a chosen file, whose name the browser keeps', async () => {
    serve(() => response({ data: {} }));
    renderBlocks([
      {
        ...till,
        children: [
          { type: 'fileInput', name: 'sheet', label: 'Sheet', required: true },
          { type: 'submitButton', label: 'Upload' },
        ],
      },
    ]);

    const file = new File(['a,b'], 'items.csv', { type: 'text/csv' });
    file.text = () => Promise.resolve('a,b');
    const input = () => screen.getByLabelText(/sheet/i, { selector: 'input' }) as HTMLInputElement;
    fireEvent.change(input(), { target: { files: [file] } });
    await waitFor(async () => {
      await press(/upload/i);
      expect(sent()).toHaveLength(1);
    });

    await waitFor(() => expect(input().files ?? []).toHaveLength(0));
    await press(/upload/i);
    expect(sent()).toHaveLength(1);
  });
});

describe('a form over something already stored keeps what was saved', () => {
  const name = { type: 'textInput', name: 'name', label: 'Name' };
  const save = { type: 'submitButton', label: 'Save' };

  it.each(['POST', 'PUT', 'PATCH'])('when a dataSource loaded it (%s)', async (method) => {
    serve(() => response({ data: {} }), { '/api/v1/shop/settings': { name: 'Example Bakery' } });
    renderBlocks([
      {
        type: 'form',
        submit: { method, endpoint: '/api/v1/shop/settings' },
        dataSource: { method: 'GET', path: '/api/v1/shop/settings' },
        children: [name, save],
      },
    ]);
    await waitFor(() => expect(box(/name/i)).toHaveValue('Example Bakery'));

    await userEvent.type(box(/name/i), ' 2');
    await press(/save/i);

    await saved();
    expect(box(/name/i)).toHaveValue('Example Bakery 2');
  });

  it('when it updates with PATCH and declares no dataSource', async () => {
    serve(() => response({ data: {} }));
    renderBlocks([
      { type: 'form', submit: { method: 'PATCH', endpoint: '/api/v1/shop/settings' }, children: [name, save] },
    ]);

    await userEvent.type(box(/name/i), 'Example Bakery');
    await press(/save/i);

    await saved();
    expect(box(/name/i)).toHaveValue('Example Bakery');
  });

  it('when its rows came from a source', async () => {
    serve(() => response({ data: {} }), { '/api/v1/shop/lines': [{ title: 'Bread' }] });
    renderBlocks([
      {
        type: 'form',
        submit: { method: 'POST', endpoint: '/api/v1/shop/lines' },
        children: [
          {
            type: 'fieldArray',
            name: 'lines',
            label: 'Lines',
            source: '/api/v1/shop/lines',
            children: [{ type: 'textInput', name: 'title', label: 'Title' }],
          },
          save,
        ],
      },
    ]);
    await waitFor(() => expect(box(/title/i)).toHaveValue('Bread'));

    await userEvent.type(box(/title/i), ' roll');
    await press(/save/i);

    await saved();
    expect(box(/title/i)).toHaveValue('Bread roll');
  });

  it('in the fields a record on the page filled, while the rest start again', async () => {
    serve(() => response({ data: {} }), { '/api/v1/people/7': { name: 'Amro' } });
    const change = {
      type: 'form',
      submit: { method: 'POST', endpoint: '/api/v1/people/{record}/changes' },
      children: [
        { ...name, defaultFrom: 'person.name' },
        { type: 'textInput', name: 'why', label: 'Why' },
        save,
      ],
    };
    renderBlocks(
      [
        {
          type: 'dataRecord',
          id: 'person',
          source: '/api/v1/people/{record}',
          fields: [{ field: 'name', label: 'Person' }],
          children: [{ type: 'recordFields', from: 'person' }],
        },
        {
          type: 'tabs',
          children: [
            { type: 'tab', label: 'About', children: [{ type: 'text', content: 'About' }] },
            { type: 'tab', label: 'Change', children: [change] },
          ],
        },
      ],
      '7'
    );
    await screen.findByText('Amro');
    await userEvent.click(screen.getByRole('tab', { name: 'Change' }));
    expect(box(/name/i)).toHaveValue('Amro');

    await userEvent.type(box(/name/i), ' Saleh');
    await userEvent.type(box(/why/i), 'Typo');
    await press(/save/i);

    await waitFor(() => expect(box(/why/i)).toHaveValue(''));
    expect(box(/name/i)).toHaveValue('Amro Saleh');
  });
});
