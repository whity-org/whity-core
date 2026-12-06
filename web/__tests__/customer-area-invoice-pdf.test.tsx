/**
 * An invoice in the customer area (WHIT-1542): the customer downloads the PDF
 * of their own invoice, as the workspace printed it, and is told in plain
 * words when it could not be made.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  usePathname: () => '/@example-bakery/bills/invoices/81',
  useRouter: () => ({ replace: jest.fn(), push: jest.fn() }),
}));
jest.mock('@/lib/customer-area', () => ({
  ...jest.requireActual('@/lib/customer-area'),
  useCustomerArea: () => ({
    handle: 'example-bakery',
    reload: jest.fn(),
    phase: { kind: 'ready', area: { workspace: { name: 'Example Bakery', handle: 'example-bakery' }, me: { name: 'Ahmad Khalil' } } },
  }),
}));

jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en' }),
}));

const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: jest.fn() },
}));

import CustomerInvoice from '@/app/w/[handle]/bills/invoices/[id]/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const invoice = {
  id: 81,
  kind: 'invoice',
  number: 'INV-0081',
  status: 'issued',
  date: '2026-12-01',
  due_date: '2026-12-31',
  overdue: false,
  currency: 'JOD',
  subtotal_minor: 100000,
  tax_minor: 16000,
  total_minor: 116000,
  paid_minor: 0,
  due_minor: 116000,
  prices_include_tax: false,
  how_to_pay: { en: 'CliQ to example-bakery', ar: '' },
  lines: [{ description: 'Wedding cake', quantity: '1', unit_price_minor: 100000, discount_bp: 0, total_minor: 116000 }],
};

const open = async () => {
  const params = Promise.resolve({ id: '81' });
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <CustomerInvoice params={params} />
      </Suspense>,
    );
  });
};

beforeEach(() => {
  GET.mockReset();
  URL.createObjectURL = jest.fn(() => 'blob:pdf');
  URL.revokeObjectURL = jest.fn();
});

it('downloads the PDF of their own invoice', async () => {
  const click = jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
  GET.mockImplementation((path: string) =>
    Promise.resolve(path.endsWith('/pdf') ? ok(new Blob(['%PDF-1.4'], { type: 'application/pdf' })) : ok({ data: invoice })),
  );
  await open();

  await act(async () => {
    fireEvent.click(await screen.findByTestId('customer-invoice-pdf'));
  });

  await waitFor(() => expect(click).toHaveBeenCalled());
  const call = GET.mock.calls.find(([path]) => String(path).endsWith('/pdf')) as [string, { params: { path: { handle: string; id: number } }; parseAs: string }];
  expect(call[0]).toBe('/api/v1/customer-area/{handle}/bills/invoices/{id}/pdf');
  expect(call[1].params.path).toEqual({ handle: 'example-bakery', id: 81 });
  expect(call[1].parseAs).toBe('blob');
  click.mockRestore();
});

it('says so in plain words when the PDF could not be made', async () => {
  GET.mockImplementation((path: string) => Promise.resolve(path.endsWith('/pdf') ? ok(undefined, 503) : ok({ data: invoice })));
  await open();

  await act(async () => {
    fireEvent.click(await screen.findByTestId('customer-invoice-pdf'));
  });

  expect(await screen.findByRole('alert')).toHaveTextContent('The PDF could not be made just now');
});
