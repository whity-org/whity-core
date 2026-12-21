/**
 * Suggested answers in the guided way (WHIT-1710): the date sums, what follows what,
 * and how it feels to fill in. The form is an event request for Northwind, invented.
 */

import React, { useState } from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { FormFill, type FillableField } from '@/components/forms/form-fill';
import {
  countSuggestions, dateAfter, hasBlankLeft, localToday, settle, touched, type SuggestedMarks, type Suggestions
} from '@/components/forms/suggestions';
import type { Answer } from '@/components/forms/form-fields';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

let position = 0;
function field(key: string, type: string, extra: Partial<FillableField> = {}): FillableField {
  return {
    id: ++position, field_key: key, field_type: type, label: { en: key }, is_required: true, options: [], validation: {},
    help_text_i18n: null, position, visible_when: null, section_key: null, multi_valued: type === 'multiselect', prefill: null, ...extra,
  } as unknown as FillableField;
}
const YES_NO = [{ value: 'yes', label: { en: 'Yes' } }, { value: 'no', label: { en: 'No' } }];

describe('dates', () => {
  it.each([
    ['2026-12-21', { days: 30 }, '2027-01-20'],
    ['2027-01-20', { years: 1 }, '2028-01-20'],
    ['2027-01-31', { months: 1 }, '2027-02-28'],
    ['2028-01-31', { months: 1 }, '2028-02-29'],
    ['2028-02-29', { years: 1 }, '2029-02-28'],
    ['2028-02-29', { years: 4 }, '2032-02-29'],
    ['2026-08-31', { months: 6 }, '2027-02-28'],
    ['2026-12-31', { months: 2 }, '2027-02-28'],
    ['2026-03-31', { months: -1 }, '2026-02-28'],
    ['2026-01-15', { months: -1 }, '2025-12-15'],
    ['2027-01-31', { months: 1, days: 1 }, '2027-03-01'],
    ['2026-03-28', { days: 1 }, '2026-03-29'],
  ])('%s and %o is %s', (from, offset, expected) => {
    expect(dateAfter(from, offset)).toBe(expected);
  });

  it('has nothing to count from without a whole date', () => {
    expect(dateAfter('', { years: 1 })).toBeNull();
    expect(dateAfter('2027-01', { years: 1 })).toBeNull();
    expect(dateAfter(undefined, { years: 1 })).toBeNull();
    expect(dateAfter('9999-06-01', { years: 1 })).toBeNull();
  });

  it('takes today from the clock where the person is', () => {
    expect(localToday(new Date(2026, 11, 31, 23, 59))).toBe('2026-12-31');
    expect(localToday(new Date(2027, 0, 1, 0, 1))).toBe('2027-01-01');
  });
});

const fields: FillableField[] = [
  field('starts', 'date'),
  field('ends', 'date'),
  field('contact', 'text'),
  field('permit', 'select', { options: YES_NO }),
  field('permit_number', 'text', { visible_when: { field: 'permit', equals: 'yes' } }),
  field('checked', 'select', { options: [...YES_NO, { value: 'n_a', label: { en: 'Not applicable' } }] }),
  field('guests', 'number'),
  field('about', 'textarea'),
];
const suggestions: Suggestions = {
  starts: { rules: [{ date: { from: 'today', days: 30 } }], quick: [] },
  ends: { rules: [{ date: { from: 'starts', years: 1 } }], quick: [{ date: { from: 'starts', months: 6 } }, { date: { from: 'starts', years: 2 } }] },
  contact: { rules: [{ value: 'Nadia' }], quick: [] },
  permit: { rules: [{ value: 'no' }], quick: [] },
  permit_number: { rules: [{ value: 'P-1' }], quick: [] },
  checked: { rules: [{ when: [{ field: 'permit', equals: 'no' }], value: 'n_a' }], quick: [] },
  guests: { rules: [{ when: [{ field: 'permit', notEquals: 'no' }], value: 18 }], quick: [] },
  about: { rules: [], quick: [{ label: { en: 'None' }, text: { en: 'Nothing to add.' } }, { label: { en: 'Guests' }, text: { en: 'We expect ___ guests from ___.' } }] },
};
const today = '2026-12-21';

/** Edits one answer as the form does. */
function edit(was: ReturnType<typeof settle>, key: string, value: Answer, starting = true) {
  return settle(fields, suggestions, { ...was.answers, [key]: value }, touched(suggestions, was, key, value), { today, starting });
}

