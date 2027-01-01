/** WHIT-2180: an answer is covered in the picture of a page also when Whity has the very same words. */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import { ResponsePage } from '@whity/features/forms';
// Not one of the package's ways in: the tab it stands in reads much more.
import { ResponsesSummaryCards } from '../../packages/features/src/forms/responses-summary';
import { planPicture } from '@/lib/problem-reports/picture-plan';
import { setOwnWords } from '@/lib/problem-reports/own-words';

const words = (made: ReturnType<typeof planPicture>) => made.items.flatMap((item) => (item.kind === 'words' ? [item.text] : [])).join(' ');
const field = { field_key: 'state', field_type: 'select', label: { en: 'Family state' }, options: [{ value: 'na', label: { en: 'Not applicable' } }, { value: 'm', label: { en: 'Married' } }], validation: [] };

beforeAll(() => {
  const box = { left: 10, top: 10, width: 100, height: 20, right: 110, bottom: 30, x: 10, y: 10 } as DOMRect;
  Element.prototype.getBoundingClientRect = () => box;
  Range.prototype.getClientRects = () => [box] as unknown as DOMRectList;
});
beforeEach(() => setOwnWords({ common: { na: 'Not applicable', married: 'Married', close: 'Close', responses: 'Responses' } }, 'Whity'));

it('covers the answer in a filled-in form', async () => {
  const detail = { id: 5, form_id: 2, reference: 'R-5', submitted_by_name: null, submitted_at: '2026-12-30T08:00:00Z', state: 'not_routed', data: { state: 'na' }, fields: [field] };
  const env = { transport: { request: async () => ({ status: 200, body: { data: detail } }) }, notify: jest.fn(), navigate: jest.fn() };
  render(<ResponsePage env={env as never} submissionId={5} home="/dashboard" />);
  expect(await screen.findByText('Not applicable')).toBeVisible();
  const made = planPicture({ names: [], logos: [] });
  expect(words(made)).toContain('Close');
  expect(JSON.stringify(made)).not.toMatch(/applicable/);
});

it('covers the answers counted in a summary', () => {
  const summary = { total: 3, per_week: [], routing: { not_routed: 3, in_progress: 0, completed: 0 }, questions: [{ field_key: 'state', label: field.label, options: [{ value: 'm', label: { en: 'Married' }, count: 3 }] }] };
  render(<ResponsesSummaryCards summary={summary as never} />);
  expect(screen.getByText('Married')).toBeVisible();
  const made = planPicture({ names: [], logos: [] });
  expect(words(made)).toContain('Responses');
  expect(JSON.stringify(made)).not.toMatch(/Married/);
});
