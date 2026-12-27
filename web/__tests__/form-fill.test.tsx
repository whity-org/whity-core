/**
 * A long form is steps, and a question is only asked when it applies. The fixture is
 * a supplier form for Example Bakery, with invented answers.
 */

import React, { useState } from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer } from '@/components/forms/form-fields';
import { FormFill, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import type { RefusalBody } from '@/components/forms/form-refusals';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

function field(key: string, overrides: Partial<FillableField> = {}): FillableField {
  return {
    field_key: key,
    field_type: 'text',
    label: { en: key.replace('_', ' '), ar: `ع ${key}` },
    help_text: null,
    is_required: false,
    options: [],
    multi_valued: false,
    position: 0,
    visible_when: null,
    ...overrides,
  };
}

const FIELDS: FillableField[] = [
  field('supplier', { is_required: true, position: 1 }),
  field('imports', { field_type: 'checkbox', position: 2 }),
  field('customs_code', { is_required: true, position: 3, visible_when: { field: 'imports', equals: true } }),
  field('crates', { field_type: 'number', position: 4 }),
];

const SECTIONS: FormSectionSpec[] = [
  { key: 'about', field_keys: ['supplier', 'imports', 'customs_code'], title: { en: 'About', ar: 'عن المورد' } },
  { key: 'goods', field_keys: ['crates'], title: { en: 'Goods' } },
];

function Harness({
  fields = FIELDS,
  sections = SECTIONS,
  submit,
  preferArabic = false,
  given = {},
  resuming,
}: {
  fields?: FillableField[];
  sections?: FormSectionSpec[];
  submit: (answers: Record<string, Answer>) => Promise<RefusalBody | null>;
  preferArabic?: boolean;
  given?: Record<string, Answer>;
  resuming?: boolean;
}) {
  const [answers, setAnswers] = useState<Record<string, Answer>>(given);

  return (
    <FormFill
      fields={fields}
      sections={sections}
      answers={answers}
      onAnswersChange={setAnswers}
      preferArabic={preferArabic}
      submitLabel="Send request"
      submit={submit}
      resuming={resuming}
    />
  );
}

const button = (name: string) => screen.getByRole('button', { name });
const box = (name: string) => screen.getByLabelText(new RegExp(name));

describe('FormFill', () => {
  it('is one page with no Stepper when there is one section', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} sections={[{ key: null, field_keys: FIELDS.map((f) => f.field_key) }]} />);

    expect(screen.queryByRole('navigation')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Continue' })).toBeNull();

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Send request'));

    await waitFor(() => expect(submit).toHaveBeenCalledWith({ supplier: 'Example Mill' }));
  });

  it('shows one section at a time, then a Review with the wording the form chose', async () => {
    render(<Harness submit={jest.fn()} />);

    expect(box('supplier')).toBeTruthy();
    expect(screen.queryByLabelText(/crates/)).toBeNull();

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));

    expect(box('crates')).toBeTruthy();
    expect(screen.queryByLabelText(/supplier/)).toBeNull();

    await userEvent.click(button('Continue'));

    expect(screen.getByText('Example Mill')).toBeTruthy();
    expect(button('Send request')).toBeTruthy();
  });

  it('will not leave a step with a required question unanswered, and says which', async () => {
    render(<Harness submit={jest.fn()} />);

    await userEvent.click(button('Continue'));

    expect(screen.getByRole('alert').textContent).toBe('supplier is required.');
    expect(box('supplier')).toBeTruthy();
  });

  it('lets them go on past a missing answer, and still asks for it before sending', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} />);

    await userEvent.click(button('Continue'));
    await userEvent.click(button('Go on and answer later'));
    expect(box('crates')).toBeTruthy();
    expect(screen.queryByTestId('missing-summary')).toBeNull();
    // No tick on what is still needed.
    expect(screen.getAllByRole('listitem')[0]).toHaveAttribute('data-state', 'unfinished');

    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));
    expect(submit).not.toHaveBeenCalled();
    expect(box('supplier')).toBeTruthy();

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));
    await waitFor(() => expect(submit).toHaveBeenCalledWith({ supplier: 'Example Mill' }));
  });

  it('says what is still needed to somebody who comes back, and takes them there', async () => {
    render(<Harness submit={jest.fn()} resuming given={{ imports: true }} />);

    const needed = within(screen.getByTestId('still-needed'));
    expect(needed.getByText('Before you can send, 2 questions still need an answer:')).toBeTruthy();
    await userEvent.click(needed.getByRole('button', { name: 'customs code' }));

    await waitFor(() => expect(document.activeElement).toBe(box('customs code')));
    expect(screen.queryByTestId('still-needed')).toBeNull();
  });

  it('tells somebody who comes back with nothing missing that they can send', async () => {
    render(<Harness submit={jest.fn()} resuming given={{ supplier: 'Example Mill' }} />);

    expect(screen.queryByTestId('still-needed')).toBeNull();
    expect(screen.getByTestId('nothing-missing')).toBeTruthy();
    await userEvent.click(button('Go to Review'));

    expect(button('Send request')).toBeTruthy();
    expect(screen.queryByTestId('nothing-missing')).toBeNull();
  });

  it('lists what is missing on Review, before Send is pressed', async () => {
    const submit = jest.fn();
    render(<Harness submit={submit} />);
    expect(screen.queryByTestId('still-needed')).toBeNull();

    await userEvent.click(button('Continue'));
    await userEvent.click(button('Go on and answer later'));
    await userEvent.click(button('Continue'));
    const needed = within(screen.getByTestId('still-needed'));
    expect(needed.getByText('Before you can send, 1 question still needs an answer:')).toBeTruthy();

    await userEvent.click(needed.getByRole('button', { name: 'supplier' }));
    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    expect(screen.queryByTestId('still-needed')).toBeNull();
    expect(submit).not.toHaveBeenCalled();
  });

  it('names five of many and counts the rest', () => {
    const many = Array.from({ length: 7 }, (_, i) => field(`part_${i + 1}`, { is_required: true, position: i }));
    render(<Harness submit={jest.fn()} resuming fields={many} sections={[{ key: 'a', field_keys: ['part_1'] }, { key: 'b', field_keys: many.slice(1).map((f) => f.field_key) }]} />);

    const needed = within(screen.getByTestId('still-needed'));
    expect(needed.getAllByRole('button')).toHaveLength(5);
    expect(needed.getByText('And 2 more.')).toBeTruthy();
  });

  it('does not offer to go on when the form is one page', async () => {
    render(<Harness submit={jest.fn()} sections={[{ key: null, field_keys: FIELDS.map((f) => f.field_key) }]} />);

    await userEvent.click(button('Send request'));
    expect(screen.getByTestId('missing-summary')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Go on and answer later' })).toBeNull();
  });

  it('does not ask a conditional question until its answer matches, and then requires it', async () => {
    render(<Harness submit={jest.fn()} />);

    expect(screen.queryByLabelText(/customs code/)).toBeNull();

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(box('imports'));
    expect(box('customs code')).toBeTruthy();

    await userEvent.click(button('Continue'));
    expect(screen.getByRole('alert').textContent).toBe('customs code is required.');
  });

  it('does not send an answer to a question that stopped being asked', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(box('imports'));
    await userEvent.type(box('customs code'), 'X1');
    await userEvent.click(box('imports'));

    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));

    await waitFor(() => expect(submit).toHaveBeenCalledTimes(1));
    expect(submit.mock.calls[0][0]).toEqual({ supplier: 'Example Mill', imports: false });
  });

  it('leaves out a step with nothing to ask, so one left over is one page', () => {
    const fields = [
      field('supplier', { position: 1 }),
      field('customs_code', { position: 2, visible_when: { field: 'supplier', equals: 'x' } }),
    ];

    render(
      <Harness
        submit={jest.fn()}
        fields={fields}
        sections={[
          { key: 'a', field_keys: ['supplier'] },
          { key: 'b', field_keys: ['customs_code'] },
        ]}
      />
    );

    expect(screen.queryByRole('navigation')).toBeNull();
    expect(button('Send request')).toBeTruthy();
  });

  it('takes the reader back to the question the server refused', async () => {
    const submit = jest.fn().mockResolvedValue({
      error: 'supplier is not in the expected format',
      details: { reason: 'bad_format', field_key: 'supplier' },
    });
    render(<Harness submit={submit} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));

    await screen.findByRole('alert');
    expect(screen.getByRole('alert').textContent).toBe('supplier is not in the expected format.');
    expect(box('supplier')).toBeTruthy();
  });

  it('shows a refusal about no question on the page it happened', async () => {
    const submit = jest.fn().mockResolvedValue({ error: 'This form is not accepting submissions right now' });
    render(<Harness submit={submit} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));

    expect((await screen.findByRole('alert')).textContent).toBe('This form is not accepting submissions right now');
  });

  it('says so when the connection fails, and keeps the answers', async () => {
    const submit = jest.fn().mockRejectedValue(new Error('network'));
    render(<Harness submit={submit} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Send request'));

    expect((await screen.findByRole('alert')).textContent).toContain('connection');
    expect(screen.getByText('Example Mill')).toBeTruthy();
  });

  it('uses the section title in the reader language, and a plain part number without one', () => {
    render(<Harness submit={jest.fn()} preferArabic />);

    expect(screen.getAllByText('عن المورد').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Goods').length).toBeGreaterThan(0);
  });

  it('keeps the answers of a section after Back and Continue', async () => {
    render(<Harness submit={jest.fn()} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    // A number box, set directly: simulated typing into one is not reliable in jsdom.
    fireEvent.change(box('crates'), { target: { value: '12' } });
    await userEvent.click(button('Back'));

    expect((box('supplier') as HTMLInputElement).value).toBe('Example Mill');
    await userEvent.click(button('Continue'));
    expect((box('crates') as HTMLInputElement).value).toBe('12');
  });

  describe('a form with more sections than the Stepper holds', () => {
    // Ten sections and Review, like an ethics application (WHIT-943).
    const many = Array.from({ length: 10 }, (_, index) => field(`q${index}`, { is_required: index === 0, position: index }));
    const manySections: FormSectionSpec[] = many.map((one, index) => ({
      key: `s${index}`,
      field_keys: [one.field_key],
      title: { en: `Part title ${index + 1}` },
    }));

    it('says which step of how many, names the section, and does not stack every section', () => {
      render(<Harness submit={jest.fn()} fields={many} sections={manySections} />);

      expect(screen.getByText('Step 1 of 11')).toBeTruthy();
      expect(screen.getByRole('progressbar').getAttribute('aria-valuetext')).toBe('Step 1 of 11');
      expect(screen.getByRole('heading', { name: 'Part title 1' })).toBeTruthy();
      expect(screen.queryByText('Part title 2')).toBeNull();
      expect(screen.queryByRole('list')).toBeNull();
    });

    it('opens any section or question from All sections, keeping the answers, and Send still finds what is missing', async () => {
      const submit = jest.fn();
      render(<Harness submit={submit} fields={many} sections={manySections} />);

      await userEvent.click(button('All sections'));
      const finder = screen.getByTestId('form-finder');
      await userEvent.click(within(finder).getByRole('button', { name: /Part title 5/ }));
      expect(await screen.findByText('Step 5 of 11')).toBeTruthy();
      await userEvent.type(box('q4'), 'Example Mill');

      await userEvent.click(button('All sections'));
      await userEvent.type(screen.getByRole('searchbox', { name: 'Find a question' }), '9.');
      expect(within(screen.getByTestId('form-finder')).getAllByRole('listitem')).toHaveLength(1);
      expect(screen.getByText(/Not answered yet/)).toBeTruthy();
      await userEvent.keyboard('{Enter}');
      expect(await screen.findByText('Step 9 of 11')).toBeTruthy();
      await waitFor(() => expect(document.activeElement).toBe(box('q8')));

      await userEvent.click(button('All sections'));
      await userEvent.click(within(screen.getByTestId('form-finder')).getByRole('button', { name: /Review/ }));
      await userEvent.click(await screen.findByRole('button', { name: 'Send request' }));
      expect(await screen.findByText('Step 1 of 11')).toBeTruthy();
      expect(submit).not.toHaveBeenCalled();
    });
  });

  it('goes back from Review to the step that holds an answer', async () => {
    render(<Harness submit={jest.fn()} />);

    await userEvent.type(box('supplier'), 'Example Mill');
    await userEvent.click(button('Continue'));
    await userEvent.click(button('Continue'));
    await userEvent.click(screen.getAllByRole('button', { name: 'Change' })[0]);

    expect(box('supplier')).toBeTruthy();
  });
});

/** A long checklist step: Yes · No · N/A questions, one of them required (WHIT-1683, WHIT-1685). */
describe('FormFill on a long checklist step', () => {
  const choices = [
    { value: 'yes', label: { en: 'Yes' } },
    { value: 'no', label: { en: 'No' } },
    { value: 'n_a', label: { en: 'N/A' } },
  ];
  const CHECKLIST: FillableField[] = Array.from({ length: 7 }, (_, index) =>
    field(`doc_${index + 1}`, {
      field_type: 'select',
      label: { en: `Document ${index + 1}` },
      options: choices,
      position: index + 1,
      is_required: index === 1 || index === 4,
    })
  );
  const ONE_STEP: FormSectionSpec[] = [{ key: null, field_keys: CHECKLIST.map((f) => f.field_key) }];

  it('draws a short single choice as one-tap buttons, and a long one as a dropdown', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(
      <Harness
        submit={submit}
        fields={[
          CHECKLIST[0],
          field('region', {
            field_type: 'select',
            position: 9,
            options: ['North', 'South', 'East', 'West'],
          }),
        ]}
        sections={[{ key: null, field_keys: ['doc_1', 'region'] }]}
      />
    );

    const group = screen.getByRole('radiogroup', { name: 'Document 1' });
    expect(group).toBeTruthy();
    await userEvent.click(screen.getByRole('radio', { name: 'No' }));
    expect(screen.getByRole('radio', { name: 'No' }).getAttribute('aria-checked')).toBe('true');
    // Four options stay a dropdown.
    expect(screen.queryByRole('radiogroup', { name: 'region' })).toBeNull();
    expect(screen.getByRole('combobox')).toBeTruthy();

    await userEvent.click(button('Send request'));
    await waitFor(() => expect(submit).toHaveBeenCalledWith({ doc_1: 'no' }));
  });

  it('says how many questions on the step are answered', async () => {
    render(<Harness submit={jest.fn()} fields={CHECKLIST} sections={ONE_STEP} />);

    expect(screen.getByTestId('answered-count').textContent).toBe('0 of 7 answered');
    expect(screen.getByTestId('left-count').textContent).toBe('7 left');
    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Document 3' })).getByRole('radio', { name: 'Yes' }));
    expect(screen.getByTestId('answered-count').textContent).toBe('1 of 7 answered');
  });

  it('lists what blocks sending, by the button, and moves to the first one', async () => {
    const submit = jest.fn();
    render(<Harness submit={submit} fields={CHECKLIST} sections={ONE_STEP} />);

    await userEvent.click(button('Send request'));

    const summary = screen.getByTestId('missing-summary');
    expect(summary.textContent).toContain('2 questions need an answer');
    expect(within(summary).getByRole('button', { name: 'Document 2' })).toBeTruthy();
    expect(within(summary).getByRole('button', { name: 'Document 5' })).toBeTruthy();
    await waitFor(() =>
      expect(document.getElementById('question-doc_2')?.contains(document.activeElement)).toBe(true)
    );
    expect(submit).not.toHaveBeenCalled();

    await userEvent.click(within(summary).getByRole('button', { name: 'Document 5' }));
    expect(document.getElementById('question-doc_5')?.contains(document.activeElement)).toBe(true);

    // Answering shrinks the list, and it goes once nothing is missing.
    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Document 2' })).getByRole('radio', { name: 'No' }));
    expect(screen.getByTestId('missing-summary').textContent).toContain('1 question needs an answer');
    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Document 5' })).getByRole('radio', { name: 'No' }));
    expect(screen.queryByTestId('missing-summary')).toBeNull();
  });

  it('marks only the unanswered questions Not applicable, and can take it back', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} fields={CHECKLIST} sections={ONE_STEP} />);

    await userEvent.click(within(screen.getByRole('radiogroup', { name: 'Document 1' })).getByRole('radio', { name: 'Yes' }));
    await userEvent.click(button('Mark the rest as Not applicable (6)'));

    expect(screen.getByTestId('answered-count').textContent).toBe('7 of 7 answered');
    expect(
      within(screen.getByRole('radiogroup', { name: 'Document 1' })).getByRole('radio', { name: 'Yes' }).getAttribute('aria-checked')
    ).toBe('true');

    await userEvent.click(button('Undo'));
    expect(screen.getByTestId('answered-count').textContent).toBe('1 of 7 answered');

    await userEvent.click(button('Mark the rest as Not applicable (6)'));
    await userEvent.click(button('Send request'));
    await waitFor(() =>
      expect(submit).toHaveBeenCalledWith({
        doc_1: 'yes', doc_2: 'n_a', doc_3: 'n_a', doc_4: 'n_a', doc_5: 'n_a', doc_6: 'n_a', doc_7: 'n_a',
      })
    );
  });

  it('offers no Not applicable action when no option means it', () => {
    const plain = CHECKLIST.map((f) => ({ ...f, options: choices.slice(0, 2) }));
    render(<Harness submit={jest.fn()} fields={plain} sections={ONE_STEP} />);

    expect(screen.queryByRole('button', { name: /Not applicable/ })).toBeNull();
  });
});

