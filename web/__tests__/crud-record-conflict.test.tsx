/**
 * WHIT-1986: two people have the same record open. The later save is refused,
 * the person sees who saved and what, keeps what they typed, and decides.
 */

import React from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { OpenApiSpec, SchemaObject } from '@/lib/plugin-crud-schema';
import type { FormBlock, PluginFeature } from '@/lib/plugin-features';

jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiClient(...args),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

import { CrudRecordScreen } from '@/components/plugin/crud-record-screen';
import { FormProvider, useFormBlockContext } from '@/components/plugin/blocks/form-context';

const BASE = '/api/v1/demo/notices';
const FIELDS: Record<string, SchemaObject> = {
  title: { type: 'string' },
  place: { type: 'string' },
};
const json = (schema: SchemaObject) => ({ content: { 'application/json': { schema } } });
const SPEC: OpenApiSpec = {
  paths: {
    [BASE]: {
      get: {
        responses: {
          '200': json({
            type: 'object',
            properties: {
              data: {
                type: 'array',
                items: { type: 'object', properties: { id: { type: 'integer' }, ...FIELDS } },
              },
            },
          }),
        },
      },
    },
    [`${BASE}/{id}`]: { patch: { requestBody: json({ type: 'object', properties: FIELDS }) } },
  },
};
const FEATURE: PluginFeature = {
  id: 'demo-notices',
  plugin: 'Demo',
  label: 'Notices',
  icon: null,
  group: 'plugins',
  order: 1,
  screen: 'crud',
  resource: { basePath: BASE, titleField: 'title' },
  action: null,
  embed: null,
  requiredPermission: 'demo:view',
  capabilities: { canCreate: true, canEdit: true, canDelete: true },
};

const OPENED = { id: 1, title: 'Closed on Friday', place: 'Main hall', _version: 'v1' };
const THEIRS = { id: 1, title: 'Closed all week', place: 'Garden', _version: 'v2' };
const REFUSED = {
  error: 'Somebody saved this record after you opened it.',
  details: { reason: 'record_changed', savedBy: 'Rana Example', savedAt: '2026-12-25T10:30:00Z' },
  current: THEIRS,
};

const answer = (body: unknown, status = 200) =>
  Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });

/** What was sent to save, in order. */
const saves = () =>
  mockApiClient.mock.calls
    .filter(([, init]) => (init as RequestInit | undefined)?.method === 'PATCH')
    .map(([, init]) => ({
      version: (init as { headers: Record<string, string> }).headers['If-Match'],
      body: JSON.parse((init as { body: string }).body) as Record<string, unknown>,
    }));

/** The server: refuses a save that names another version than the stored one. */
function serve(opened: Record<string, unknown>, refusal: unknown = REFUSED) {
  let refusals = 0;
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (init?.method === 'PATCH') {
      const sent = (init.headers as Record<string, string>)['If-Match'];
      if ((sent === '"v1"' || sent === '"1"') && refusals === 0) {
        refusals += 1;
        return answer(refusal, 409);
      }
      return answer({ data: opened });
    }
    const stored = refusals === 0 ? opened : THEIRS;
    return answer({ data: url === BASE ? [stored] : stored });
  });
}

beforeEach(() => {
  mockApiClient.mockReset();
  addToast.mockReset();
  global.fetch = jest.fn(() => answer(SPEC)) as unknown as typeof fetch;
});

