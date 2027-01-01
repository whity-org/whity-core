/** #3480: why labels didn't print, or a document wasn't made, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { usePaperRefusal } from '@/components/documents/use-paper-refusal';
import { useInventoryRefusal } from '@/components/inventory/use-inventory-refusal';
import { InventoryRequestError } from '@/lib/inventory/api';
import { documentSourcesSaying } from '@/lib/documents/sources';

let language = 'ar';
jest.mock('@whity/features/i18n', () => ({
  // A new function on every render, as while the words are still loading.
  useTranslation: () => (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`,
  useLanguageCode: () => language,
}));
const mockPost = jest.fn();
const mockPut = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { POST: (...args: unknown[]) => mockPost(...args), PUT: (...args: unknown[]) => mockPut(...args), GET: jest.fn() } }));

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => usePaperRefusal()).result.current({ error: 'The sentence', details }, 'the fallback', status);

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its numbers and names', () => {
  expect(said({ code: 'labels_missing', missing: [{ label: 3, fields: ['company.tax_number'] }] })).toBe('«Some labels have empty fields that are needed. The first is label 3.»');
  expect(said({ code: 'csv_column_gone', column: 'Phone' })).toContain('“Phone”');
  expect(said({ code: 'value_long', max: 1000 })).toBe('«A value is too long. Use at most 1000 characters.»');
  expect(said({ code: 'pdf_unavailable' }, 503)).toContain('right now');
});

it('keeps a plugin’s own sentence, and the server’s for an English reader', () => {
  expect(said({ code: 'vetoed', reason: 'blocked_by_plugin' }, 409)).toBe('The sentence');
  language = 'en';
  expect(said({ code: 'value_long', max: 1000 })).toBe('The sentence');
});

it('is the same function on every render, so the editor doesn’t load its document again', () => {
  const { result, rerender } = renderHook(() => usePaperRefusal());
  const before = result.current;
  rerender();
  expect(result.current).toBe(before);
});

it('words what the editor’s two requests were refused with', async () => {
  const adapter = documentSourcesSaying(renderHook(() => usePaperRefusal()).result.current);
  const refuse = (status: number, details: object) => mockPost.mockResolvedValueOnce({ data: undefined, error: { error: 'The sentence', details }, response: new Response(null, { status }) });

  refuse(404, { code: 'record_gone' });
  await expect(adapter.printLabels!('9', { kind: 'records', records: [{ type: 'document', id: '3' }] }, 'Labels')).rejects.toThrow('isn’t here any more');
  refuse(422, { code: 'missing_fields', missing: ['company.tax_number'] });
  await expect(adapter.issue!('9', { record: null, values: {} })).resolves.toEqual({ ok: false, message: '«Some needed fields are empty.»', missing: ['company.tax_number'] });
});

it('words why a document wasn’t saved, and only when the server gave a reason with a code', async () => {
  const adapter = documentSourcesSaying(renderHook(() => usePaperRefusal()).result.current);
  const refuse = (status: number, error: object) => mockPut.mockResolvedValueOnce({ data: undefined, error, response: new Response(null, { status }) });

  refuse(422, { error: 'The sentence', details: { code: 'blocks_many', max: 2000 } });
  await expect(adapter.save('9', { blocks: [] }, 3)).resolves.toEqual({ ok: false, conflict: false, refused: '«This document is too long. It can hold at most 2000 blocks.»' });
  expect(mockPut.mock.calls[0][1].body).toEqual({ blocks: [] });
  refuse(500, { error: 'Server error' });
  await expect(adapter.save('9', { title: 'A', blocks: [] }, 3)).rejects.toThrow();
  expect(mockPut.mock.calls[1][1].body).toEqual({ title: 'A', blocks: [] });
});

it('says it the same way when stock prints its labels', () => {
  const refused = renderHook(() => useInventoryRefusal()).result.current;
  expect(refused(new InventoryRequestError('The labels could not be printed', 503, 'Rendering is off', 'pdf_off', { code: 'pdf_off' }))).toContain('Making PDFs is turned off');
});

it('has words for every code labels and documents are refused with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const words = read('web/components/documents/use-paper-refusal.ts');
  const publishing = read('src/Api/DocumentPublishingApiHandler.php');
  const issuing = read('src/Core/Document/Issuing/TemplateIssuing.php');
  const found = (source: string, pattern: RegExp) => [...source.matchAll(pattern)].map((match) => match[1] ?? '');
  const codes = new Set([
    ...found(publishing, /'code' => '([a-z_]+)'/g),
    ...found(publishing, /SWITCHED_OFF \? '([a-z_]+)'/g),
    ...found(publishing, /SWITCHED_OFF \? '[a-z_]+' : '([a-z_]+)'/g),
    ...found(read('src/Core/Document/Print/LabelCsv.php'), /LabelCsvProblem\(.*', '([a-z_]+)'/g),
    ...found(issuing, /DocumentIssueRefused\('([a-z_]+)', .*, 4(?:09|22)/g),
    ...found(issuing, /\['code' => '(record_needed|value_long|fields_changed)'/g),
  ]);
  // Revising an issued document, or a plugin's slot, is another screen or none; `vetoed` is a plugin's own sentence.
  const elsewhere = ['withdrawn', 'already_revised', 'in_review', 'no_record', 'no_source', 'record_type_changed', 'version_gone', 'slot_unavailable', 'slot_unbound', 'slot_misfit', 'vetoed', 'origin_key_conflict'];
  expect(codes.size).toBeGreaterThan(22);
  expect([...codes].filter((code) => !elsewhere.includes(code) && !words.includes(`        ${code}:`))).toEqual([]);
});
