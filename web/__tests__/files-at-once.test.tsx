/** Choosing the files for several questions together (WHIT-1875). Invented answers for Example Bakery. */

import React, { useState } from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import type { Answer, FileUploader } from '@/components/forms/form-fields';
import { FormFill, type FillableField } from '@/components/forms/form-fill';
import { suggestQuestions } from '@/components/forms/files-at-once';
import { UploadProblem, type SendOptions } from '@/lib/files/upload';

jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));

function question(key: string, label: string, position: number, over: Partial<FillableField> = {}): FillableField {
  return { field_key: key, field_type: 'file', label: { en: label }, help_text: null, is_required: false, options: [], multi_valued: false, position, visible_when: null, ...over };
}

const FIELDS = [question('licence', 'Trade licence', 1), question('hygiene', 'Hygiene certificate', 2), question('photos', 'Photos of the kitchen', 3, { validation: { maxFiles: 3 } })];
const file = (name: string) => new File(['%PDF-1.7'], name, { type: 'application/pdf' });
const stored = (name: string) => ({ reference: `ref/${name}`, filename: name, content_type: 'application/pdf', byte_size: 1, checksum_sha256: 'a' });

let latest: Record<string, Answer> = {};
function Harness({ fields = FIELDS, upload, start = {} }: { fields?: FillableField[]; upload?: FileUploader; start?: Record<string, Answer> }) {
  const [answers, setAnswers] = useState<Record<string, Answer>>(start);

  return (
    <FormFill
      fields={fields}
      sections={[{ key: null, field_keys: fields.map((one) => one.field_key) }]}
      answers={answers}
      onAnswersChange={(next) => {
        latest = next;
        setAnswers(next);
      }}
      preferArabic={false}
      upload={upload}
      submitLabel="Send"
      submit={jest.fn()}
    />
  );
}

beforeEach(() => {
  latest = {};
});

const choose = (...names: string[]) => fireEvent.change(screen.getByTestId('files-at-once-input'), { target: { files: names.map(file) } });
const placeOf = (name: string) => screen.getByRole('combobox', { name: `Question for ${name}` });

describe('suggestQuestions', () => {
  const ask = (key: string, label: string, room = 1) => ({ key, label, names: [label], room });

  it('goes by shared words, and leaves a tie or a stranger open', () => {
    const questions = [ask('licence', 'Trade licence'), ask('hygiene', 'Hygiene certificate'), ask('fire', 'Fire certificate')];
    expect(suggestQuestions(['trade_licence-2026.pdf', 'certificate.pdf', 'scan0001.pdf', 'FIRE certificate.pdf'], questions)).toEqual(['licence', null, null, 'fire']);
  });

  it('tells numbered questions apart, and never gives one question two files', () => {
    const questions = [ask('a', 'Appendix 1'), ask('b', 'Appendix 2')];
    expect(suggestQuestions(['appendix 2.pdf', 'appendix-1.pdf', 'appendix 2 copy.pdf'], questions)).toEqual(['b', 'a', null]);
  });

  it('does not go by words that say nothing', () => {
    const questions = [ask('a', 'Certificate signed by the inspector'), ask('b', 'نسخة من عقد الإيجار')];
    expect(suggestQuestions(['scan from the phone.pdf', 'نسخة.pdf'], questions)).toEqual([null, null]);
  });

  it('reads Arabic names', () => {
    expect(suggestQuestions(['رخصة المهن.pdf'], [ask('a', 'صورة رخصة المهن'), ask('b', 'عقد الإيجار')])).toEqual(['a']);
  });
});

describe('Attach several files together', () => {
  it('attaches each file to its question, and nothing before they say so', async () => {
    const upload = jest.fn(async (one: File) => stored(one.name));
    render(<Harness upload={upload} />);
    choose('trade licence.pdf', 'kitchen photos 1.pdf', 'kitchen photos 2.pdf', 'scan.pdf');

    expect(placeOf('trade licence.pdf')).toHaveTextContent('Trade licence');
    expect(placeOf('scan.pdf')).toHaveTextContent('Choose a question');
    expect(screen.getByText('Without a question yet: 1. These are not sent.')).toBeInTheDocument();
    expect(upload).not.toHaveBeenCalled();
    expect(latest).toEqual({});

    await userEvent.click(screen.getByRole('button', { name: 'Attach to these questions (3)' }));
    await screen.findByText('Files added: 3. You can see each one under its question.');
    await waitFor(() => expect(latest).toEqual({ licence: 'ref/trade licence.pdf', photos: ['ref/kitchen photos 1.pdf', 'ref/kitchen photos 2.pdf'] }));
    expect(placeOf('scan.pdf')).toBeInTheDocument();
    expect(upload).toHaveBeenCalledTimes(3);
  });

  it('keeps a file that failed, says why, and attaches the others', async () => {
    const upload = jest.fn(async (one: File) => {
      if (one.name.startsWith('trade')) throw new Error('That file is too large.');
      return stored(one.name);
    });
    render(<Harness upload={upload} />);
    choose('trade licence.pdf', 'hygiene certificate.pdf');
    await userEvent.click(screen.getByRole('button', { name: 'Attach to these questions (2)' }));

    expect(await screen.findByText('That file is too large.')).toBeInTheDocument();
    await waitFor(() => expect(latest).toEqual({ hygiene: 'ref/hygiene certificate.pdf' }));
    expect(screen.getByTestId('field-licence-refused')).toHaveTextContent('trade licence.pdf');
  });

  it('a file chosen under the question itself takes the place of the one on its way there', async () => {
    const stopped = jest.fn();
    const upload = jest.fn((one: File, options?: SendOptions) =>
      one.name === 'mine.pdf'
        ? Promise.resolve(stored(one.name))
        : new Promise<ReturnType<typeof stored>>((_, reject) => options?.signal?.addEventListener('abort', () => (stopped(), reject(new UploadProblem('cancelled')))))
    );
    render(<Harness upload={upload} />);
    choose('trade licence.pdf');
    await userEvent.click(screen.getByRole('button', { name: 'Attach to these questions (1)' }));
    await screen.findByRole('progressbar', { name: 'trade licence.pdf' });
    await userEvent.upload(screen.getByTestId('field-licence-input'), file('mine.pdf'));
    await waitFor(() => expect(latest).toEqual({ licence: 'ref/mine.pdf' }));

    expect(stopped).toHaveBeenCalled();
    expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
  });

  it('is offered only where two questions or more still wait for a file', () => {
    const { unmount } = render(<Harness upload={jest.fn()} start={{ licence: 'ref/a', hygiene: 'ref/b' }} />);
    expect(screen.queryByTestId('files-at-once')).not.toBeInTheDocument();
    unmount();
    render(<Harness fields={FIELDS.slice(0, 1)} upload={jest.fn()} />);
    expect(screen.queryByTestId('files-at-once')).not.toBeInTheDocument();
  });
});