describe('settling suggestions', () => {
  const start = settle(fields, suggestions, {}, {}, { today, starting: true });

  it('fills in what it can, following the chain', () => {
    expect(start.answers).toEqual({ starts: '2027-01-20', ends: '2028-01-20', contact: 'Nadia', permit: 'no', checked: 'n_a' });
    expect(new Set(Object.values(start.marks))).toEqual(new Set(['filled']));
  });

  it('follows an answer until the person edits it, then leaves it alone', () => {
    const later = edit(start, 'starts', '2027-02-01');
    expect(later.answers.ends).toBe('2028-02-01');
    expect(later.marks).toMatchObject({ starts: 'changed', ends: 'filled' });
    const own = edit(later, 'ends', '2027-08-15');
    const again = edit(own, 'starts', '2027-03-01');
    expect(again.answers.ends).toBe('2027-08-15');
    expect(again.marks.ends).toBe('changed');
  });

  it('works out again what depended on an answer that changed', () => {
    const yes = edit(start, 'permit', 'yes');
    expect(yes.answers).toMatchObject({ permit_number: 'P-1', guests: '18' });
    expect(yes.answers.checked).toBeUndefined();
    expect(yes.marks.checked).toBeUndefined();
    const no = edit(yes, 'permit', 'no');
    expect(no.answers.checked).toBe('n_a');
    expect(no.answers.guests).toBeUndefined();
  });

  it('never fills again what somebody cleared, and never replaces what they typed', () => {
    const cleared = edit(start, 'contact', '');
    expect(cleared.answers.contact).toBe('');
    expect(edit(cleared, 'permit', 'yes').answers.contact).toBe('');
    const typed = settle(fields, suggestions, { contact: 'Omar' }, {}, { today, starting: true });
    expect(typed.answers.contact).toBe('Omar');
    expect(typed.marks.contact).toBeUndefined();
  });

  it('stops following a suggestion the person chose themselves', () => {
    const kept = edit(start, 'ends', '2028-01-20');
    expect(kept.marks.ends).toBe('kept');
    expect(edit(kept, 'starts', '2027-05-01').answers.ends).toBe('2028-01-20');
  });

  it('starts nothing in the normal form, but keeps what came from the guided way up to date', () => {
    expect(settle(fields, suggestions, {}, {}, { today, starting: false })).toEqual({ answers: {}, marks: {} });
    const switched = settle(fields, suggestions, start.answers, { ends: 'filled' }, { today, starting: false });
    expect(edit(switched, 'starts', '2027-06-30', false).answers.ends).toBe('2028-06-30');
  });

  it('changes nothing at all for a form with no suggestions', () => {
    const answers = { contact: 'Omar' };
    const marks = {};
    const same = settle(fields, undefined, answers, marks, { today, starting: true });
    expect(same.answers).toBe(answers);
    expect(same.marks).toBe(marks);
  });

  it('counts what was kept and changed among the questions asked', () => {
    const done = edit(edit(start, 'contact', 'Omar'), 'ends', '2028-01-20');
    expect(countSuggestions(fields, done.marks)).toEqual({ kept: 4, changed: 1 });
    expect(countSuggestions(fields, {})).toBeUndefined();
  });

  it('knows a starter text nobody finished', () => {
    expect(hasBlankLeft(suggestions.about.quick, 'We expect 40 guests from ___.')).toBe(true);
    expect(hasBlankLeft(suggestions.about.quick, 'We expect 40 guests.')).toBe(false);
    expect(hasBlankLeft([], 'a ___ b')).toBe(false);
  });
});

function Harness({ submit, onChange, set = suggestions, asked = fields }: {
  submit?: jest.Mock; onChange?: jest.Mock; set?: Suggestions; asked?: FillableField[];
}) {
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const [marks, setMarks] = useState<SuggestedMarks>({});

  return (
    <FormFill
      fields={asked} sections={[]} answers={answers} suggestions={set} suggestedMarks={marks}
      onAnswersChange={(next, nextMarks, byPerson) => {
        onChange?.(next, nextMarks, byPerson);
        setAnswers(next);
        setMarks(nextMarks);
      }}
      preferArabic={false} references={{}} upload={jest.fn()} submitLabel="Send request"
      submit={submit ?? jest.fn().mockResolvedValue(null)} guidedAvailable
    />
  );
}
const button = (name: string | RegExp) => screen.getByRole('button', { name });

