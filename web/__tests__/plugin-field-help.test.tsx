/**
 * WHIT-1995: the line of help a plugin writes under a form field. It is plain
 * text, read out with its field and with the field's error, on block screens
 * and on the generated forms. A field without help is drawn as before.
 */

import React from 'react';
import { render, screen } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { deriveCrudModel, withReaderLabels, type OpenApiSpec, type SchemaObject } from '@/lib/plugin-crud-schema';
import type { Block } from '@/lib/plugin-features';
import type { ActionPermission } from '@/hooks/useActionPermission';
import { ToastProvider } from '@/lib/toast-context';
import { apiFetch } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
jest.mock('@/hooks/useActionPermission', () => ({
  useActionPermission: (): ActionPermission => ({ allowed: true, hidden: false, disabled: false, reason: null }) as ActionPermission,
}));

import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import { CrudFields } from '@/components/plugin/crud-form';

const HELP = 'As it is <b>on the lease</b>, *without* the currency.';

beforeEach(() => {
  (apiFetch as jest.Mock).mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ data: [] }) });
});

function renderForm(children: Block[]) {
  const form = {
    type: 'form',
    submit: { method: 'POST', endpoint: '/api/v1/x/save' },
    children: [...children, { type: 'submitButton', label: 'Save' }],
  } as Block;
  return render(<BlockRenderer blocks={[form]} />, { wrapper: ({ children: c }) => <ToastProvider>{c}</ToastProvider> });
}

const options = [{ value: 'a', label: 'A' }];
const INPUTS: Record<string, unknown>[] = [
  { type: 'textInput' },
  { type: 'textArea' },
  { type: 'richTextInput' },
  { type: 'numberInput' },
  { type: 'select', options },
  { type: 'checkbox' },
  { type: 'slider', min: 1, max: 5 },
  { type: 'dateInput' },
  { type: 'fileInput' },
  { type: 'colorInput' },
  { type: 'timeInput' },
  { type: 'weeklyHours' },
  { type: 'checkboxGroup', options },
  { type: 'bilingualText' },
  { type: 'referenceSelect', source: '/api/v1/x/rows', valueField: 'id', labelField: 'name' },
  { type: 'referenceSelect', multiple: true, source: '/api/v1/x/rows', valueField: 'id', labelField: 'name' },
  { type: 'ouScopePicker' },
];

describe('help on a block form', () => {
  it.each(INPUTS.map((input) => [`${String(input.type)}${input.multiple ? ' (several)' : ''}`, input] as const))(
    '%s shows it as plain text and links it',
    async (_, input) => {
      const { container } = renderForm([{ ...input, name: 'rent', label: 'Rent', help: HELP } as unknown as Block]);

      const line = await screen.findByText(HELP);
      expect(line.children).toHaveLength(0);
      const linked = container.querySelectorAll(`[aria-describedby="${line.id}"]`);
      expect(linked.length).toBeGreaterThan(0);
    }
  );

  it.each(INPUTS.map((input) => [`${String(input.type)}${input.multiple ? ' (several)' : ''}`, input] as const))(
    '%s without it adds nothing',
    async (_, input) => {
      const { container } = renderForm([{ ...input, name: 'rent', label: 'Rent' } as unknown as Block]);

      expect((await screen.findAllByText('Rent')).length).toBeGreaterThan(0);
      expect(container.querySelector('[data-slot="field-help"]')).toBeNull();
      expect(container.querySelector('[aria-describedby]')).toBeNull();
    }
  );

  it('is read out together with the error', async () => {
    renderForm([{ type: 'textInput', name: 'rent', label: 'Rent', required: true, help: 'A month’s rent.' } as Block]);
    const input = screen.getByRole('textbox', { name: 'Rent' });
    expect(input).toHaveAccessibleDescription('A month’s rent.');

    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    const error = await screen.findByRole('alert');
    expect(input).toHaveAccessibleDescription(`A month’s rent. ${error.textContent}`);
  });

  it('links each repeated row to its own line', () => {
    const { container } = renderForm([
      {
        type: 'fieldArray',
        name: 'units',
        label: 'Units',
        min: 2,
        default: [{ code: 'A' }, { code: 'B' }],
        children: [{ type: 'textInput', name: 'code', label: 'Code', help: 'As on the door.' }],
      } as unknown as Block,
    ]);

    const lines = [...container.querySelectorAll('[data-slot="field-help"]')].map((line) => line.id);
    expect(lines).toHaveLength(2);
    expect(screen.getAllByRole('textbox', { name: 'Code' }).map((input) => input.getAttribute('aria-describedby'))).toEqual(lines);
    expect(new Set(lines).size).toBe(2);
  });
});