describe('FormFill with a table of rows', () => {
  const ACTIVITY = field('activity', {
    field_type: 'repeating',
    label: { en: 'Activity' },
    position: 1,
    validation: {
      columns: [
        { key: 'what', type: 'text', label: { en: 'What' }, required: true },
        { key: 'kind', type: 'select', label: { en: 'Kind' }, required: true, options: ['Visit', 'Call', 'Meeting', 'Other'] },
      ],
    },
  });

  function TableHarness({ submit }: { submit: (answers: Record<string, Answer>) => Promise<RefusalBody | null> }) {
    const [answers, setAnswers] = useState<Record<string, Answer>>({ activity: [{ what: 'Northwind visit' }] });

    return (
      <FormFill
        fields={[ACTIVITY]}
        sections={[{ key: null, field_keys: ['activity'] }]}
        answers={answers}
        onAnswersChange={setAnswers}
        preferArabic={false}
        submitLabel="Send request"
        submit={submit}
      />
    );
  }

  it('blocks a started row with an empty required cell, says which, and lands on it', async () => {
    const submit = jest.fn();
    render(<TableHarness submit={submit} />);

    await userEvent.click(button('Send request'));

    expect(submit).not.toHaveBeenCalled();
    expect(screen.getByRole('alert').textContent).toBe('Activity, row 1: Kind is required.');
    expect(within(screen.getByTestId('missing-summary')).getByRole('button', { name: 'Activity' })).toBeTruthy();
    await waitFor(() => expect(document.activeElement?.id).toBe('field-activity-0-kind'));
  });
});
