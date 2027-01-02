/** Files on a whole form (WHIT-2078): they go on over its steps, and Send waits for them. Invented answers for Example Bakery. */

import React, { useState } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer, UploadedFileRef } from '@/components/forms/form-fields';
import { FormFill, type FillableField } from '@/components/forms/form-fill';
import { UploadProblem, type SendOptions } from '@/lib/files/upload';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

const question = (key: string, label: string, position: number, over: Partial<FillableField> = {}): FillableField => ({ field_key: key, field_type: 'file', label: { en: label }, help_text: null, is_required: false, options: [], multi_valued: false, position, visible_when: null, ...over });
const FIELDS = [
  question('licence', 'Trade licence', 1, { is_required: true }),
  question('photos', 'Photos', 2, { validation: { maxFiles: 3 } }),
  question('note', 'A note', 3, { field_type: 'text' }),
];
const pdf = (name: string) => new File(['%PDF-1.7'], name, { type: 'application/pdf' });

let calls: Array<{ file: File; done: (reference?: string) => Promise<void>; fail: (why: UploadProblem) => Promise<void> }> = [];
const upload = jest.fn(
  (file: File, options?: SendOptions) =>
    new Promise<UploadedFileRef>((resolve, reject) => {
      calls.push({
        file,
        // Two copies of a file are two references, as on the server.
        done: (reference = `ref/${file.name}`) => act(async () => resolve({ reference, filename: file.name, content_type: '', byte_size: file.size, checksum_sha256: '' })),
        fail: (why) => act(async () => reject(why)),
      });
      options?.signal?.addEventListener('abort', () => reject(new UploadProblem('cancelled')));
    })
);
const submit = jest.fn().mockResolvedValue(null);

function Harness({ steps = false, guided = false, noteAsked = false, way = 'normal' }: { steps?: boolean; guided?: boolean; noteAsked?: boolean; way?: 'normal' | 'guided' }) {
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const fields = FIELDS.map((one) => (one.field_key === 'note' ? { ...one, is_required: noteAsked } : one));

  return (
    <FormFill
      fields={fields}
      sections={steps ? [{ key: 'one', field_keys: ['licence', 'photos'], title: { en: 'Papers' } }, { key: 'two', field_keys: ['note'], title: { en: 'Words' } }] : [{ key: null, field_keys: FIELDS.map((one) => one.field_key) }]}
      answers={answers}
      onAnswersChange={setAnswers}
      preferArabic={false}
      upload={upload}
      guidedAvailable={guided}
      version={guided ? way : null}
      submitLabel="Send"
      submit={submit}
    />
  );
}

const choose = (key: string, ...names: string[]) => userEvent.upload(screen.getByTestId(`field-${key}-input`), names.map(pdf));
const press = (name: string) => userEvent.click(screen.getByRole('button', { name }));

beforeEach(() => {
  calls = [];
  upload.mockClear();
  submit.mockClear();
});

