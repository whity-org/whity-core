/** WHIT-2078 and WHIT-2180: a picture of a page with files holds no name and no small picture of one, and the steps name none. */
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { FormField, type FormFieldSpec, type UploadedFileRef } from '@/components/forms/form-fields';
import { setOwnWords } from '@/lib/problem-reports/own-words';
import { planPicture } from '@/lib/problem-reports/picture-plan';
import { forgetSteps, lastSteps, notePresses } from '@/lib/problem-reports/steps';
import forms from '../../database/i18n/forms.json';

const box = { left: 10, top: 10, width: 100, height: 20, right: 110, bottom: 30, x: 10, y: 10 } as DOMRect;
beforeAll(() => {
  Element.prototype.getBoundingClientRect = () => box;
  Range.prototype.getClientRects = () => [box] as unknown as DOMRectList;
});

const field: FormFieldSpec = { field_key: 'paper', field_type: 'file', label: { en: 'Papers' }, help_text: null, is_required: false, options: [], multi_valued: true, position: 0, validation: { maxFiles: 3 } };
const stored = (file: File): UploadedFileRef => ({ reference: `ref/${file.name}`, filename: file.name, content_type: '', byte_size: file.size, checksum_sha256: '' });

it('covers the names and pictures of files, attached, on their way and refused', async () => {
  setOwnWords({ forms: forms.keys }, 'Whity');
  forgetSteps();
  const stop = notePresses();
  const upload = (file: File) => (file.name.startsWith('Waiting') ? new Promise<UploadedFileRef>(() => undefined) : Promise.resolve(stored(file)));
  const draw = (value: string[]) => <FormField field={field} value={value} preferArabic={false} upload={upload} onChange={(next) => view.rerender(draw(next as string[]))} />;
  const view = render(draw([]));
  const choose = (...files: File[]) => fireEvent.change(screen.getByTestId('field-paper-input'), { target: { files } });
  choose(
    new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])], 'Passport Sam.png', { type: 'image/png' }),
    new File(['%PDF-1.7'], 'Waiting Sam.pdf', { type: 'application/pdf' }),
    new File(['x'], 'Salary Sam.xlsx')
  );
  await screen.findByTestId('field-paper-attached');
  await screen.findByTestId('field-paper-sending');
  await screen.findByTestId('field-paper-refused');
  expect(document.querySelector('img')).not.toBeNull();

  const made = () => planPicture({ names: [], logos: [] });
  expect(JSON.stringify(made())).not.toMatch(/Passport|Waiting Sam|Salary|blob:/);
  expect(made().items.some((item) => item.kind === 'cover')).toBe(true);

  fireEvent.click(screen.getByRole('button', { name: 'Remove Passport Sam.png' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Undo' })).toBeInTheDocument());
  expect(JSON.stringify(made())).not.toMatch(/Passport|Salary/);
  fireEvent.click(screen.getByRole('button', { name: 'Clear Salary Sam.xlsx' }));
  await act(async () => void (await new Promise((done) => setTimeout(done, 10))));
  expect(lastSteps().length).toBeGreaterThan(0);
  expect(JSON.stringify(lastSteps())).not.toMatch(/Passport|Salary|Sam/);
  stop();
});
