/**
 * Changing a submission that was sent back (WHIT-920, WHIT-1709): the earlier answers
 * come back whole, table rows included, and a file already attached needn't be attached
 * again even when the question is required. Northwind's supplier form.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import FillFormPage from '@/app/(protected)/forms/[id]/page';

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());
let mockUploads = 0;
jest.mock('@/lib/files/upload', () => ({
  ...jest.requireActual('@/lib/files/upload'),
  sendFile: async (_: string, file: File) => ({
    status: 201,
    body: { data: { reference: `ref/${++mockUploads}`, filename: file.name, content_type: file.type, byte_size: file.size, checksum_sha256: 'a' } },
    header: () => null,
  }),
}));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false, loading: false }) }));
let query = '';
jest.mock('next/navigation', () => ({
  ...jest.requireActual('next/navigation'),
  useSearchParams: () => new URLSearchParams(query),
}));

const field = (key: string, type: string, position: number, more: object = {}): Record<string, unknown> => ({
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

/** What the server keeps of the changes, and what it refuses. */
let kept: { data: object; step?: number; version: string; page: string } | null = null;

async function open(search: string, down?: (url: string) => boolean) {
  query = search;
  client.mockReset();
  client.mockImplementation(async (url: string, init?: { method?: string }) => {
    if (down?.(url)) return json(503, {});
    if (url.endsWith('/render')) return json(200, { data: rendered });
    if (url.includes('/changes')) {
      const method = init?.method ?? 'GET';
      if (method === 'GET') return json(200, { data: kept === null ? null : { ...kept, files: {}, updated_at: '2026-12-20 08:00:00' } });
      const from = method === 'PUT' ? JSON.parse(String((init as { body?: string }).body)) : Object.fromEntries(new URL(url, 'http://x').searchParams);
      if (kept === null ? from.seen !== undefined : kept.page !== from.page && kept.version !== from.seen) {
        return json(409, { error: 'no', details: { reason: 'changed_elsewhere' } });
      }
      kept = method === 'DELETE' ? null : { data: from.data, step: from.step, page: from.page, version: `v${++saves}` };

      return json(200, { data: kept === null ? { deleted: true } : { version: kept.version, updated_at: '2026-12-20 08:00:00' } });
    }
    if (url.includes('/form-submissions/') && (init?.method ?? 'GET') === 'GET') {
      return json(200, {
        data: {
          data: { supplier: 'Northwind', crew: [{ person: 'Sam', lead: true }], paper: true, sign: { name: 'Sam Rivera', signed_at: '2026-01-01T00:00:00Z' } },
          files: [{ id: 12, field_key: 'paper', content_type: 'application/pdf', byte_size: 2048, filename: 'plan.pdf' }],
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
  if (down === undefined) await screen.findByLabelText(/Question supplier/);
}

let saves = 0;
beforeEach(() => {
  kept = null;
  saves = 0;
});

const isSend = ([url, init]: [string, { method?: string }?]) => init?.method === 'PUT' && String(url).endsWith('/form-submissions/9');
const box = (id: string) => document.getElementById(`field-${id}`) as HTMLInputElement;

it('brings back rows and the attached file, and asks for the signature again', async () => {
  await open('edit=9');
  expect(box('crew-0-person').value).toBe('Sam');
  expect(screen.getByText(/Sent before, stays as it is/)).toBeTruthy();
  expect(box('sign').value).toBe('');

  await userEvent.type(box('sign'), 'Sam Rivera');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
  const sent = JSON.parse(client.mock.calls.find((call) => isSend(call as never))?.[1].body);
  // `true` is what the server reads as the file already attached.
  expect(sent.data).toEqual({ supplier: 'Northwind', crew: [{ person: 'Sam', lead: true }], paper: true, sign: { name: 'Sam Rivera' } });
});

it('carries no file into a new submission started from an old one', async () => {
  await open('from=9');
  expect(box('crew-0-person').value).toBe('Sam');
  expect(screen.queryByText(/Sent before, stays as it is/)).toBeNull();
});

it('shows what is asked now line by line, and what was asked the time before', async () => {
  await open('edit=9');
  const now = screen.getByRole('heading', { name: 'What to change' }).nextElementSibling as HTMLElement;
  expect(now.textContent).toBe('1. Name the driver.\n2. Sign again.');
  expect(now.className).toContain('whitespace-pre-line');
  expect(now.getAttribute('dir')).toBe('auto');
  expect(screen.getByText('What was asked before').closest('details')?.textContent).toContain('Add the crates.');
  expect(screen.queryByText('Thank you.')).toBeNull();
  expect(screen.getByText(/Your changes are saved as you go/)).toBeTruthy();
});

const theirs = { data: { supplier: 'From the phone', crew: [], paper: true }, step: 0, version: 'phone-1', page: 'phone' };
const saved = { timeout: 5000 };

it('keeps the changes as they work, says when, and brings them back', async () => {
  await open('edit=9');
  await userEvent.clear(box('supplier'));
  await userEvent.type(box('supplier'), 'Northwind Two');
  expect(await screen.findByText(/^Saved at /, undefined, saved)).toBeTruthy();
  expect(kept?.data).toMatchObject({ supplier: 'Northwind Two', paper: true });
  // Nothing of it is in the browser, and nothing was sent.
  expect(JSON.stringify({ ...localStorage, ...sessionStorage })).not.toContain('Northwind Two');
  expect(client.mock.calls.some((call) => isSend(call as never))).toBe(false);
});

it('opens with the kept changes, an emptied answer included, and can go back to what was sent', async () => {
  kept = { ...theirs, data: { supplier: '', paper: true } };
  await open('edit=9');
  expect(screen.getByText(/Your changes from before are back/)).toBeTruthy();
  expect(box('supplier').value).toBe('');
  expect(screen.getByText(/Sent before, stays as it is/)).toBeTruthy();

  await userEvent.click(screen.getByRole('button', { name: 'Go back to what I sent' }));
  expect(await screen.findByRole('alertdialog')).toHaveTextContent('Go back to what you sent?');
  await userEvent.click(screen.getByRole('button', { name: 'Go back' }));
  await waitFor(() => expect(kept).toBeNull());
  expect(box('supplier').value).toBe('Northwind');
});

it('says so when another page changed it, overwrites nothing, and shows the other changes', async () => {
  await open('edit=9');
  kept = theirs;
  await userEvent.type(box('supplier'), ' here');
  await screen.findByText(/You also changed this on another page or device/, undefined, saved);
  expect(kept).toBe(theirs);
  expect(screen.queryByText(/^Saved at /)).toBeNull();

  await userEvent.click(screen.getByRole('button', { name: 'Show the other changes' }));
  await waitFor(() => expect(box('supplier').value).toBe('From the phone'));
  expect(screen.queryByRole('button', { name: 'Show the other changes' })).toBeNull();
  await userEvent.type(box('supplier'), ' too');
  await screen.findByText(/^Saved at /, undefined, saved);
  expect(kept?.data).toMatchObject({ supplier: 'From the phone too' });
});

it('keeps what is on this page when they say so', async () => {
  await open('edit=9');
  kept = theirs;
  await userEvent.type(box('supplier'), ' here');
  await userEvent.click(await screen.findByRole('button', { name: 'Keep what is on this page' }, saved));
  await screen.findByText(/^Saved at /, undefined, saved);
  expect(kept?.data).toMatchObject({ supplier: 'Northwind here' });
});

it('says plainly when the changes could not be saved', async () => {
  await open('edit=9');
  const before = client.getMockImplementation();
  client.mockImplementation(async (url: string, init?: { method?: string }) =>
    url.includes('/changes') && init?.method === 'PUT' ? json(422, { error: 'no', details: { reason: 'draft_too_large' } }) : before?.(url, init)
  );
  await userEvent.type(box('supplier'), '!');
  expect(await screen.findByText(/Your changes could not be saved/, undefined, saved)).toBeTruthy();
});

it('goes on without kept changes that could not be read, and saves nothing over them', async () => {
  kept = theirs;
  let away = true;
  await open('edit=9', (url) => away && url.includes('/changes'));
  await userEvent.click(await screen.findByRole('button', { name: 'Fill it in without them' }));
  await screen.findByLabelText(/Question supplier/);
  away = false;
  expect(box('supplier').value).toBe('Northwind');
  await userEvent.type(box('supplier'), ' here');
  expect(await screen.findByText('What you write here is not saved until you send it.')).toBeTruthy();
  await act(async () => void (await new Promise((done) => setTimeout(done, 2000))));
  expect(kept).toBe(theirs);
});

const sentBody = () => JSON.parse(client.mock.calls.find((call) => isSend(call as never))?.[1].body).data;
const again = async () => {
  await userEvent.type(box('sign'), 'Sam Rivera');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
};

it('names the file sent before, and taking it out is said in so many words, with Undo', async () => {
  rendered.fields[2].is_required = false;
  try {
    await open('edit=9');
    expect(screen.getByTestId('field-paper-attached')).toHaveTextContent(/plan\.pdf.*2 KB.*Sent before, stays as it is/);
    await userEvent.click(screen.getByRole('button', { name: 'Remove plan.pdf' }));
    await screen.findByText(/^Saved at /, undefined, saved);
    expect(kept?.data).toMatchObject({ paper: { files: [] } });

    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    expect(screen.getByTestId('field-paper-attached')).toHaveTextContent('plan.pdf');
    await userEvent.click(screen.getByRole('button', { name: 'Remove plan.pdf' }));
    await again();
    await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
    expect(sentBody().paper).toEqual({ files: [] });
  } finally {
    rendered.fields[2].is_required = true;
  }
});

it('brings back a file taken out, and one that stays beside a new one, from changes not sent yet', async () => {
  rendered.fields[2].validation = { maxFiles: 3 };
  try {
    kept = { ...theirs, data: { supplier: 'Northwind', crew: [{ person: 'Sam' }], paper: { files: [{ keep: 12 }, 'ref/new'] } } };
    await open('edit=9');
    expect(screen.getAllByTestId('field-paper-attached')).toHaveLength(2);
    await again();
    await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
    expect(sentBody().paper).toEqual({ files: [{ keep: 12 }, 'ref/new'] });
  } finally {
    delete rendered.fields[2].validation;
  }
});

const STAYS = 'The earlier file stays with what you sent before. Reviewers can still open it.';
const choose = (name: string) => fireEvent.change(screen.getByTestId('field-paper-input'), { target: { files: [new File(['%PDF-1.4\n%%EOF'], name, { type: 'application/pdf' })] } });

it('says which sent file a new one replaces, also when it was replaced twice, and once that the earlier one stays', async () => {
  mockUploads = 0;
  await open('edit=9');
  expect(screen.queryByText(STAYS)).toBeNull();
  await userEvent.click(screen.getByRole('button', { name: 'Replace plan.pdf' }));
  choose('plan two.pdf');
  await userEvent.click(await screen.findByRole('button', { name: 'Replace plan two.pdf' }));
  choose('plan three.pdf');
  await screen.findByRole('button', { name: 'Replace plan three.pdf' });
  expect(screen.getAllByText(STAYS)).toHaveLength(1);
  await screen.findByText(/^Saved at /, undefined, saved);
  expect(kept?.data).toMatchObject({ paper: { files: [{ file: 'ref/2', replaces: 12 }] } });
  await again();
  await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
  expect(sentBody().paper).toEqual({ files: [{ file: 'ref/2', replaces: 12 }] });
});

it('a file let go over the one that is there is not called a replacement', async () => {
  mockUploads = 0;
  await open('edit=9');
  const files = [new File(['%PDF-1.4\n%%EOF'], 'other.pdf', { type: 'application/pdf' })];
  fireEvent.drop(screen.getByTestId('field-paper-files'), { dataTransfer: { files, types: ['Files'] } });
  await screen.findByRole('button', { name: 'Replace other.pdf' });
  expect(screen.getByText(STAYS)).toBeTruthy();
  await again();
  await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
  expect(sentBody().paper).toEqual({ files: ['ref/1'] });
});

it('what was replaced comes back from changes not sent yet', async () => {
  kept = { ...theirs, data: { supplier: 'Northwind', crew: [{ person: 'Sam' }], paper: { files: [{ file: 'ref/new', replaces: 12 }] } } };
  await open('edit=9');
  expect(screen.getByText(STAYS)).toBeTruthy();
  await again();
  await waitFor(() => expect(client.mock.calls.some((call) => isSend(call as never))).toBe(true));
  expect(sentBody().paper).toEqual({ files: [{ file: 'ref/new', replaces: 12 }] });
});

it('a required file taken out has to be given again before it is sent', async () => {
  await open('edit=9');
  await userEvent.click(screen.getByRole('button', { name: 'Remove plan.pdf' }));
  await again();
  expect(await screen.findByText('Add at least one file here, then try again.')).toBeTruthy();
  await waitFor(() => expect(screen.getByRole('button', { name: 'Choose a file' })).toHaveFocus());
  expect(client.mock.calls.some((call) => isSend(call as never))).toBe(false);
});