it('Send waits for the files, says so, and sends by itself once they are in', async () => {
  render(<Harness />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  expect(screen.getByTestId('files-on-the-way')).toHaveTextContent('You can carry on filling in the form.');
  await press('Send');
  expect(screen.getByTestId('files-on-the-way')).toHaveTextContent('We send your answers as soon as your files are in.');
  expect(submit).not.toHaveBeenCalled();

  await calls[0]!.done();
  await waitFor(() => expect(submit).toHaveBeenCalledWith({ licence: 'ref/licence.pdf' }));
  expect(submit).toHaveBeenCalledTimes(1);
});

it('Send says at once that another answer is missing, also while files are on their way', async () => {
  render(<Harness noteAsked />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  await press('Send');
  expect(screen.getByRole('alert')).toBeInTheDocument();
  await waitFor(() => expect(screen.getByRole('textbox')).toHaveFocus());
  expect(screen.getByTestId('files-on-the-way')).not.toHaveTextContent('We send your answers');
  await calls[0]!.done();
  expect(submit).not.toHaveBeenCalled();

  await userEvent.type(screen.getByRole('textbox'), 'Ready');
  await press('Send');
  await waitFor(() => expect(submit).toHaveBeenCalledWith({ licence: 'ref/licence.pdf', note: 'Ready' }));
});

it('the same in the guided way: it opens the question', async () => {
  const { rerender } = render(<Harness guided way="guided" />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  // A tap right after a new screen came is not taken, so it is pressed until the last one is there.
  await waitFor(
    async () => {
      if (screen.queryByRole('button', { name: 'Next' }) !== null) await press('Next');
      expect(screen.getByTestId('guided-heading')).toHaveTextContent('Check your answers');
    },
    { timeout: 8000, interval: 300 }
  );
  // The question is required by now, as when another answer asks for it.
  rerender(<Harness guided way="guided" noteAsked />);
  await press('Send');
  expect(screen.getByTestId('guided-heading')).toHaveTextContent('A note');
  expect(screen.getByRole('alert')).toBeInTheDocument();
  expect(screen.getByTestId('files-on-the-way')).not.toHaveTextContent('We send your answers');
  await calls[0]!.done();
  expect(submit).not.toHaveBeenCalled();
}, 15_000);

it('a press just as the last file arrives, before the page shows it, sends with that file', async () => {
  render(<Harness />);
  await choose('licence', 'licence.pdf');
  await choose('photos', 'room.pdf');
  await waitFor(() => expect(calls).toHaveLength(2));
  await act(async () => {
    // Nothing is drawn before this block ends.
    void calls[0]!.done();
    void calls[1]!.done();
    for (let turn = 0; turn < 20; turn++) await Promise.resolve();
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));
  });
  await waitFor(() => expect(submit).toHaveBeenCalledWith({ licence: 'ref/licence.pdf', photos: ['ref/room.pdf'] }));
  expect(submit).toHaveBeenCalledTimes(1);
});

it('never sends without a file that was refused on the way: it leads to it', async () => {
  render(<Harness />);
  await choose('licence', 'licence.pdf');
  await choose('photos', 'room.pdf');
  await waitFor(() => expect(calls).toHaveLength(2));
  await press('Send');
  await calls[0]!.done();
  await calls[1]!.fail(new UploadProblem('refused', 'That file does not look like what it claims to be.'));

  expect(await screen.findByText('A file here was not added. Try again, choose another or remove it, then send.')).toBeInTheDocument();
  expect(submit).not.toHaveBeenCalled();
  // They have seen it, so the next press is theirs to decide.
  await press('Send');
  await waitFor(() => expect(submit).toHaveBeenCalledWith({ licence: 'ref/licence.pdf' }));
});

it('a file goes on while they are on another step, and shows there when they come back', async () => {
  render(<Harness steps />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  await press('Continue');
  expect(screen.getByTestId('step-heading')).toHaveTextContent('Words');
  await calls[0]!.done();
  await press('Back');
  expect(screen.getByTestId('field-licence-attached')).toHaveTextContent('licence.pdf');
});

it('the same when they switch to the guided way', async () => {
  render(<Harness guided />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  await userEvent.click(screen.getByTestId('version-switch'));
  expect(screen.getByTestId('guided-fill')).toBeInTheDocument();
  expect(screen.getByTestId('field-licence-sending')).toHaveTextContent('licence.pdf');
  await calls[0]!.done();
  expect(screen.getByTestId('field-licence-attached')).toHaveTextContent('licence.pdf');
});

it('a required question with no file takes them to its button', async () => {
  render(<Harness />);
  await press('Send');
  expect(screen.getByRole('alert')).toHaveTextContent('Add at least one file here, then try again.');
  await waitFor(() => expect(screen.getByRole('button', { name: 'Choose a file' })).toHaveFocus());
  expect(submit).not.toHaveBeenCalled();
});

it('asks when the same file is added under another question, and keeps it either way', async () => {
  render(<Harness />);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  await calls[0]!.done();
  await choose('photos', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(2));
  await calls[1]!.done('ref/second');
  expect(screen.getByText('This is the same file as under “Trade licence”. Is that what you want?')).toBeInTheDocument();
  await press('Yes, use it in both licence.pdf');
  expect(screen.queryByText(/This is the same file as under/)).not.toBeInTheDocument();
  await press('Send');
  await waitFor(() => expect(submit).toHaveBeenCalledWith({ licence: 'ref/licence.pdf', photos: ['ref/second'] }));
});

it('leaving while files are on their way asks first', async () => {
  render(<Harness />);
  const leave = () => {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  };
  expect(leave()).toBe(false);
  await choose('licence', 'licence.pdf');
  await waitFor(() => expect(calls).toHaveLength(1));
  expect(leave()).toBe(true);
  await calls[0]!.done();
  expect(leave()).toBe(false);
  // No name or reference stays on a computer others may use.
  expect(JSON.stringify({ ...localStorage, ...sessionStorage })).not.toContain('licence');
});
