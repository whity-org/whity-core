/**
 * WHIT-1985: a column or field is called what the plugin says, in the reader's
 * language, and the same on the list, its form and the record page. A plugin
 * that says nothing keeps the name made from the key.
 */

import React from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import {
  deriveCrudModel,
  withReaderLabels,
  type OpenApiSpec,
  type SchemaObject,
} from '@/lib/plugin-crud-schema';
import type { PluginFeature } from '@/lib/plugin-features';

let dir: 'ltr' | 'rtl' = 'ltr';
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir }) }));
const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiClient(...args),
}));
jest.mock('next/navigation', () => ({
  useParams: () => ({}),
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: jest.fn() }),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ hasPermission: () => true }),
}));

import { CrudRecordScreen } from '@/components/plugin/crud-record-screen';
import { CrudScreen } from '@/components/plugin/crud-screen';

const BASE = '/api/v1/demo/notices';

const PROPERTIES: Record<string, SchemaObject> = {
  title: { type: 'string', 'x-whity-label': { ar: 'العنوان', en: 'Headline' } },
  is_published: { type: 'boolean', 'x-whity-label': 'Live' },
  sort_order: { type: 'integer' },
};

const SPEC: OpenApiSpec = {
  paths: {
    [BASE]: {
      get: {
        responses: {
          '200': {
            content: {
              'application/json': {
                schema: {
                  type: 'object',
                  properties: {
                    data: {
                      type: 'array',
                      items: { type: 'object', properties: { id: { type: 'integer' }, ...PROPERTIES } },
                    },
                  },
                },
              },
            },
          },
        },
      },
      post: {
        requestBody: {
          content: { 'application/json': { schema: { type: 'object', properties: PROPERTIES } } },
        },
      },
    },
    [`${BASE}/{id}`]: {
      patch: {
        requestBody: {
          content: { 'application/json': { schema: { type: 'object', properties: PROPERTIES } } },
        },
      },
      delete: {},
    },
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

const ROW = { id: 1, title: 'Closed on Friday', is_published: true, sort_order: 3 };

const response = (body: unknown) =>
  Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });

beforeEach(() => {
  global.fetch = jest.fn(() => response(SPEC)) as unknown as typeof fetch;
  mockApiClient.mockImplementation((url: string) =>
    response({ data: url === BASE ? [ROW] : ROW })
  );
});

describe('withReaderLabels', () => {
  const model = deriveCrudModel(SPEC, BASE);
  const labels = (reader: 'ltr' | 'rtl') =>
    withReaderLabels(model, reader).columns.map((column) => column.label);

  it("uses the reader's language, one name for everybody, or the key", () => {
    expect(labels('rtl')).toEqual(['ID', 'العنوان', 'Live', 'Sort Order']);
    expect(labels('ltr')).toEqual(['ID', 'Headline', 'Live', 'Sort Order']);
  });

  it('names the columns and both forms alike', () => {
    const arabic = withReaderLabels(model, 'rtl');
    const names = ['العنوان', 'Live', 'Sort Order'];
    expect(arabic.createFields.map((field) => field.label)).toEqual(names);
    expect(arabic.editFields.map((field) => field.label)).toEqual(names);
  });

  it('ignores a label that says nothing', () => {
    const spec = JSON.parse(
      JSON.stringify(SPEC).replace('"x-whity-label":"Live"', '"x-whity-label":{"ar":" "}')
    ) as OpenApiSpec;
    expect(withReaderLabels(deriveCrudModel(spec, BASE), 'rtl').columns[2].label).toBe(
      'Is Published'
    );
  });
});

describe('the pages', () => {
  afterEach(() => {
    dir = 'ltr';
  });

  it('shows the Arabic name in the list and in its form', async () => {
    dir = 'rtl';
    render(<CrudScreen feature={FEATURE} />);
    await waitFor(() => expect(screen.getAllByText('Closed on Friday').length).toBeGreaterThan(0));
    expect(screen.getAllByText('العنوان').length).toBeGreaterThan(0);
    expect(screen.queryByText('Headline')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: /^create$/i }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText(/العنوان/)).toBeInTheDocument();
  });

  it('shows the same name on the record page, and follows a change of language', async () => {
    dir = 'rtl';
    const page = <CrudRecordScreen feature={FEATURE} recordId="1" onBack={() => undefined} />;
    const { rerender } = render(page);
    expect(await screen.findByLabelText(/العنوان/)).toBeInTheDocument();

    dir = 'ltr';
    rerender(<CrudRecordScreen feature={FEATURE} recordId="1" onBack={() => undefined} />);
    expect(await screen.findByLabelText(/Headline/)).toBeInTheDocument();
  });
});
