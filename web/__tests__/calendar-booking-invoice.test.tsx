/**
 * Make invoice on a booking (WHIT-1449, AP.26, MO.1): shown on a booking
 * going ahead to someone with invoices:write; it asks the server once and
 * says what happened to the deposit; the invoice's number and state show
 * afterwards. Someone without invoices:write sees no button.
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { InvoiceSection } from '@/components/calendar/booking-invoice';
import type { CalendarBooking } from '@/lib/calendar/api';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () =>
  jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient)
);
const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({
  useToast: () => ({ addToast: mockToast, toasts: [], removeToast: () => {} }),
}));

function respond(status: number, body: unknown) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: async () => body });
}

const booking = {
  id: 9,
  customer: { name: 'Awss Haddad' },
  status: 'confirmed',
  currency: 'JOD',
  deposit: { amount_minor: 3125, currency: 'JOD', state: 'applied', paid_at: '2026-11-15T04:00:00Z', refunded_at: null, refunded_by: null, refund_ref: null },
} as unknown as CalendarBooking;

describe('Make invoice on a booking', () => {
  beforeEach(() => {
    mockApiClient.mockReset();
    mockToast.mockReset();
  });

  it('makes the invoice once and says the deposit counts when it is issued', async () => {
    const sent: string[] = [];
    mockApiClient.mockImplementation((url: string) => {
      sent.push(url);
      return respond(201, { data: { invoice: { id: 51, number: null, status: 'draft' }, repeated: false, deposit: 'when_issued' } });
    });
    render(<InvoiceSection booking={booking} canInvoice />);

    fireEvent.click(screen.getByTestId('booking-make-invoice'));
    await waitFor(() => expect(sent).toEqual(['/api/v1/calendar/bookings/9/invoice']));
    await waitFor(() => expect(mockToast).toHaveBeenCalledWith('Invoice drafted. The deposit is recorded and counts as paid when you issue it.', 'success'));
    expect(screen.getByTestId('booking-invoice-state')).toHaveTextContent('Draft');
  });

  it('shows the invoice it already has, and no button without invoices:write', () => {
    render(<InvoiceSection booking={{ ...booking, invoice: { id: 51, number: 'INV-2026-0007', status: 'partly_paid' } } as CalendarBooking} canInvoice={false} />);
    expect(screen.getByTestId('booking-invoice')).toHaveTextContent('INV-2026-0007');
    expect(screen.getByTestId('booking-invoice-state')).toHaveTextContent('Partly paid');
    expect(screen.queryByTestId('booking-make-invoice')).toBeNull();
    // WHIT-1536: the invoice is one press away, whoever is looking.
    expect(screen.getByTestId('booking-open-invoice')).toHaveAttribute('href', '/money/invoices/51');
  });

  it('shows nothing on a booking that is not going ahead, or to someone who can’t invoice', () => {
    const { container, rerender } = render(<InvoiceSection booking={{ ...booking, status: 'cancelled' } as CalendarBooking} canInvoice />);
    expect(container).toBeEmptyDOMElement();
    rerender(<InvoiceSection booking={booking} canInvoice={false} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('asks whether it is someone already in Contacts before adding a second', async () => {
    const sent: unknown[] = [];
    mockApiClient.mockImplementation((_url: string, init?: { body?: string }) => {
      const body = JSON.parse(init?.body ?? '{}');
      sent.push(body);
      return body.contact_id === undefined
        ? respond(409, { error: 'x', details: { code: 'contact_exists', contacts: [{ id: 43, name: 'Example C.', phone_end: '0001', same_phone: true }] } })
        : respond(201, { data: { invoice: { id: 52, number: null, status: 'draft' }, repeated: false, deposit: 'none' } });
    });
    render(<InvoiceSection booking={booking} canInvoice />);
    fireEvent.click(screen.getByTestId('booking-make-invoice'));
    const dialog = await screen.findByTestId('same-person-dialog');
    expect(dialog).toHaveTextContent('Is this Awss Haddad?');
    expect(dialog).toHaveTextContent('0001');
    expect(mockToast).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTestId('same-person-43'));
    await waitFor(() => expect(mockToast).toHaveBeenCalledWith('Invoice drafted.', 'success'));
    expect(sent).toEqual([{}, { contact_id: 43 }]);
    expect(screen.queryByTestId('same-person-dialog')).toBeNull();
  });

  it('says plainly why it was refused', async () => {
    mockApiClient.mockImplementation(() =>
      respond(409, { error: 'This booking is in USD and your books are in JOD.', details: { code: 'other_currency', currency: 'USD', books_currency: 'JOD' } })
    );
    render(<InvoiceSection booking={booking} canInvoice />);
    fireEvent.click(screen.getByTestId('booking-make-invoice'));
    await waitFor(() =>
      expect(mockToast).toHaveBeenCalledWith(
        'This booking isn’t in your books’ currency. Invoices in other currencies come later, so make this one by hand.',
        'error'
      )
    );
    expect(mockToast).not.toHaveBeenCalledWith('That time was just taken. Pick another time.', 'error');
  });
});
