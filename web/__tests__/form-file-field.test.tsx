/**
 * The one control for adding files (WHIT-2078), on a question of a form.
 *
 * The answer it holds is the server's REFERENCE, never the file or its name. The
 * uploader is injected, as the pages inject it: each surface posts to its own address.
 */

import React, { useState } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { FormField, type Answer, type FormFieldSpec, type UploadedFileRef } from '@/components/forms/form-fields';
import { TRY_AGAIN_MS } from '@/lib/files/file-queue';
import { UploadProblem, type SendOptions } from '@/lib/files/upload';

const spec = (over: Partial<FormFieldSpec> = {}): FormFieldSpec => ({
  field_key: 'paper', field_type: 'file', label: { en: 'Published paper' }, help_text: null, is_required: true, options: [], multi_valued: false, position: 0, ...over,
});
const several = (maxFiles: number) => spec({ validation: { maxFiles } });
const pdf = (name = 'paper.pdf', words = '%PDF-1.7 a page') => new File([words], name, { type: 'application/pdf' });
const stored = (file: File): UploadedFileRef => ({ reference: `ref/${file.name}`, filename: file.name, content_type: file.type, byte_size: file.size, checksum_sha256: 'a' });

let latest: Answer | undefined;
type Upload = jest.Mock<Promise<UploadedFileRef>, [File, SendOptions?]>;

function Harness({ field, upload, start }: { field: FormFieldSpec; upload?: Upload; start?: Answer }) {
  const [value, setValue] = useState<Answer | undefined>(start);

  return (
    <FormField
      field={field}
      value={value}
      preferArabic={false}
      upload={upload}
      onChange={(next) => {
        latest = next;
        setValue(next);
      }}
    />
  );
}

const show = (field: FormFieldSpec, upload?: Upload, start?: Answer) => render(<Harness field={field} upload={upload} start={start} />);
const box = () => screen.getByTestId('field-paper-input') as HTMLInputElement;
/** As a picker hands files over, also ones it would not have offered. */
const choose = (...files: File[]) => fireEvent.change(box(), { target: { files } });
const rows = (state: string) => screen.queryAllByTestId(`field-paper-${state}`);
const takes = (): Upload => jest.fn(async (file: File) => stored(file));

/** An uploader that waits, and says how each file ends. */
function held() {
  const calls: Array<{ file: File; options?: SendOptions; done: () => Promise<void>; fail: (why: UploadProblem) => Promise<void> }> = [];
  const upload: Upload = jest.fn(
    (file, options) =>
      new Promise((resolve, reject) => {
        calls.push({ file, options, done: () => act(async () => resolve(stored(file))), fail: (why) => act(async () => reject(why)) });
        options?.signal?.addEventListener('abort', () => reject(new UploadProblem('cancelled')));
      })
  );

  return { upload, calls };
}

let online = true;
beforeEach(() => {
  latest = undefined;
  online = true;
  jest.spyOn(navigator, 'onLine', 'get').mockImplementation(() => online);
});
afterEach(() => {
  jest.restoreAllMocks();
  jest.useRealTimers();
});

it('says what fits before anything is chosen, and answers with the reference', async () => {
  const upload = takes();
  show(spec(), upload);
  expect(screen.getByRole('group', { name: 'Published paper' })).toHaveTextContent('Required');
  expect(screen.getByRole('button', { name: 'Choose a file' })).toHaveAccessibleDescription(/^PDF, Word, PNG or JPG One file, up to 10\sMB$/);

  const file = pdf();
  choose(file);
  await waitFor(() => expect(latest).toBe('ref/paper.pdf'));
  expect(upload.mock.calls[0]![0]).toBe(file);
  expect(rows('attached')[0]).toHaveTextContent(/paper\.pdf.*PDF.*1 KB.*Attached/);
  expect(screen.getByRole('button', { name: 'Open paper.pdf' })).toBeInTheDocument();
});