describe('help on a generated form', () => {
  const BASE = '/api/v1/demo/units';
  const model = (properties: Record<string, SchemaObject>) =>
    deriveCrudModel(
      {
        paths: {
          [BASE]: {
            get: { responses: {} },
            post: { requestBody: { content: { 'application/json': { schema: { type: 'object', properties } } } } },
          },
        },
      } as unknown as OpenApiSpec,
      BASE
    );
  const help = (text: unknown, dir: 'ltr' | 'rtl') =>
    withReaderLabels(model({ code: { type: 'string', 'x-whity-help': text } as SchemaObject }), dir).createFields[0].help;

  it("is in the reader's language, else in the other one", () => {
    expect(help({ en: 'As on the door.', ar: 'كما على الباب.' }, 'rtl')).toBe('كما على الباب.');
    expect(help({ en: 'As on the door.', ar: 'كما على الباب.' }, 'ltr')).toBe('As on the door.');
    expect(help({ en: 'As on the door.' }, 'rtl')).toBe('As on the door.');
    expect(help('As on the door.', 'rtl')).toBe('As on the door.');
  });

  it('is left out when it is blank, not a text, or longer than 200 characters', () => {
    expect(help({ en: ' ' }, 'ltr')).toBeUndefined();
    expect(help(7, 'ltr')).toBeUndefined();
    expect(help('ع'.repeat(200), 'rtl')).toBe('ع'.repeat(200));
    expect(help('a'.repeat(201), 'ltr')).toBeUndefined();
  });

  const PROPERTIES: Record<string, SchemaObject> = {
    code: { type: 'string' },
    rent: { type: 'integer' },
    kind: { type: 'string', enum: ['flat', 'shop'] },
    is_open: { type: 'boolean' },
    title: { type: 'object', 'x-whity-localized-text': true, properties: { ar: { type: 'string' }, en: { type: 'string' } } },
  };
  const draw = (properties: Record<string, SchemaObject>, errors: Record<string, string> = {}) => {
    const fields = withReaderLabels(model(properties), 'ltr').createFields;
    const { container } = render(<CrudFields fields={fields} values={{}} errors={errors} onChange={() => undefined} />);
    return { container, fields };
  };

  it('stands under every kind of field, linked with its error', () => {
    const helped = Object.fromEntries(Object.entries(PROPERTIES).map(([key, property]) => [key, { ...property, 'x-whity-help': `About ${key} <i>` }]));
    const { container, fields } = draw(helped, { code: 'Code is required' });

    expect(fields).toHaveLength(5);
    for (const { name } of fields) {
      const line = screen.getByText(`About ${name} <i>`);
      expect(container.querySelectorAll(`[aria-describedby~="${line.id}"]`)).toHaveLength(name === 'title' ? 2 : 1);
    }
    expect(screen.getByLabelText(/^Code/)).toHaveAccessibleDescription('About code <i> Code is required');
  });

  it('adds nothing to fields without it', () => {
    const { container } = draw(PROPERTIES, { code: 'Code is required' });

    expect(container.querySelector('[data-slot="field-help"]')).toBeNull();
    expect(container.querySelector('[aria-describedby]')).toBeNull();
    expect(screen.getByText('Code is required')).not.toHaveAttribute('id');
  });
});