describe('filling in the guided way', () => {
  beforeEach(() => {
    window.localStorage.setItem('whity:forms:guided', '1');
    window.HTMLElement.prototype.scrollIntoView = jest.fn();
  });
  afterEach(() => window.localStorage.clear());

  const few = [field('contact', 'text'), field('about', 'textarea'), field('permit', 'select', { options: YES_NO })];

  it('marks a suggestion, agrees with it in one tap, and lists it at the end', async () => {
    const onChange = jest.fn();
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness asked={few} onChange={onChange} submit={submit} />);
    expect(await screen.findByDisplayValue('Nadia')).toBeInTheDocument();
    expect(screen.getByTestId('suggested-note')).toHaveTextContent('Suggested, change it if needed');
    // Opening it is not filling it in.
    expect(onChange).not.toHaveBeenCalled();
    await userEvent.click(button('Looks right'));

    await screen.findByTestId('quick-answers');
    // A starter text with blanks can't be left as it is.
    await userEvent.click(button('Guests'));
    const box = screen.getByRole('textbox') as HTMLTextAreaElement;
    expect(box.value).toBe('We expect ___ guests from ___.');
    await waitFor(() => expect(box.selectionStart).toBe(10));
    await userEvent.click(button('Next'));
    expect(await screen.findByRole('alert')).toHaveTextContent('still has a blank');
    // Another quick answer takes its place.
    await userEvent.click(button('None'));
    expect(box.value).toBe('Nothing to add.');
    await userEvent.click(button('Next'));
    await userEvent.click(await screen.findByRole('button', { name: 'Looks right' }));

    const left = await screen.findByTestId('suggested-left');
    expect(left).toHaveTextContent('Suggested answers to check (2)');
    expect(within(left).getByRole('button', { name: 'Change contact' })).toBeInTheDocument();
    await userEvent.click(button('Send request'));
    await waitFor(() => expect(submit).toHaveBeenCalledWith({ contact: 'Nadia', about: 'Nothing to add.', permit: 'no' }, { kept: 2, changed: 0 }));
  });

  it('clears a suggestion in one tap, and does not bring it back', async () => {
    render(<Harness asked={few} />);
    await screen.findByDisplayValue('Nadia');
    await userEvent.click(button(/^Clear/));
    expect(screen.getByRole('textbox')).toHaveValue('');
    expect(screen.queryByTestId('suggested-note')).not.toBeInTheDocument();
    expect(button('Next')).toBeInTheDocument();
  });

  it('adds a quick answer after what they already wrote', async () => {
    render(<Harness asked={[field('about', 'textarea')]} />);
    await userEvent.type(await screen.findByRole('textbox'), 'We bring our own chairs.');
    await userEvent.click(button('None'));
    expect(screen.getByRole('textbox')).toHaveValue('We bring our own chairs.\nNothing to add.');
  });

  it('offers a date a tap away, counted from the other date', async () => {
    const onChange = jest.fn();
    render(<Harness asked={[fields[0], fields[1]]} onChange={onChange} />);
    const chips = await screen.findByTestId('quick-answers').catch(async () => {
      await userEvent.click(button('Looks right'));

      return screen.findByTestId('quick-answers');
    });
    expect(within(chips).getAllByRole('button').map((one) => one.textContent)).toEqual(['6 months', '2 years']);
    await userEvent.click(within(chips).getByRole('button', { name: '6 months' }));
    const [answers, marks] = onChange.mock.lastCall;
    expect(answers.ends).toBe(dateAfter(answers.starts, { months: 6 }));
    expect(marks.ends).toBe('changed');
  });

  it('takes the answers to the normal form, still marked, without counting that as an answer', async () => {
    const onChange = jest.fn();
    render(<Harness asked={few} onChange={onChange} />);
    await screen.findByDisplayValue('Nadia');
    await userEvent.click(button(/normal form/i));
    await waitFor(() => expect(onChange).toHaveBeenCalled());
    expect(onChange.mock.calls[0]).toEqual([{ contact: 'Nadia', permit: 'no' }, { contact: 'filled', permit: 'filled' }, false]);
    expect(await screen.findByDisplayValue('Nadia')).toBeInTheDocument();
    expect(screen.getAllByTestId('suggested-note')).toHaveLength(2);
    expect(screen.queryByTestId('quick-answers')).not.toBeInTheDocument();
  });

  it('suggests nothing to somebody who only uses the normal form', async () => {
    window.localStorage.clear();
    render(<Harness asked={few} />);
    await act(async () => undefined);
    expect(screen.queryByDisplayValue('Nadia')).not.toBeInTheDocument();
    expect(screen.queryByTestId('suggested-note')).not.toBeInTheDocument();
  });
});