describe('the record page', () => {
  async function typeAndSave() {
    render(<CrudRecordScreen feature={FEATURE} recordId="1" onBack={() => undefined} />);
    fireEvent.change(await screen.findByLabelText(/title/i), { target: { value: 'My title' } });
    fireEvent.click(screen.getByTestId('crud-record-save'));
  }

  it('says who saved and what, and loses nothing that was typed', async () => {
    serve(OPENED);
    await typeAndSave();

    const notice = await screen.findByRole('alert');
    expect(saves()[0].version).toBe('"v1"');
    expect(notice).toHaveTextContent('Rana Example');
    expect(notice).toHaveTextContent('2026');
    expect(within(notice).getByText('Closed all week')).toBeInTheDocument();
    expect(within(notice).getByText('Garden')).toBeInTheDocument();
    expect(screen.getByLabelText(/title/i)).toHaveValue('My title');
  });

  it("keeps mine, without undoing what only they changed", async () => {
    serve(OPENED);
    await typeAndSave();
    fireEvent.click(await screen.findByRole('button', { name: 'Save mine' }));

    await waitFor(() => expect(saves()).toHaveLength(2));
    expect(saves()[1]).toEqual({ version: '"v2"', body: { title: 'My title', place: 'Garden' } });
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
  });

  it('takes theirs without saving anything', async () => {
    serve(OPENED);
    await typeAndSave();
    fireEvent.click(await screen.findByRole('button', { name: 'Use their version' }));

    expect(screen.getByLabelText(/title/i)).toHaveValue('Closed all week');
    expect(screen.queryByRole('alert')).toBeNull();
    expect(saves()).toHaveLength(1);
  });

  it('reads the answer of the sync engine too', async () => {
    serve(
      { ...OPENED, _version: undefined, version: 1 },
      { error: 'Version conflict', serverItem: { ...THEIRS, _version: undefined, version: 2 } }
    );
    await typeAndSave();

    const notice = await screen.findByRole('alert');
    expect(notice).toHaveTextContent('Someone else');
    fireEvent.click(screen.getByRole('button', { name: 'Save mine' }));
    await waitFor(() => expect(saves()[1]?.version).toBe('"2"'));
  });

  it("does not take a plugin's own version text for one", async () => {
    serve({ ...OPENED, _version: undefined, version: 'الإصدار 2' });
    await typeAndSave();
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(saves()[0].version).toBeUndefined();
  });

  it('sends no version when the plugin gives none, and shows any other refusal as before', async () => {
    serve({ ...OPENED, _version: undefined });
    await typeAndSave();
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(saves()[0].version).toBeUndefined();

    mockApiClient.mockImplementation((_url: string, init?: RequestInit) =>
      init?.method === 'PATCH' ? answer({ error: 'That title is taken' }, 409) : answer({ data: [OPENED] })
    );
    fireEvent.click(screen.getByTestId('crud-record-save'));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('That title is taken', 'error'));
    expect(screen.queryByRole('alert')).toBeNull();
  });
});

describe("a plugin screen's edit form", () => {
  function Fields() {
    const form = useFormBlockContext();
    return (
      <>
        <input
          aria-label="Title"
          value={String(form?.values.title ?? '')}
          onChange={(event) => form?.setValue('title', event.target.value)}
        />
        <button onClick={() => form?.submit()}>Save</button>
      </>
    );
  }
  const block = {
    type: 'form',
    dataSource: { method: 'GET', path: `${BASE}/1` },
    submit: { method: 'PATCH', endpoint: `${BASE}/1` },
    children: [
      { type: 'textInput', name: 'title', label: 'Title' },
      { type: 'textInput', name: 'place', label: 'Place' },
    ],
  } as unknown as FormBlock;

  it('is refused, shows the other version and can still save mine', async () => {
    serve(OPENED);
    render(
      <FormProvider block={block}>
        <Fields />
      </FormProvider>
    );
    await waitFor(() => expect(screen.getByLabelText('Title')).toHaveValue('Closed on Friday'));
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'My title' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    const notice = await screen.findByRole('alert');
    expect(saves()[0].version).toBe('"v1"');
    expect(saves()[0].body).not.toHaveProperty('_version');
    expect(within(notice).getByText('Garden')).toBeInTheDocument();
    expect(screen.getByLabelText('Title')).toHaveValue('My title');

    fireEvent.click(within(notice).getByRole('button', { name: 'Save mine' }));
    await waitFor(() => expect(saves()).toHaveLength(2));
    expect(saves()[1].version).toBe('"v2"');
    expect(saves()[1].body).toMatchObject({ title: 'My title', place: 'Garden' });
  });

  it('takes theirs, also a field they emptied', async () => {
    serve(OPENED, { ...REFUSED, current: { ...THEIRS, title: null } });
    render(
      <FormProvider block={block}>
        <Fields />
      </FormProvider>
    );
    await waitFor(() => expect(screen.getByLabelText('Title')).toHaveValue('Closed on Friday'));
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'My title' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Use their version' }));

    expect(screen.getByLabelText('Title')).toHaveValue('');
    expect(screen.queryByRole('alert')).toBeNull();
    expect(saves()).toHaveLength(1);
  });
});
