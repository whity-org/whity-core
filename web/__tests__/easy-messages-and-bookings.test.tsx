/**
 * Easy mode's messages and today's bookings (WHIT-1807, docs/design/53-easy-mode.md
 * section 5, jobs 2 and 3): nothing typed is lost, a team message can be taken
 * back, and a booking is only cancelled after a page that asks.
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

let mockSearch = '';
const mockPush = jest.fn();
const mockRouter = { push: mockPush, replace: jest.fn() };
jest.mock('next/navigation', () => ({
  usePathname: () => '/calendar',
  useRouter: () => mockRouter,
  useSearchParams: () => new URLSearchParams(mockSearch),
}));
jest.mock('@/lib/branding-context', () => ({ useBranding: () => ({ siteName: 'Whity' }), useHomePath: () => '/dashboard' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, tenant_id: 4 } }) }));
let mockCan: string[] = [];
const mockCapabilities = { loading: false, has: (p: string) => mockCan.includes(p) };
jest.mock('@/lib/capabilities-context', () => ({ useCapabilitiesContext: () => mockCapabilities }));
jest.mock('@/components/shell/use-shell-nav', () => ({ useShellNav: () => ({ hrefOf: (id: string) => ({ chat: '/chat', calendar: '/calendar' })[id] }) }));
jest.mock('@/lib/live-updates', () => ({ useLivePoll: () => undefined }));

const mockChat = { inbox: jest.fn(), show: jest.fn(), read: jest.fn(), readCustomer: jest.fn(), post: jest.fn(), deleteMessage: jest.fn() };
jest.mock('@/components/chat/chat-api', () => ({ ...jest.requireActual('@/components/chat/chat-api'), chatApi: () => mockChat }));
const mockCalendar = { settings: jest.fn(), bookings: jest.fn(), checkIn: jest.fn(), markAttendance: jest.fn(), cancelBooking: jest.fn(), acceptBooking: jest.fn(), booking: jest.fn() };
jest.mock('@/lib/calendar/api', () => ({ ...jest.requireActual('@/lib/calendar/api'), get calendarApi() { return mockCalendar; } }));
const mockPost = jest.fn();
let mockConversation: unknown;
jest.mock('@/lib/api/client', () => ({
  api: { GET: async (path: string) => ({ response: { ok: true }, data: path === '/api/v1/me/waiting' ? { data: [], counts: { total: 0 }, unavailable: [] } : { data: path === '/api/v1/me/reviews' ? [] : mockConversation } }), POST: (...args: unknown[]) => mockPost(...args) },
  apiFetch: jest.fn(),
}));

import { CalendarRequestError } from '@/lib/calendar/api';
import { EasyHome } from '@/components/easy/easy-home';
import { EasyBookings } from '@/components/easy/easy-bookings';
import { EasyMessages } from '@/components/easy/easy-messages';

const from = (id: number, author: number, body: string) => ({ id, kind: 'message', body, author: { type: 'person', profile_id: author, name: author === 7 ? 'Amro Saleh' : 'Awss Haddad' }, created_at: '2026-12-23 08:00:00', attachments: [], block: null, deleted: false });
const booking = (id: number, extra: Record<string, unknown> = {}) => ({
  id, service_id: 1, profile_id: 7, customer: { name: 'Ibrahim Mansour', email: 'ibrahim@example.com', phone: '+962 7 9000 0000' },
  starts_at: new Date(Date.now() - 60_000).toISOString(), ends_at: new Date(Date.now() + 1_800_000).toISOString(), status: 'confirmed', source: 'staff', service_name: { en: 'Cake tasting' }, ...extra,
});

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  mockSearch = '';
  mockCan = ['calendar:read', 'calendar:write', 'messages:reply'];
  mockChat.read.mockResolvedValue({});
  mockChat.readCustomer.mockResolvedValue({});
  mockChat.show.mockResolvedValue({ id: 41, title: 'Awss Haddad', messages: [from(1, 7, 'It is ready.'), from(2, 8, 'Can I come at four?')] });
  mockCalendar.settings.mockResolvedValue({ time_zone: 'UTC' });
  // A day around now, whatever time the test runs.
  mockCalendar.bookings.mockImplementation(async ({ from: start }: { from: string }) => [booking(2, { starts_at: new Date(Date.parse(start) + 1000).toISOString() })]);
});

describe('messages', () => {
  beforeEach(() => {
    mockSearch = 'c=41';
  });

  it('shows what they wrote, marks it read, sends, and can take it back', async () => {
    mockChat.post.mockResolvedValue({ id: 3, can_delete: true });
    mockChat.deleteMessage.mockResolvedValue({});
    render(<EasyMessages />);
    expect(await screen.findByRole('heading', { name: 'Awss Haddad wrote to you' })).toBeInTheDocument();
    expect(mockChat.read).toHaveBeenCalledWith(41, 2);
    await userEvent.type(screen.getByLabelText('Your answer'), 'Yes, four is fine.');
    await userEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(mockChat.post).toHaveBeenCalledWith(41, 'Yes, four is fine.', []);
    expect(await screen.findByRole('heading', { name: 'Sent to Awss Haddad.' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    expect(mockChat.deleteMessage).toHaveBeenCalledWith(3);
    await userEvent.click(await screen.findByRole('button', { name: 'Change it and send again' }));
    expect(screen.getByLabelText('Your answer')).toHaveValue('Yes, four is fine.');
  });

  it('keeps the words when sending fails, and after leaving the page', async () => {
    mockChat.post.mockRejectedValue(new Error(''));
    const { unmount } = render(<EasyMessages />);
    await userEvent.type(await screen.findByLabelText('Your answer'), 'Yes');
    await userEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Your words are still here');
    unmount();
    render(<EasyMessages />);
    expect(await screen.findByLabelText('Your answer')).toHaveValue('Yes');
  });

  it('writes a ready answer in the box and sends nothing by itself', async () => {
    render(<EasyMessages />);
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, that is fine.' }));
    expect(screen.getByLabelText('Your answer')).toHaveValue('Yes, that is fine.');
    expect(mockChat.post).not.toHaveBeenCalled();
  });

  it('says a customer’s message can’t be taken back, and offers no Undo', async () => {
    mockSearch = 'c=52&k=customer';
    mockConversation = {
      id: 52, contact: { name: 'Emad Nasser', address: 'emad@example.com' }, customer: null, send_by: [{ channel: 'email', address: 'emad@example.com' }],
      messages: [{ id: 1, kind: 'inbound', body: 'Without nuts?', author: null, status: 'received', attachments_not_shown: 0, created_at: '2026-12-23 08:00:00' }, { id: 2, kind: 'note', body: 'Only for the team', author: null, status: 'noted', attachments_not_shown: 0, created_at: '2026-12-23 08:01:00' }],
    };
    mockPost.mockResolvedValue({ response: { ok: true } });
    render(<EasyMessages />);
    expect(await screen.findByText('Emad Nasser gets it by Email. It can’t be taken back.')).toBeInTheDocument();
    expect(screen.queryByText('Only for the team')).toBeNull();
    await userEvent.type(screen.getByLabelText('Your answer'), 'Yes');
    await userEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(mockPost).toHaveBeenCalledWith('/api/v1/messages/conversations/{id}/replies', { params: { path: { id: 52 } }, body: { body: 'Yes', channel: 'email' } });
    expect(await screen.findByRole('heading', { name: 'Sent to Emad Nasser.' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Undo' })).toBeNull();
  });

  it('sends somebody who wrote from the website to their own address (WHIT-2115)', async () => {
    mockSearch = 'c=52&k=customer';
    mockConversation = {
      id: 52, contact: { name: 'Emad Nasser', address: 'website:0123456789abcdef01234567' }, customer: null, send_by: [], messages: [],
      website_request: { contact: 'emad@example.com', is_email: true },
    };
    render(<EasyMessages />);
    expect(await screen.findByRole('link', { name: 'emad@example.com' })).toHaveAttribute('href', 'mailto:emad@example.com');
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  });

  it('offers no box to somebody who may only read customers’ messages', async () => {
    mockSearch = 'c=52&k=customer';
    mockCan = [];
    mockConversation = { id: 52, contact: { name: 'Emad Nasser', address: 'x' }, customer: null, messages: [] };
    render(<EasyMessages />);
    expect(await screen.findByText('You can read this, but not write here.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Send' })).toBeNull();
  });
});

describe('Home and the lists agree', () => {
  it('counts the same bookings left, with the same next one', async () => {
    const day = Date.now();
    const at = (minutes: number) => new Date(day + minutes * 60_000).toISOString();
    mockCalendar.bookings.mockImplementation(async ({ from: start }: { from: string }) => {
      const midnight = Date.parse(start) + 1000;
      const one = (id: number, name: string, extra: Record<string, unknown>) =>
        booking(id, { customer: { name }, starts_at: new Date(midnight + id).toISOString(), ends_at: at(60 + id), ...extra });
      return [
        one(1, 'Awss Haddad', { checked_in_at: at(-5) }),
        one(2, 'Ahmad Khalil', { ends_at: at(-1) }),
        one(3, 'Emad Nasser', { status: 'requested' }),
        one(4, 'Ibrahim Mansour', {}),
        one(5, 'Amro Saleh', { attendance: 'no_show' }),
      ];
    });
    mockChat.inbox.mockResolvedValue({ data: [], customers: false });
    const home = render(<EasyHome greeting="Good morning" />);
    const words = (await screen.findByText(/^2 left today, the next at /)).textContent;
    home.unmount();

    render(<EasyBookings />);
    expect(await screen.findByRole('heading', { name: '5 bookings today' })).toBeInTheDocument();
    expect(screen.getByText(words ?? '')).toBeInTheDocument();
    // The request is the next one, and still says what it needs.
    expect(screen.getByRole('link', { name: /Emad Nasser/ })).toHaveTextContent('Next. Needs your OK.');
    expect(screen.getAllByText(/^Next\./)).toHaveLength(1);
  });

  it('counts the same conversations, all of them in the list, and none that are muted', async () => {
    mockCan = [];
    const item = (id: number, unread: number, muted = false) => ({ id, kind: 'team', type: 'direct', title: `Person ${id}`, unread, muted, last_message: null, last_message_at: null });
    mockChat.inbox.mockResolvedValue({ data: [...Array.from({ length: 25 }, (_, i) => item(i + 1, 1)), item(90, 0), item(91, 4, true)], customers: false });
    const home = render(<EasyHome greeting="Good morning" />);
    expect(await screen.findByText('New messages in 25 conversations')).toBeInTheDocument();
    home.unmount();
    render(<EasyMessages />);
    expect(await screen.findByRole('heading', { name: 'New messages in 25 conversations' })).toBeInTheDocument();
    expect(screen.getAllByRole('listitem')).toHaveLength(25);
  });
});

describe('bookings', () => {
  it('lists the day by time and opens one', async () => {
    render(<EasyBookings />);
    expect(await screen.findByRole('heading', { name: '1 booking today' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Ibrahim Mansour/ })).toHaveAttribute('href', '/calendar?booking=2');
  });

  it('marks that they came at once, and undoes it', async () => {
    mockSearch = 'booking=2';
    mockCalendar.checkIn.mockResolvedValue({});
    render(<EasyBookings />);
    await userEvent.click(await screen.findByRole('button', { name: 'They came' }));
    expect(mockCalendar.checkIn).toHaveBeenLastCalledWith(2, true);
    await userEvent.click(await screen.findByRole('button', { name: 'Undo' }));
    expect(mockCalendar.checkIn).toHaveBeenLastCalledWith(2, false);
    expect(await screen.findByRole('heading', { name: 'It is undone.' })).toBeInTheDocument();
  });

  it('accepts a request at the time shown, and shows the new time when it moved', async () => {
    mockSearch = 'booking=2';
    const noon = new Date();
    noon.setUTCHours(12, 0, 0, 0);
    const asked = booking(2, { status: 'requested', starts_at: noon.toISOString() });
    const moved = { ...asked, starts_at: new Date(noon.getTime() + 3_600_000).toISOString() };
    mockCalendar.bookings.mockResolvedValue([asked]);
    mockCalendar.booking.mockResolvedValue(moved);
    mockCalendar.acceptBooking.mockRejectedValueOnce(new CalendarRequestError('No', 409, 'The time changed. Look at it again.', null, 'time_changed')).mockResolvedValue({});
    render(<EasyBookings />);
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, accept it' }));
    expect(await screen.findByText('The time changed. Look at it again.')).toBeInTheDocument();
    expect(mockCalendar.acceptBooking).toHaveBeenLastCalledWith(2, asked.starts_at);
    await waitFor(() => expect(mockCalendar.booking).toHaveBeenCalledWith(2));
    await userEvent.click(await screen.findByRole('button', { name: 'Yes, accept it' }));
    await waitFor(() => expect(mockCalendar.acceptBooking).toHaveBeenLastCalledWith(2, moved.starts_at));
  });

  it('asks on a page of its own before cancelling, with Keep as the filled button', async () => {
    mockSearch = 'booking=2';
    const { unmount } = render(<EasyBookings />);
    await userEvent.click(await screen.findByRole('button', { name: 'Cancel the booking' }));
    expect(mockCalendar.cancelBooking).not.toHaveBeenCalled();
    expect(mockPush).toHaveBeenCalledWith('/calendar?booking=2&step=cancel');
    unmount();
    mockSearch = 'booking=2&step=cancel';
    mockCalendar.cancelBooking.mockResolvedValue({});
    render(<EasyBookings />);
    expect(await screen.findByRole('button', { name: 'Keep the booking' })).toHaveAttribute('data-variant', 'default');
    expect(screen.getByText('Ibrahim Mansour gets an email about it. This can’t be undone.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel it: the customer asked' }));
    expect(mockCalendar.cancelBooking).toHaveBeenCalledWith(2, '', 'customer');
    await waitFor(() => expect(screen.getByRole('heading', { name: 'The booking of Ibrahim Mansour is cancelled.' })).toBeInTheDocument());
    expect(screen.queryByRole('button', { name: 'Undo' })).toBeNull();
  });

  it('only shows a colleague’s booking to somebody who may not change it', async () => {
    mockSearch = 'booking=2&step=cancel';
    mockCalendar.bookings.mockImplementation(async ({ from: start }: { from: string }) => [booking(2, { profile_id: 9, starts_at: new Date(Date.parse(start) + 1000).toISOString() })]);
    render(<EasyBookings />);
    expect(await screen.findByRole('link', { name: 'Call Ibrahim Mansour' })).toHaveAttribute('href', 'tel:+962790000000');
    expect(screen.queryByRole('button', { name: 'They came' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Cancel/ })).toBeNull();
  });
});
