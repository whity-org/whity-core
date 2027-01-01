/**
 * The guided way on a long form (WHIT-1709): short questions share a screen, a change
 * from the last screen goes straight back to it, and nothing is lost or left unlabelled.
 * Northwind's supplier form, invented questions.
 */

import React, { useState } from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer, UploadedFileRef } from '@/components/forms/form-fields';
import { FormFill, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import type { RefusalBody } from '@/components/forms/form-refusals';
import { guidedScreens } from '@/components/forms/guided-screens';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

const YES_NO = [
  { value: 'yes', label: { en: 'Yes' } },
  { value: 'no', label: { en: 'No' } },
];

let position = 0;
function field(key: string, overrides: Partial<FillableField> = {}): FillableField {
  position += 1;

  return {
    field_key: key,
    field_type: 'text',
    label: { en: `Question ${key}` },
    help_text: null,
    is_required: false,
    options: [],
    multi_valued: false,
    position,
    visible_when: null,
    ...overrides,
  };
}

const FIELDS: FillableField[] = [
  field('name', { is_required: true }),
  field('email'),
  field('phone'),
  field('city'),
  field('story', { field_type: 'textarea' }),
  field('goods', {
    field_type: 'multiselect',
    multi_valued: true,
    options: Array.from({ length: 12 }, (_, at) => ({ value: `g${at}`, label: { en: `Kind ${at + 1}` } })),
  }),
  field('depot', { field_type: 'select', options: YES_NO }),
  field('depot_where', { is_required: true, visible_when: { field: 'depot', equals: 'yes' } }),
  field('crew', {
    field_type: 'repeating',
    validation: {
      columns: [
        { key: 'person', type: 'text', label: { en: 'Person' }, required: true },
        { key: 'role', type: 'text', label: { en: 'Role' }, required: true },
      ],
    } as FillableField['validation'],
  }),
  field('paper', { field_type: 'file' }),
  field('paper_note'),
  ...Array.from({ length: 12 }, (_, at) => field(`extra${at}`)),
];
const FIRST = FIELDS.slice(0, 11).map((one) => one.field_key);
const SECTIONS: FormSectionSpec[] = [
  { key: 'about', field_keys: FIRST, title: { en: 'About you' }, description: { en: 'Tell us who you are.' } },
  { key: 'more', field_keys: FIELDS.slice(11).map((one) => one.field_key), title: { en: 'More' } },
];

function Harness({
  initial = {},
  submit = jest.fn().mockResolvedValue(null),
  upload,
  onAtStart,
}: {
  initial?: Record<string, Answer>;
  submit?: (answers: Record<string, Answer>) => Promise<RefusalBody | null>;
  upload?: (file: File) => Promise<UploadedFileRef>;
  onAtStart?: (atStart: boolean) => void;
}) {
  const [answers, setAnswers] = useState<Record<string, Answer>>(initial);

  return (
    <FormFill
      fields={FIELDS}
      sections={SECTIONS}
      answers={answers}
      onAnswersChange={setAnswers}
      preferArabic={false}
      submitLabel="Send request"
      submit={submit}
      upload={upload}
      guidedAvailable
      version="guided"
      onAtStart={onAtStart}
    />
  );
}

const button = (name: string | RegExp) => screen.getByRole('button', { name });
const box = (key: string) => document.getElementById(`field-${key}`) as HTMLInputElement;
const onScreen = () => [...document.querySelectorAll('[id^="question-"]')].map((one) => one.id.replace('question-', ''));

async function jump(name: RegExp) {
  await userEvent.click(button(/All sections/));
  await userEvent.click(within(screen.getByTestId('form-finder')).getByRole('button', { name }));
  await waitFor(() => expect(screen.queryByTestId('form-finder')).toBeNull());
}

async function find(words: string) {
  await userEvent.click(button(/All sections/));
  await userEvent.type(screen.getByRole('searchbox', { name: 'Find a question' }), `${words}{Enter}`);
  await waitFor(() => expect(screen.queryByTestId('form-finder')).toBeNull());
}

describe('the guided way on a long form', () => {
  it('puts short questions together, asks every question once and in order, and leaves a short form one at a time', () => {
    const screens = guidedScreens(FIELDS, SECTIONS);
    expect(screens.flatMap((one) => one.keys)).toEqual(FIELDS.map((one) => one.field_key));
    expect(screens[0].keys).toEqual(['name', 'email', 'phone', 'city']);
    // What an answer opens is asked beside it.
    expect(screens.find((one) => one.keys.includes('depot'))?.keys).toContain('depot_where');

    const short = FIELDS.slice(0, 6);
    expect(guidedScreens(short, []).map((one) => one.keys)).toEqual(short.map((one) => [one.field_key]));
  });

  it('says the section, shows its introduction once, and stops on what is required', async () => {
    const onAtStart = jest.fn();
    render(<Harness onAtStart={onAtStart} />);
    expect(screen.getByText('Section 1 of 2')).toBeTruthy();
    expect(screen.getByText('Tell us who you are.')).toBeTruthy();
    expect(onAtStart).toHaveBeenLastCalledWith(true);

    await userEvent.click(button('Next'));
    expect(screen.getByRole('alert').textContent).toBe('Question name is required.');
    await waitFor(() => expect(document.activeElement).toBe(box('name')));

    await userEvent.type(box('name'), 'Northwind');
    await userEvent.click(button('Next'));
    expect(onScreen()).toContain('story');
    expect(screen.queryByText('Tell us who you are.')).toBeNull();
    expect(onAtStart).toHaveBeenLastCalledWith(false);
  });

  it('names every choice of a long list, and every column of a table', async () => {
    render(<Harness />);
    await find('goods');
    expect(screen.getAllByRole('checkbox')).toHaveLength(12);
    expect(screen.getByRole('checkbox', { name: /Kind 12/ })).toBeTruthy();

    await find('crew');
    expect(screen.getByText('Role').className).not.toContain('sr-only');
  });

  it('stops on an empty cell of a row that was started', async () => {
    render(<Harness initial={{ name: 'Northwind', crew: [{ person: 'Sam' }] }} />);
    await find('crew');
    await userEvent.click(button('Next'));
    expect(screen.getByRole('alert').textContent).toContain('Role is required');
    await waitFor(() => expect(document.activeElement).toBe(box('crew-0-role')));
  });

  it('comes straight back to the last screen after a change, by way of what the change opened', async () => {
    render(<Harness initial={{ name: 'Northwind', depot: 'no' }} />);
    await jump(/Review/);
    expect(screen.getAllByTestId('review-section')).toHaveLength(2);

    await userEvent.click(button(/Change Question depot$/));
    await userEvent.click(screen.getByRole('radio', { name: /Yes/ }));
    await userEvent.click(button('Done'));
    // The question it opened is required, so it is asked first.
    expect(screen.getByRole('alert').textContent).toBe('Question depot_where is required.');
    await userEvent.type(box('depot_where'), 'Sunrise Street');
    await userEvent.click(button('Done'));
    expect(screen.getByTestId('guided-heading').textContent).toBe('Check your answers');
  });

  it('opens the refused question from the server, then goes back to sending', async () => {
    const submit = jest
      .fn()
      .mockResolvedValueOnce({ error: 'no', details: { reason: 'invalid_format', field_key: 'email', params: {} } })
      .mockResolvedValueOnce(null);
    render(<Harness submit={submit} initial={{ name: 'Northwind', email: 'nope' }} />);
    await jump(/Review/);
    await userEvent.click(button('Send request'));
    await waitFor(() => expect(onScreen()).toContain('email'));
    expect(screen.getByRole('alert')).toBeTruthy();

    await userEvent.clear(box('email'));
    await userEvent.type(box('email'), 'sam@northwind.example');
    await userEvent.click(button('Done'));
    await userEvent.click(button('Send request'));
    await waitFor(() => expect(submit).toHaveBeenLastCalledWith(expect.objectContaining({ email: 'sam@northwind.example' })));
  });

  it('keeps what was typed while a file was still uploading', async () => {
    let finish: (file: UploadedFileRef) => void = () => undefined;
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} initial={{ name: 'Northwind' }} upload={() => new Promise((resolve) => (finish = resolve))} />);
    await find('paper_note');
    await userEvent.upload(box('paper'), new File(['%PDF-1.7'], 'plan.pdf', { type: 'application/pdf' }));
    await userEvent.type(box('paper_note'), 'Second copy');
    await screen.findByRole('progressbar', { name: 'plan.pdf' });
    await act(async () => finish({ reference: 'ref-1', filename: 'plan.pdf', byte_size: 1 } as UploadedFileRef));
    expect(box('paper_note').value).toBe('Second copy');

    await jump(/Review/);
    await userEvent.click(button('Send request'));
    await waitFor(() => expect(submit).toHaveBeenCalledWith({ name: 'Northwind', paper: 'ref-1', paper_note: 'Second copy' }));
  });
});
