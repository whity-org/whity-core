/**
 * The front desk by state (WHIT-2146): a booking wears its state's fill and
 * always says the state in words, in Columns and in the List; the day's counts
 * stand above; selected and running late stay clear on the fill; and who is
 * waiting is started from the side panel.
 */

import { act, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FrontDesk } from '@/components/calendar/front-desk';
import { DESK_FILL, DESK_SELECTED } from '@/lib/calendar/desk-state';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn(), toasts: [], removeToast: () => {} }) }));
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn(), replace: jest.fn() }), usePathname: () => '/calendar/desk', useSearchParams: () => new URLSearchParams() }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 11, permissions: ['calendar:read', 'calendar:write', 'calendar:front_desk'] }, loading: false }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: () => true, hasPermission: () => true, loading: false }) }));

const NOW = '2026-12-24T08:20:00Z';
const service = { id: 1, name: { en: 'Check-up', ar: 'فحص' }, duration_minutes: 60, buffer_before_minutes: 0, buffer_after_minutes: 0, price_minor: null, currency: 'JOD', bookable_online: true, active: true, sort_order: 0, staff_profile_ids: [11] };
const booking = (id: number, hour: string, name: string, desk_status: string, over = {}) => ({
  id, service_id: 1, service_name: service.name, profile_id: 11, staff_name: 'Omar', customer_profile_id: null, customer: { name }, starts_at: `2026-12-24T${hour}:00:00Z`, ends_at: `2026-12-24T${hour}:55:00Z`,
  status: ['requested', 'pending_payment'].includes(desk_status) ? desk_status : 'confirmed', source: 'staff', price_minor: null, created_at: '2026-12-20 08:00:00', room_id: null, desk_status, ...over,
});
const bookings = [
  booking(1, '05', 'Huda', 'done'),
  booking(2, '06', 'Ziad', 'no_show'),
  booking(3, '07', 'Fernlight Clinic', 'with_staff', { late_minutes: 15 }),
  booking(4, '08', 'Jad', 'arrived', { checked_in_at: '2026-12-24T08:08:00Z' }),
  booking(5, '09', 'Example Cafe', 'expected'),
  booking(6, '10', 'Nour', 'requested'),
  booking(7, '11', 'Comet Juniors', 'pending_payment'),
];
const STATES = ['done', 'no_show', 'with_staff', 'arrived', 'expected', 'requested', 'pending_payment'];
const WORDS = ['Done', 'Didn’t come', 'With staff', 'Arrived', 'Expected'];
const ANSWERS: Record<string, unknown> = {
  '/api/v1/calendar/desk': { date: '2026-12-24', time_zone: 'UTC', now: NOW, full: true, waitlist_count: 0, bookings },
  '/api/v1/calendar/settings': { time_zone: 'UTC', booking_page_enabled: true, min_notice_minutes: 60, max_advance_days: 60, slot_step_minutes: 15, reminder_hours_before: 24, payment_hold_minutes: 15, week_start: 'sunday', weekend_days: ['friday'], currency: 'JOD', walkins_enabled: true },
  '/api/v1/calendar/staff': [{ profile_id: 11, display_name: 'Omar', bookable: true, sort_order: 0, feed_enabled: false, unit_id: null, time_zone: null }],
  '/api/v1/calendar/services': [service],
};
const posted: { url: string; body: unknown }[] = [];

beforeEach(() => {
  posted.length = 0;
  jest.useFakeTimers({ now: new Date(NOW), doNotFake: ['setTimeout', 'clearTimeout', 'setImmediate', 'queueMicrotask', 'nextTick', 'performance'] });
  window.matchMedia = ((query: string) => ({ matches: query.includes('min-width'), media: query, addEventListener: () => {}, removeEventListener: () => {}, addListener: () => {}, removeListener: () => {} })) as unknown as typeof window.matchMedia;
  mockApiClient.mockImplementation(async (url: string, init?: RequestInit) => {
    const path = url.split('?')[0];
    if (init?.method === 'POST') {
      posted.push({ url: path, body: init.body ? JSON.parse(String(init.body)) : null });
      return { ok: true, status: 200, json: async () => ({ data: { ...bookings[3], desk_status: 'with_staff' } }) };
    }
    return { ok: true, status: 200, json: async () => ({ data: ANSWERS[path] ?? [] }) };
  });
});
afterEach(() => jest.useRealTimers());

