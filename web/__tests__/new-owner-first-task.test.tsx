/**
 * WHIT-1915: what stopped a new owner on the way to a first invoice or item:
 * no customer to choose, and a name field that spoke English.
 */

import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

let mayWrite = true;
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: () => mayWrite, loading: false }) }));

const mockCreate = jest.fn();
jest.mock('@/lib/contacts/api', () => ({
  ...jest.requireActual('@/lib/contacts/api'),
  contactsApi: { list: jest.fn(async () => ({ data: [] })), create: (...a: unknown[]) => mockCreate(...a) },
  customFieldsApi: { list: jest.fn(async () => []) },
}));

const AR: Record<string, string> = { 'localizedName.arabic': 'العربية', 'localizedName.english': 'الإنجليزية', 'localizedName.empty': 'فارغ' };
let arabic = false;
jest.mock('@whity/features/i18n', () => {
  const actual = jest.requireActual('@whity/features/i18n');
  return { ...actual, useTranslation: () => (key: string, fallback: string) => (arabic && AR[key]) || fallback };
});

import { AddFirstContact } from '@/components/contacts/add-first-contact';
import { BilingualInput } from '@/components/bilingual-input';

beforeEach(() => {
  jest.clearAllMocks();
  mayWrite = true;
  arabic = false;
});

describe('the first customer or supplier', () => {
  it('is added on the spot, and the form around it is not sent', async () => {
    mockCreate.mockResolvedValue({ id: 9, name: 'Example Mill' });
    const onAdded = jest.fn();
    const outer = jest.fn((e: React.FormEvent) => e.preventDefault());
    render(
      <form onSubmit={outer}>
        <AddFirstContact as="supplier" onAdded={onAdded} />
      </form>
    );

    fireEvent.click(screen.getByRole('button', { name: 'Add a supplier' }));
    const dialog = await screen.findByTestId('contact-form');
    fireEvent.change(dialog.querySelector('#contact-name')!, { target: { value: 'Example Mill' } });
    fireEvent.submit(dialog.querySelector('form')!);

    await waitFor(() => expect(onAdded).toHaveBeenCalledWith({ id: 9, name: 'Example Mill' }));
    expect(mockCreate).toHaveBeenCalledWith(expect.objectContaining({ name: 'Example Mill', is_supplier: true, is_customer: false }));
    expect(outer).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByTestId('contact-form')).toBeNull());
  });

  it('is not offered to someone who may not add contacts', () => {
    mayWrite = false;
    render(<AddFirstContact as="customer" onAdded={jest.fn()} />);
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByText(/Ask someone who keeps contacts/)).toBeInTheDocument();
  });
});

describe('a name in two languages', () => {
  it('speaks the reader’s language, and marks only its title as needed', () => {
    arabic = true;
    const { container } = render(<BilingualInput id="item-name" label="الاسم" value={{}} onChange={jest.fn()} required />);
    expect(screen.getByLabelText('العربية')).toBeInTheDocument();
    expect(screen.getByLabelText('الإنجليزية')).toBeInTheDocument();
    expect(screen.getAllByText('فارغ')).toHaveLength(2);
    expect(container.textContent).not.toMatch(/Arabic|English|Empty/);
    expect(container.textContent?.match(/\*/g)).toHaveLength(1);
  });
});
