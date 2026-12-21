/**
 * The guided way to fill a form (WHIT-1688, beta): one question per screen, big
 * choices, Back and Next, and a switch back to the normal form that keeps every
 * answer. Example Bakery's supplier form, invented answers.
 */

import React, { useState } from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer } from '@/components/forms/form-fields';
import { FormFill, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import { MOVE_ON_AFTER_MS, optionIcon, questionIcon } from '@/components/forms/guided-fill';
import type { RefusalBody } from '@/components/forms/form-refusals';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

function field(key: string, overrides: Partial<FillableField> = {}): FillableField {
  return {
    field_key: key,
    field_type: 'text',
    label: { en: key.replace('_', ' ') },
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
  field('supplier', { is_required: true, position: 1, label: { en: 'Supplier' } }),
  field('organic', {
    field_type: 'select',
    position: 2,
    label: { en: 'Organic flour' },
    is_required: true,
    options: [
      { value: 'yes', label: { en: 'Yes' } },
      { value: 'no', label: { en: 'No' } },
      { value: 'N/A', label: { en: 'N/A' } },
    ],
  }),
  field('crates', { field_type: 'number', position: 3, label: { en: 'Crates' } }),
];

const SECTIONS: FormSectionSpec[] = [
  { key: 'about', field_keys: ['supplier', 'organic'], title: { en: 'About' } },
  { key: 'goods', field_keys: ['crates'], title: { en: 'Goods' } },
];

function Harness({
  submit,
  guidedAvailable = true,
}: {
  submit: (answers: Record<string, Answer>) => Promise<RefusalBody | null>;
  guidedAvailable?: boolean;
}) {
  const [answers, setAnswers] = useState<Record<string, Answer>>({});

  return (
    <FormFill
      fields={FIELDS}
      sections={SECTIONS}
      answers={answers}
      onAnswersChange={setAnswers}
      preferArabic={false}
      submitLabel="Send request"
      submit={submit}
      guidedAvailable={guidedAvailable}
    />
  );
}

const button = (name: string | RegExp) => screen.getByRole('button', { name });

describe('the guided way', () => {
  beforeEach(() => window.localStorage.clear());

  it('is not offered unless the workspace turned it on', () => {
    render(<Harness submit={jest.fn()} guidedAvailable={false} />);

    expect(screen.queryByRole('button', { name: /guided way/ })).toBeNull();
  });

  it('asks one question at a time, with a progress bar, and blocks Next on a required one', async () => {
    render(<Harness submit={jest.fn()} />);

    await userEvent.click(button('Try the guided way (beta)'));

    expect(screen.getByTestId('guided-heading').textContent).toContain('Supplier');
    expect(screen.getByText('Question 1 of 3')).toBeTruthy();
    expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('1');
    expect(screen.queryByLabelText(/Crates/)).toBeNull();

    await userEvent.click(button('Next'));
    expect(screen.getByRole('alert').textContent).toBe('Supplier is required.');

    await userEvent.type(screen.getByRole('textbox'), 'Example Mill');
    await userEvent.click(button('Next'));
    expect(screen.getByTestId('guided-heading').textContent).toContain('Organic flour');
  });

  it('answers a choice with one tap on a big card, and keeps answers when switching back', async () => {
    render(<Harness submit={jest.fn()} />);

    await userEvent.click(button('Try the guided way (beta)'));
    await userEvent.type(screen.getByRole('textbox'), 'Example Mill');
    await userEvent.click(button('Next'));

    const choices = screen.getByRole('radiogroup', { name: /Organic flour/ });
    await userEvent.click(within(choices).getByRole('radio', { name: /No/ }));
    expect(within(choices).getByRole('radio', { name: /No/ }).getAttribute('aria-checked')).toBe('true');

    await userEvent.click(button('Switch to the normal form'));

    // The normal form opens on the step holding that question, with both answers.
    expect((screen.getByLabelText(/Supplier/) as HTMLInputElement).value).toBe('Example Mill');
    expect(screen.getByRole('radio', { name: 'No' }).getAttribute('aria-checked')).toBe('true');
  });

  it('ends on a check-and-send screen and sends the same answers', async () => {
    const submit = jest.fn().mockResolvedValue(null);
    render(<Harness submit={submit} />);

    await userEvent.click(button('Try the guided way (beta)'));
    await userEvent.type(screen.getByRole('textbox'), 'Example Mill');
    await userEvent.click(button('Next'));
    await userEvent.click(screen.getByRole('radio', { name: /Yes/ }));
    // A tapped choice moves on by itself, and that moves focus to the new heading on the next frame. On a busy runner
    // that frame can land while typing, sending the keys to the heading.
    await waitFor(() => {
      expect(screen.getByTestId('guided-heading').textContent).toContain('Crates');
      expect(document.activeElement).toBe(screen.getByTestId('guided-heading'));
    });
    await userEvent.type(screen.getByRole('spinbutton'), '12');
    await userEvent.click(button('Next'));

    expect(screen.getByTestId('guided-heading').textContent).toBe('Check your answers');
    await userEvent.click(button('Send request'));

    await waitFor(() => expect(submit).toHaveBeenCalledWith({ supplier: 'Example Mill', organic: 'yes', crates: '12' }));
  });

  it('remembers the choice in this browser for the next form', async () => {
    const { unmount } = render(<Harness submit={jest.fn()} />);
    await userEvent.click(button('Try the guided way (beta)'));
    unmount();

    render(<Harness submit={jest.fn()} />);
    expect(screen.getByTestId('guided-fill')).toBeTruthy();
  });

  it('does not move on from a choice picked with the keyboard, which may only be passing by', async () => {
    render(<Harness submit={jest.fn()} />);
    await userEvent.click(button('Try the guided way (beta)'));
    await userEvent.type(screen.getByRole('textbox'), 'Example Mill');
    await userEvent.click(button('Next'));

    screen.getByRole('radio', { name: /Yes/ }).focus();
    await userEvent.keyboard(' ');
    await new Promise((resolve) => setTimeout(resolve, MOVE_ON_AFTER_MS + 100));
    expect(screen.getByTestId('guided-heading').textContent).toContain('Organic flour');
  });

  it('picks icons from the kind of question and what a choice means', () => {
    expect(questionIcon(field('when', { field_type: 'date' }))).toBe('calendar');
    expect(questionIcon(field('paper', { field_type: 'file' }))).toBe('attach');
    expect(optionIcon({ value: 'yes' })).toBe('check');
    expect(optionIcon({ value: 'No' })).toBe('close');
    expect(optionIcon({ value: 'n_a' })).toBe('minus');
    expect(optionIcon({ value: 'Northwind' })).toBeNull();
    // The author's own choice wins, and an unknown name is ignored.
    expect(optionIcon({ value: 'yes', icon: 'star' })).toBe('star');
    expect(optionIcon({ value: 'Orbit', icon: 'rocket' })).toBeNull();
  });
});
