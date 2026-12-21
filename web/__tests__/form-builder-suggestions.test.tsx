/**
 * Setting up suggested answers in the form builder (WHIT-1710). The questions are an
 * invented event request for Northwind.
 */

import React, { useState } from 'react';
import { render, screen } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { fieldBody } from '../../packages/features/src/forms/api';
import { relabel, removeField } from '../../packages/features/src/forms/builder-model';
import { hiddenBySuggestions } from '../../packages/features/src/forms/suggestions-model';
import { SuggestionsPanel } from '../../packages/features/src/forms/suggestions-panel';
import type { FieldDraft, FieldSuggestions } from '../../packages/features/src/forms/types';

function draft(key: string, type: string, extra: Partial<FieldDraft> = {}): FieldDraft {
  return {
    id: 1, field_key: key, field_type: type as FieldDraft['field_type'], label: { en: key }, help_text_i18n: {}, is_required: true, options: [],
    validation: {}, prefill_source: null, section_key: null, visible_when: null, audience: 'applicant', ...extra,
  };
}
const options = [{ value: 'yes', label: { en: 'Yes' } }, { value: 'no', label: { en: 'No' } }];
const body = (field: FieldDraft) => fieldBody(field).suggestions;

describe('what is sent', () => {
  it('says nothing about suggestions to a server that never mentioned them', () => {
    expect(fieldBody(draft('a', 'text'))).not.toHaveProperty('suggestions');
    expect(body(draft('a', 'text', { suggestions: null }))).toBeNull();
  });

  it('holds back what is not finished', () => {
    const suggestions: FieldSuggestions = { suggest: [{ value: '' }, { value: ' Hall 2 ' }, { answer: '' }], quick: [{ text: { en: ' ' } }, { text: { en: 'None', ar: '' }, label: { en: '' } }] };
    expect(body(draft('a', 'text', { suggestions }))).toEqual({ suggest: [{ value: 'Hall 2' }], quick: [{ text: { en: 'None' } }] });
    expect(body(draft('a', 'select', { options, suggestions: { suggest: [{ value: 'maybe' }, { value: 'no' }] } }))).toEqual({ suggest: [{ value: 'no' }] });
    expect(body(draft('a', 'number', { suggestions: { suggest: [{ value: '18' }] } }))).toEqual({ suggest: [{ value: 18 }] });
    expect(body(draft('a', 'date', { suggestions: { suggest: [{ date: { from: 'today', days: 30, years: undefined, months: 0 } }] } }))).toEqual({ suggest: [{ date: { from: 'today', days: 30 } }] });
  });

  it('sends nothing for a signature or a question the person must answer themselves', () => {
    const suggest = [{ value: 'x' }];
    expect(body(draft('a', 'signature', { suggestions: { suggest } }))).toBeNull();
    expect(body(draft('a', 'checkbox', { suggestions: { suggest } }))).toBeNull();
    expect(body(draft('a', 'text', { suggestions: { suggest, own_answer: true } }))).toEqual({ own_answer: true });
  });
});

describe('questions a suggestion reads', () => {
  const fields = [
    draft('question', 'date', { id: undefined, label: {} }),
    draft('ends', 'date', { suggestions: { suggest: [{ when: [{ field: 'question', answered: true }], date: { from: 'question', years: 1 } }, { value: '2027-01-01' }], quick: [{ date: { from: 'question', months: 6 } }] } }),
  ];

  it('are followed when a new one is worded', () => {
    expect(relabel(fields, 0, { en: 'Start date' })[1].suggestions).toEqual({
      suggest: [{ when: [{ field: 'start_date', answered: true }], date: { from: 'start_date', years: 1 } }, { value: '2027-01-01' }],
      quick: [{ date: { from: 'start_date', months: 6 } }],
    });
  });

  it('take their suggestions with them when removed', () => {
    expect(removeField(fields, 0)[0].suggestions).toEqual({ suggest: [{ value: '2027-01-01' }], quick: [] });
  });
});

const permit = (suggestions: FieldSuggestions) => [
  draft('Permit', 'select', { options, suggestions }),
  draft('Number', 'text', { visible_when: { field: 'Permit', equals: 'yes' } }),
  draft('Scan', 'file', { visible_when: { field: 'Number', answered: true } }),
  draft('Remark', 'text', { is_required: false, visible_when: { field: 'Permit', equals: 'yes' } }),
];

it('knows which required questions a suggestion would leave unasked', () => {
  const hides = (suggestions: FieldSuggestions) => hiddenBySuggestions(permit(suggestions), permit(suggestions)[0]).map((one) => one.field_key);
  expect(hides({ suggest: [{ value: 'no' }] })).toEqual(['Number', 'Scan']);
  expect(hides({ suggest: [{ value: 'yes' }] })).toEqual([]);
  expect(hides({ suggest: [{ last_submission: true }] })).toEqual(['Number', 'Scan']);
});

function Panel({ fields, index = 0, onChange }: { fields: FieldDraft[]; index?: number; onChange?: jest.Mock }) {
  const [field, setField] = useState(fields[index]);

  return (
    <SuggestionsPanel
      field={field}
      fields={fields.map((one, i) => (i === index ? field : one))}
      readOnly={false}
      onChange={(suggestions) => {
        onChange?.(fieldBody({ ...field, suggestions }).suggestions);
        setField({ ...field, suggestions });
      }}
    />
  );
}

describe('the panel', () => {
  it('suggests a date counted from another question', async () => {
    const onChange = jest.fn();
    render(<Panel fields={[draft('Starts', 'date'), draft('Ends', 'date', { suggestions: null })]} index={1} onChange={onChange} />);
    await userEvent.click(screen.getByRole('button', { name: 'Suggest an answer' }));
    await userEvent.type(screen.getByLabelText('Years after'), '1');
    expect(onChange).toHaveBeenLastCalledWith({ suggest: [{ date: { from: 'today', years: 1 } }] });
  });

  it('warns when a suggestion would leave required questions unasked', () => {
    render(<Panel fields={permit({ suggest: [{ value: 'no' }] })} />);
    expect(screen.getByTestId('suggestion-hides')).toHaveTextContent('Number, Scan');
  });

  it('writes a quick answer, and drops everything once the person must answer it themselves', async () => {
    const onChange = jest.fn();
    render(<Panel fields={[draft('Notes', 'textarea', { suggestions: null })]} onChange={onChange} />);
    await userEvent.click(screen.getByRole('button', { name: 'Add a quick answer' }));
    await userEvent.type(screen.getAllByRole('textbox')[0], 'None');
    expect(onChange).toHaveBeenLastCalledWith({ quick: [{ text: { en: 'None' } }] });
    await userEvent.click(screen.getByRole('switch', { name: 'The person must answer this themselves' }));
    expect(onChange).toHaveBeenLastCalledWith({ own_answer: true });
    expect(screen.queryByRole('button', { name: 'Suggest an answer' })).not.toBeInTheDocument();
  });

  it('says why a declaration takes none', () => {
    render(<Panel fields={[draft('Agree', 'checkbox', { suggestions: null })]} />);
    expect(screen.getByText(/never suggested an answer/)).toBeInTheDocument();
  });
});