it('sends two at a time, says how far each is, and the third waits its turn', async () => {
  const { upload, calls } = held();
  show(several(10), upload);
  choose(pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf'));
  await waitFor(() => expect(calls).toHaveLength(2));
  await waitFor(() => expect(rows('queued')).toHaveLength(1));
  expect(rows('queued')[0]).toHaveTextContent(/c\.pdf.*Next in line/);
  act(() => calls[0]!.options?.onProgress?.(0.64));
  expect(screen.getByRole('progressbar', { name: 'a.pdf' })).toHaveAttribute('aria-valuenow', '64');
  expect(rows('sending')[0]).toHaveTextContent('Adding, 64%');
  expect(screen.getByTestId('field-paper-count')).toHaveTextContent('3 of 10 · Required');

  await calls[0]!.done();
  await waitFor(() => expect(calls).toHaveLength(3));
  expect(calls[2]!.file.name).toBe('c.pdf');
  expect(latest).toEqual(['ref/a.pdf']);
});

it('Cancel stops a file and frees its place', async () => {
  const { upload, calls } = held();
  show(several(2), upload);
  choose(pdf('a.pdf'), pdf('b.pdf'));
  await waitFor(() => expect(calls).toHaveLength(2));
  await userEvent.click(screen.getByRole('button', { name: 'Cancel a.pdf' }));
  expect(calls[0]!.options?.signal?.aborted).toBe(true);
  expect(screen.queryByText('a.pdf')).not.toBeInTheDocument();
  await calls[1]!.done();
  expect(latest).toEqual(['ref/b.pdf']);
  expect(screen.getByText('You can add 1 more file')).toBeInTheDocument();
});

it('Remove has Undo, which puts the file back where it was', async () => {
  show(several(3), takes());
  choose(pdf('a.pdf'), pdf('b.pdf'));
  await waitFor(() => expect(latest).toEqual(['ref/a.pdf', 'ref/b.pdf']));
  await userEvent.click(screen.getByRole('button', { name: 'Remove a.pdf' }));
  expect(latest).toEqual(['ref/b.pdf']);
  await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
  expect(latest).toEqual(['ref/a.pdf', 'ref/b.pdf']);
  expect(screen.queryByRole('button', { name: 'Undo' })).not.toBeInTheDocument();
});

it('Replace keeps the file that is there until the new one has arrived, also when it is refused', async () => {
  const { upload, calls } = held();
  show(spec(), upload, 'ref/old.pdf');
  await userEvent.click(screen.getByRole('button', { name: /^Replace/ }));
  choose(pdf('new.pdf'));
  await waitFor(() => expect(calls).toHaveLength(1));
  expect(latest).toBeUndefined();
  await calls[0]!.fail(new UploadProblem('refused', 'That kind of file cannot be attached.'));
  expect(rows('refused')[0]).toHaveTextContent('new.pdfNot addedThat kind of file cannot be attached.');
  expect(rows('attached')).toHaveLength(1);
  expect(latest).toBeUndefined();

  await userEvent.click(screen.getByRole('button', { name: 'Choose another new.pdf' }));
  choose(pdf('better.pdf'));
  await waitFor(() => expect(calls).toHaveLength(2));
  await calls[1]!.done();
  expect(latest).toBe('ref/better.pdf');
  expect(rows('refused')).toHaveLength(0);
});

it('takes what fits and names the rest', async () => {
  show(several(2), takes());
  choose(pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf'));
  await waitFor(() => expect(latest).toEqual(['ref/a.pdf', 'ref/b.pdf']));
  expect(screen.getByText(/There was no room for these/)).toHaveTextContent('c.pdf');
  expect(screen.getByText('That’s all 2 files. Remove one to add another.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Add more files' })).not.toBeInTheDocument();
});

it('does not add the same file twice', async () => {
  const upload = takes();
  show(several(5), upload);
  choose(pdf('a.pdf'));
  await waitFor(() => expect(latest).toEqual(['ref/a.pdf']));
  choose(pdf('a.pdf'));
  expect(await screen.findByText(/is already here, so we didn’t add it twice/)).toHaveTextContent('a.pdf');
  expect(upload).toHaveBeenCalledTimes(1);
});

it.each([
  ['an empty one', pdf('scan.pdf', ''), /This file is empty/],
  ['a photo an iPhone keeps its own way', new File(['x'], 'IMG_2050.heic'), /iPhone photo \(HEIC\)/],
  ['another kind', new File(['x'], 'Suppliers.xlsx'), /This kind of file can’t be added here/],
  ['a damaged one', pdf('Insurance.pdf', 'nothing of a PDF'), /We couldn’t read this file/],
  ['a Word file with a password', new File([new Uint8Array([0xd0, 0xcf, 0x11, 0xe0])], 'Letter.docx'), /asks for a password, so it can’t be added/],
])('says at once why it does not take %s, and sends nothing', async (_what, file, why) => {
  const upload = takes();
  show(several(5), upload);
  choose(file);
  expect(await screen.findByText(why)).toBeInTheDocument();
  expect(rows('refused')[0]).toHaveTextContent('Not added');
  expect(upload).not.toHaveBeenCalled();
  expect(latest).toBeUndefined();
  await userEvent.click(screen.getByRole('button', { name: `Clear ${file.name}` }));
  expect(rows('refused')).toHaveLength(0);
});

it('says how large a file is and how large it may be', async () => {
  const upload = takes();
  show(spec(), upload);
  const large = pdf('All.pdf');
  Object.defineProperty(large, 'size', { value: 24 * 1024 * 1024 });
  choose(large);
  expect(await screen.findByText(/This file is 24 MB\. The most is 10 MB\./)).toBeInTheDocument();
  expect(upload).not.toHaveBeenCalled();
});

it('a PDF with a password is attached, with a warning', async () => {
  show(spec(), takes());
  choose(pdf('Bank letter.pdf', '%PDF-1.7 trailer<</Encrypt 5 0 R>>'));
  expect(await screen.findByText(/This file asks for a password, so the people who read your form/)).toBeInTheDocument();
  await waitFor(() => expect(latest).toBe('ref/Bank letter.pdf'));
});

it('a lost connection keeps what has arrived, and the rest goes on by itself as the same file', async () => {
  const { upload, calls } = held();
  show(several(5), upload);
  choose(pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf'));
  await waitFor(() => expect(calls).toHaveLength(2));
  await calls[0]!.done();
  online = false;
  await calls[1]!.fail(new UploadProblem('unanswered'));
  expect(await screen.findByText(/No connection\. We carry on by ourselves/)).toBeInTheDocument();
  expect(latest).toEqual(['ref/a.pdf']);
  expect(rows('held')[0]).toHaveTextContent('Waiting for your connection');

  online = true;
  const before = calls.length;
  act(() => void window.dispatchEvent(new Event('online')));
  await waitFor(() => expect(calls.length).toBeGreaterThan(before));
  const next = calls.slice(before).find((call) => call.file.name === 'b.pdf')!;
  // The same id, so the server gives back the copy it may already have.
  expect(next.options?.id).toMatch(/^[0-9a-f]{32}$/);
  expect(next.options?.id).toBe(calls[1]!.options?.id);
  await next.done();
  await waitFor(() => expect(latest).toContain('ref/b.pdf'));
  expect(screen.queryByText(/No connection/)).not.toBeInTheDocument();
});

it('with no answer at all while the browser says it is online, it says so, and Try now tries at once', async () => {
  const before = global.fetch;
  global.fetch = jest.fn(async () => Promise.reject(new TypeError('no line')));
  try {
    const { upload, calls } = held();
    show(several(5), upload);
    choose(pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf'));
    await waitFor(() => expect(calls).toHaveLength(2));
    await calls[0]!.fail(new UploadProblem('unanswered'));
    await calls[1]!.fail(new UploadProblem('unanswered'));
    expect(await screen.findByText(/No connection\. We carry on by ourselves/)).toBeInTheDocument();
    expect(rows('held')).toHaveLength(3);
    await userEvent.click(screen.getByRole('button', { name: 'Try now' }));
    await waitFor(() => expect(calls.length).toBeGreaterThan(2));
    expect(screen.queryByText(/No connection/)).not.toBeInTheDocument();
  } finally {
    global.fetch = before;
  }
});

it('a file the server could not take now is tried twice more, then waits for Try again', async () => {
  const { upload, calls } = held();
  show(spec(), upload);
  choose(pdf());
  await waitFor(() => expect(calls).toHaveLength(1));
  jest.useFakeTimers();
  for (const wait of TRY_AGAIN_MS) {
    await calls.at(-1)!.fail(new UploadProblem('lost'));
    await act(async () => jest.advanceTimersByTime(wait));
  }
  expect(calls).toHaveLength(3);
  await calls[2]!.fail(new UploadProblem('lost'));
  jest.useRealTimers();
  expect(screen.getByText(/This one didn’t arrive\. Your other files and answers are safe\./)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Try again paper.pdf' }));
  await waitFor(() => expect(calls).toHaveLength(4));
  expect(new Set(calls.map((call) => call.options?.id)).size).toBe(1);
  await calls[3]!.done();
  expect(latest).toBe('ref/paper.pdf');
});

it('when the limit is met it says when it goes on, keeps every file, and does go on', async () => {
  const { upload, calls } = held();
  show(several(5), upload);
  choose(pdf('a.pdf'), pdf('b.pdf'), pdf('c.pdf'));
  await waitFor(() => expect(calls).toHaveLength(2));
  await calls[0]!.done();
  await waitFor(() => expect(calls).toHaveLength(3));
  jest.useFakeTimers();
  await calls[1]!.fail(new UploadProblem('limited', '', 90));
  expect(screen.getByText(/The rest go on by themselves/)).toBeInTheDocument();
  expect(latest).toEqual(['ref/a.pdf']);
  await act(async () => jest.advanceTimersByTime(91_000));
  expect(calls.at(-1)!.file.name).toBe('b.pdf');
  expect(calls).toHaveLength(4);
});

it('works by keyboard, pasting and letting files go on it', async () => {
  show(several(5), takes());
  await userEvent.tab();
  expect(screen.getByRole('button', { name: 'Choose files' })).toHaveFocus();
  const picker = jest.spyOn(box(), 'click').mockImplementation(() => undefined);
  await userEvent.keyboard('{Enter}');
  expect(picker).toHaveBeenCalledTimes(1);

  const section = screen.getByTestId('field-paper-files');
  fireEvent.dragOver(section, { dataTransfer: { types: ['Files'] } });
  expect(screen.getByText('Let go to add the files')).toBeInTheDocument();
  fireEvent.drop(section, { dataTransfer: { types: ['Files'], files: [pdf('a.pdf')] } });
  await waitFor(() => expect(latest).toEqual(['ref/a.pdf']));
  fireEvent.paste(section, { clipboardData: { files: [pdf('b.pdf')] } });
  await waitFor(() => expect(latest).toEqual(['ref/a.pdf', 'ref/b.pdf']));
  expect(screen.getAllByRole('status').map((one) => one.textContent)).toContain('b.pdf attached');
});

describe('on a phone', () => {
  beforeEach(() => {
    jest.spyOn(window, 'matchMedia').mockImplementation((query) => ({ matches: query.includes('639'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined, addListener: () => undefined, removeListener: () => undefined }) as unknown as MediaQueryList);
  });

  it('asks where the file is, and opens the camera for a photo', async () => {
    show(several(5), takes());
    await userEvent.click(screen.getByRole('button', { name: 'Choose files' }));
    expect(screen.getByRole('dialog', { name: 'Add files' })).toBeInTheDocument();
    const picker = jest.spyOn(box(), 'click').mockImplementation(() => undefined);
    await userEvent.click(screen.getByRole('button', { name: /^Take a photo/ }));
    expect(picker).toHaveBeenCalled();
    expect(box()).toHaveAttribute('capture', 'environment');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('an iPhone asks that itself', async () => {
    jest.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X)');
    show(several(5), takes());
    const picker = jest.spyOn(box(), 'click').mockImplementation(() => undefined);
    await userEvent.click(screen.getByRole('button', { name: 'Choose files' }));
    expect(picker).toHaveBeenCalled();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });
});

it('says files cannot be attached when the surface supplies no uploader', () => {
  show(spec());
  expect(screen.getByText(/Files cannot be attached here/)).toBeInTheDocument();
  expect(screen.queryByTestId('field-paper-input')).not.toBeInTheDocument();
});
