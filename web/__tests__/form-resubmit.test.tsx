/**
 * Changing a submission that was sent back (WHIT-920, WHIT-1709): the earlier answers
 * come back whole, table rows included, and a file already attached needn't be attached
 * again even when the question is required. Northwind's supplier form.
 */

import React, { Suspense } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import FillFormPage from '@/app/(protected)/forms/[id]/page';

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false, loading: false }) }));
let query = '';
jest.mock('next/navigation', () => ({
  ...jest.requireActual('next/navigation'),
  useSearchParams: () => new URLSearchParams(query),
}));

const field = (key: string, type: string, position: number, more: object = {}) => ({
  field_key: key,
  field_type: type,
  label: { en: `Question ${key}` },
  help_text: null,
  is_required: true,
  options: [],
  multi_valued: false,
  position,
  ...more,
});

const rendered = {
  form: { id: 7, name: { en: 'Supplier request' }, description: null, status: 'published' },
  fields: [
    field('supplier', 'text', 1),
    field('crew', 'repeating', 2, { validation: { columns: [{ key: 'person', type: 'text', label: { en: 'Person' } }, { key: 'lead', type: 'checkbox', label: { en: 'Lead' } }] } }),
    field('paper', 'file', 3),
    field('sign', 'signature', 4),
  ],
  sections: [{ key: null, field_keys: ['supplier', 'crew', 'paper', 'sign'] }],
  prefill: {},
  unresolved_prefill: [],
  accepts_submissions: true,
};

const json = (status: number, body: unknown) => ({ ok: status < 400, status, json: async () => body });
const client = jest.fn();

async function open(search: string) {
  query = search;
  client.mockReset();
  client.mockImplementation(async (url: string, init?: { method?: string }) => {
    if (url.endsWith('/render')) return json(200, { data: rendered });
    if (url.includes('/form-submissions/') && (init?.method ?? 'GET') === 'GET') {
      return json(200, {
        data: {
          data: { supplier: 'Northwind', crew: [{ person: 'Sam', lead: true }], paper: true, sign: { name: 'Sam Rivera', signed_at: '2026-01-01T00:00:00Z' } },
          progress: { can_resubmit: true, notes: [{ kind: 'sent_back', note: 'Add the crates.' }, { kind: 'note', note: 'Thank you.' }, { kind: 'sent_back', note: '1. Name the driver.\n2. Sign again.' }] },
        },
      });
    }

    return json(200, { data: { reference: null } });
  });
  global.fetch = client as unknown as typeof fetch;
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <FillFormPage params={Promise.resolve({ id: '7' })} />
      </Suspense>
    );
  });
  await screen.findByLabelText(/Question supplier/);
}

const box = (id: string) => document.getElementById(`field-${id}`) as HTMLInputElement;

it('brings back rows and the attached file, and asks for the signature again', async () => {
  await open('edit=9');
  expect(box('crew-0-person').value).toBe('Sam');
  expect(screen.getByText('Attached earlier. It stays as it is.')).toBeTruthy();
  expect(box('sign').value).toBe('');

  await userEvent.type(box('sign'), 'Sam Rivera');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(client.mock.calls.some(([, init]) => init?.method === 'PUT')).toBe(true));
  const sent = JSON.parse(client.mock.calls.find(([, init]) => init?.method === 'PUT')?.[1].body);
  // `true` is what the server reads as the file already attached.
  expect(sent.data).toEqual({ supplier: 'Northwind', crew: [{ person: 'Sam', lead: true }], paper: true, sign: { name: 'Sam Rivera' } });
});

it('carries no file into a new submission started from an old one', async () => {
  await open('from=9');
  expect(box('crew-0-person').value).toBe('Sam');
  expect(screen.queryByText('Attached earlier. It stays as it is.')).toBeNull();
});

it('shows what is asked now line by line, and what was asked the time before', async () => {
  await open('edit=9');
  const now = screen.getByRole('heading', { name: 'What to change' }).nextElementSibling as HTMLElement;
  expect(now.textContent).toBe('1. Name the driver.\n2. Sign again.');
  expect(now.className).toContain('whitespace-pre-line');
  expect(now.getAttribute('dir')).toBe('auto');
  expect(screen.getByText('What was asked before').closest('details')?.textContent).toContain('Add the crates.');
  expect(screen.queryByText('Thank you.')).toBeNull();
  expect(screen.getByText(/not saved until you send it/)).toBeTruthy();
});
