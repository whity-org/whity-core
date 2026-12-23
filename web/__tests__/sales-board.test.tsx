/**
 * The pipeline board (WHIT-1454, design section 42 §7.2, §7.7, CR.19, CR.26):
 * a column per stage with its count and totals per currency; cards with the
 * value, close date and quiet marker; the keyboard path moves a card (Space,
 * arrow, Space) to the right place; the phone's Move sheet moves a deal; and
 * someone who only reads can't pick a card up.
 */

import React from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => '/sales/pipeline',
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD' }));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: jest.fn(),
  },
}));

import { DealBoard } from '@/components/crm/deal-board';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const stages = [
  { id: 1, pipeline_id: 9, name: 'New', names: { en: 'New' }, position: 0, probability: 10, stale_after_days: 14 },
  { id: 2, pipeline_id: 9, name: 'Qualified', names: { en: 'Qualified' }, position: 1, probability: 25, stale_after_days: 14 },
];
const pipeline = { id: 9, name: 'Sales', names: { en: 'Sales' }, position: 0, is_default: true, currency: null, stages };

const deal = (id: number, stageId: number, over: Record<string, unknown> = {}) => ({
  id,
  number: `DEAL-00${id}`,
  title: `Deal ${id}`,
  pipeline_id: 9,
  stage_id: stageId,
  status: 'open',
  value_minor: 100000,
  currency: 'USD',
  probability: 10,
  weighted_minor: 10000,
  source: 'manual',
  owner_name: 'Amro Saleh',
  company_name: 'Example Café',
  expected_close_on: null,
  is_overdue: false,
  is_stale: false,
  quiet_days: 0,
  created_at: '',
  updated_at: '',
  ...over,
});

const columns: Record<number, ReturnType<typeof deal>[]> = {
  1: [deal(1, 1, { is_stale: true, quiet_days: 16 }), deal(2, 1)],
  2: [deal(3, 2, { currency: 'JOD', value_minor: 120500 })],
};

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  addToast.mockReset();
  GET.mockImplementation(async (path: string, init: { params: { query?: Record<string, unknown> } }) => {
    if (path === '/api/v1/crm/deals') {
      const stageId = Number(init.params.query?.stage_id);
      return ok({ data: columns[stageId] ?? [], total: (columns[stageId] ?? []).length });
    }
    if (path === '/api/v1/crm/pipelines/{id}/summary') {
      return ok({
        data: {
          pipeline_id: 9,
          stages: [
            { stage_id: 1, count: 2, totals: [{ currency: 'USD', count: 2, value_minor: 200000, weighted_minor: 20000 }] },
            { stage_id: 2, count: 1, totals: [{ currency: 'JOD', count: 1, value_minor: 120500, weighted_minor: 30125 }] },
          ],
        },
      });
    }
    return ok({ data: [] });
  });
  POST.mockResolvedValue(ok({ data: deal(1, 2) }));
});

async function renderBoard(canWrite = true) {
  await act(async () => {
    render(<DealBoard pipeline={pipeline as never} filter={{ owner: null, q: '' }} canWrite={canWrite} />);
  });
}

it('shows each stage with its count, totals per currency and the cards', async () => {
  await renderBoard();

  const first = screen.getByTestId('deal-column-1');
  expect(within(first).getByText('2')).toBeInTheDocument();
  expect(within(first).getByText('$2,000.00')).toBeInTheDocument();
  expect(within(screen.getByTestId('deal-column-2')).getAllByText('JOD 120.500').length).toBeGreaterThan(0);
  expect(screen.getByTestId('deal-card-1')).toHaveTextContent('Example Café');
  expect(screen.getByTestId('deal-card-stale')).toHaveTextContent('Quiet for 16 days');
});

it('moves a card with the keyboard: Space, an arrow to the next stage, Space', async () => {
  await renderBoard();
  const card = document.querySelector<HTMLElement>('[data-deal-card="1"]')!;
  card.focus();

  fireEvent.keyDown(card, { key: ' ' });
  fireEvent.keyDown(card, { key: 'ArrowRight' });
  await act(async () => {
    fireEvent.keyDown(card, { key: ' ' });
  });

  // Lands at the top of Qualified, just above Deal 3.
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/deals/{id}/move', { params: { path: { id: 1 } }, body: { stage_id: 2, after_id: 3 } });
  expect(addToast).toHaveBeenCalledWith('Deal 1 moved to Qualified.', 'success', 6000, expect.objectContaining({ label: 'Undo' }));
});

it('cancels a keyboard move with Escape', async () => {
  await renderBoard();
  const card = document.querySelector<HTMLElement>('[data-deal-card="2"]')!;
  fireEvent.keyDown(card, { key: ' ' });
  fireEvent.keyDown(card, { key: 'ArrowRight' });
  fireEvent.keyDown(card, { key: 'Escape' });

  expect(POST).not.toHaveBeenCalled();
});

it('moves a deal from the phone’s Move sheet', async () => {
  await renderBoard();
  fireEvent.click(screen.getByTestId('deal-row-move-2'));
  const sheet = await screen.findByTestId('deal-move-sheet');
  await act(async () => {
    fireEvent.click(within(sheet).getByText('Qualified'));
  });

  // The sheet puts it at the end of the stage, below Deal 3.
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/deals/{id}/move', { params: { path: { id: 2 } }, body: { stage_id: 2, before_id: 3 } });
});

it('lets someone who only reads look but not pick a card up', async () => {
  await renderBoard(false);
  const card = document.querySelector<HTMLElement>('[data-deal-card="1"]')!;
  expect(card).toHaveAttribute('draggable', 'false');
  fireEvent.keyDown(card, { key: ' ' });
  fireEvent.keyDown(card, { key: 'ArrowRight' });
  fireEvent.keyDown(card, { key: ' ' });

  expect(POST).not.toHaveBeenCalled();
  expect(screen.queryByTestId('deal-row-move-1')).not.toBeInTheDocument();
});

it('names the open stage on the phone’s button and opens another from it', async () => {
  await renderBoard();
  const button = screen.getByTestId('deal-stage-picker');
  expect(button).toHaveAccessibleName(/^Stage: .* \(2\)$/);
  fireEvent.keyDown(button, { key: 'Enter' });
  fireEvent.click(await screen.findByRole('menuitemradio', { name: /Qualified/ }));
  expect(screen.getByTestId('deal-stage-picker')).toHaveAccessibleName('Stage: Qualified (1)');
});
