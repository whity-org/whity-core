/**
 * Sales orders' one filter (WHIT-1823): a single row of tabs, the state chosen
 * from one button and kept in the address, and shown as a chip with a cross.
 */
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const replace = jest.fn();
let mockAddress = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace }),
  useSearchParams: () => new URLSearchParams(mockAddress),
  usePathname: () => '/sales/orders',
}));
let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), loading: false }),
}));
const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a) } }));

import SalesOrdersPage from '@/app/(protected)/sales/orders/page';
import { DEALS_READ } from '@/lib/crm/api';
import { SALES_ORDERS_READ } from '@/lib/sales/api';

async function show() {
  await act(async () => {
    render(<SalesOrdersPage />);
  });
}
const asked = () => GET.mock.calls.filter(([path]) => path === '/api/v1/sales/orders').at(-1)?.[1].params.query;

beforeEach(() => {
  replace.mockReset();
  GET.mockReset();
  GET.mockResolvedValue({ data: { data: [] }, error: undefined, response: new Response(null, { status: 200 }) });
  mockAddress = '';
  permissions = [SALES_ORDERS_READ, DEALS_READ];
});

it('has one row of tabs, and keeps the state chosen in the address', async () => {
  await show();
  expect(screen.getAllByRole('tablist')).toHaveLength(1);
  expect(asked()).not.toHaveProperty('status');

  await userEvent.click(screen.getByRole('button', { name: 'State: All orders' }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Partly delivered' }));
  expect(replace).toHaveBeenCalledWith('/sales/orders?status=partly_delivered', { scroll: false });
});

it('opens with the state the address names, and its cross shows every order again', async () => {
  mockAddress = 'status=delivered';
  await show();
  expect(asked()).toMatchObject({ status: 'delivered' });
  expect(screen.getByRole('button', { name: 'State: Delivered' })).toBeInTheDocument();

  await userEvent.click(screen.getByRole('button', { name: 'Show all orders' }));
  expect(replace).toHaveBeenCalledWith('/sales/orders', { scroll: false });
});

it('shows every order for a state it does not know', async () => {
  mockAddress = 'status=nonsense';
  await show();
  expect(asked()).not.toHaveProperty('status');
});

it('says so to someone who may not see sales orders', async () => {
  permissions = [];
  await show();
  expect(screen.getByText(/You don’t have access to sales orders/)).toBeInTheDocument();
});

it('says which branches the orders cover, to someone who works with some', async () => {
  GET.mockResolvedValue({ data: { data: [], covers: [{ id: 71, name: 'North shop' }] }, error: undefined, response: new Response(null, { status: 200 }) });
  await show();
  expect(screen.getByTestId('covers-note')).toHaveTextContent('North shop');
});