async function show() {
  await act(async () => {
    render(<FrontDesk />);
  });
}

it('fills each booking on the grid by its state, and says the state', async () => {
  await show();
  for (const [i, state] of STATES.entries()) {
    const block = await screen.findByTestId(`desk-card-${i + 1}`);
    expect(block).toHaveClass(...DESK_FILL[state].split(' '));
    if (WORDS[i]) expect(block).toHaveTextContent(WORDS[i]);
  }
  expect(screen.getByTestId('desk-late-3')).toHaveTextContent('+15 min');
});

it('rings the selected booking and keeps its fill', async () => {
  await show();
  await userEvent.click(await screen.findByTestId('desk-card-3'));
  expect(screen.getByTestId('desk-card-3')).toHaveClass(...DESK_SELECTED.split(' '), 'bg-primary');
});

it('counts the day by state', async () => {
  await show();
  const counts = await screen.findByTestId('desk-counts');
  expect(within(counts).getAllByRole('listitem')).toHaveLength(7);
  expect(screen.getByTestId('desk-count-arrived')).toHaveTextContent('1 Arrived');
});

it('starts who is waiting from the side panel', async () => {
  await show();
  await userEvent.click(await screen.findByTestId('desk-waiting-start-4'));
  expect(posted).toEqual([{ url: '/api/v1/calendar/bookings/4/desk-status', body: { status: 'with_staff' } }]);
});

it('shows the same states in the List', async () => {
  await show();
  await screen.findByTestId('desk-columns');
  await userEvent.click(screen.getByRole('button', { name: 'List' }));
  const rows = within(await screen.findByTestId('desk-list')).getAllByRole('listitem');
  expect(rows).toHaveLength(7);
  rows.forEach((row, i) => expect(row).toHaveClass(...DESK_FILL[STATES[i]].split(' ')));
  expect(screen.getByTestId('desk-state-2')).toHaveTextContent('Didn’t come');
});

describe('a walk-in waiting', () => {
  const omar = { profile_id: 11, name: 'Omar', free: true, label: 'Omar · free now' };
  beforeEach(() => {
    ANSWERS['/api/v1/calendar/walkins'] = [{ id: 7, name: 'Lina', service_id: 1, service: 'Haircut', added_at: new Date(new Date(NOW).getTime() - 5 * 60_000).toISOString() }];
    ANSWERS['/api/v1/calendar/walkins/staff'] = [{ profile_id: 12, name: 'Sami', free: false, label: 'Sami · busy' }, omar];
  });
  afterEach(() => {
    delete ANSWERS['/api/v1/calendar/walkins'];
    delete ANSWERS['/api/v1/calendar/walkins/staff'];
  });

  it('is handed over from the desk to whoever is free', async () => {
    await show();
    expect(await screen.findByText(/Waiting 5 min/)).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('desk-hand-over-7'));
    expect(await screen.findByText('Omar · free now')).toBeInTheDocument();
    await act(async () => {
      fireEvent.click(screen.getByTestId('desk-hand-over-save'));
    });
    expect(posted[0]).toEqual({ url: '/api/v1/calendar/walkins/assign', body: { walkin_id: 7, profile_id: 11 } });
  });

  it('can leave without being served', async () => {
    await show();
    fireEvent.click(await screen.findByTestId('desk-hand-over-7'));
    await act(async () => {
      fireEvent.click(await screen.findByTestId('desk-walkin-left'));
    });
    expect(posted[0].url).toBe('/api/v1/calendar/walkins/7/left');
  });
});
