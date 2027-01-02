/** Using a file already attached to another question (WHIT-1914). Invented answers for Example Bakery. */

import React, { useState } from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer } from '@/components/forms/form-fields';
import { FormFill, type FillableField } from '@/components/forms/form-fill';
import { filesElsewhere } from '@/components/forms/use-file-again';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

const question = (key: string, label: string, position: number, over: Partial<FillableField> = {}): FillableField => ({ field_key: key, field_type: 'file', label: { en: label }, help_text: null, is_required: false, options: [], multi_valued: false, position, visible_when: null, ...over });
const FIELDS = [question('plan', 'The plan', 1), question('appendix', 'The plan as an appendix', 2), question('photos', 'Photos', 3, { validation: { maxFiles: 3 } })];
const KNOWN = { 'ref/plan': { filename: 'plan.pdf', byte_size: 10 }, 'ref/room': { filename: 'room.png', byte_size: 20 } };

let latest: Record<string, Answer> = {};
const upload = jest.fn();
function Harness({ start }: { start: Record<string, Answer> }) {
  const [answers, setAnswers] = useState(start);

  return (
    <FormFill
      fields={FIELDS}
      sections={[{ key: null, field_keys: FIELDS.map((one) => one.field_key) }]}
      answers={answers}
      onAnswersChange={(next) => {
        latest = next;
        setAnswers(next);
      }}
      preferArabic={false}
      upload={upload}
      knownFiles={KNOWN}
      submitLabel="Send"
      submit={jest.fn()}
    />
  );
}

test('one file is one press, in a question for one file and in one for several, and nothing is uploaded', async () => {
  render(<Harness start={{ plan: 'ref/plan' }} />);

  const offers = screen.getAllByRole('button', { name: 'Use “plan.pdf” here too' });
  expect(offers).toHaveLength(2);
  await userEvent.click(offers[0]!);
  expect(latest.appendix).toBe('ref/plan');
  expect(screen.getByTestId('field-appendix-attached')).toHaveTextContent('plan.pdf');
  await userEvent.click(screen.getByRole('button', { name: 'Use “plan.pdf” here too' }));
  expect(latest.photos).toEqual(['ref/plan']);
  expect(screen.queryByRole('button', { name: /here too/ })).not.toBeInTheDocument();
  expect(upload).not.toHaveBeenCalled();
});

test('with several files the person chooses which', () => {
  render(<Harness start={{ plan: 'ref/plan', photos: ['ref/room'] }} />);

  expect(screen.getByRole('combobox', { name: 'Use a file you already attached: The plan as an appendix' })).toBeInTheDocument();
});

test('nothing is offered with nothing attached, and a file without a known name is left out', () => {
  expect(filesElsewhere(FIELDS, {}, KNOWN, 'plan')).toEqual([]);
  expect(filesElsewhere(FIELDS, { plan: 'ref/unknown', photos: ['ref/room', 'ref/room'] }, KNOWN, 'appendix')).toEqual([{ reference: 'ref/room', name: 'room.png' }]);
});

test('a file sent before belongs to its own question, so it is not offered to another', () => {
  expect(filesElsewhere(FIELDS, { plan: 'keep:5' }, { 'keep:5': { filename: 'plan.pdf', byte_size: 10 } }, 'appendix')).toEqual([]);
});

test('after "sent back", replacing the file in one question leaves the other one’s alone', async () => {
  // `true` is a file already on the submission being changed.
  render(<Harness start={{ plan: true, appendix: true }} />);

  expect(screen.getAllByText('Sent before, stays as it is')).toHaveLength(2);
  upload.mockResolvedValue({ reference: 'ref/new', filename: 'new.pdf', byte_size: 9 });
  await userEvent.click(screen.getAllByRole('button', { name: 'Replace' })[1]!);
  await userEvent.upload(screen.getByTestId('field-appendix-input'), new File(['%PDF-1.7'], 'new.pdf', { type: 'application/pdf' }));
  await waitFor(() => expect(latest).toEqual({ plan: true, appendix: 'ref/new' }));
  expect(screen.getAllByText('Sent before, stays as it is')).toHaveLength(1);
});
