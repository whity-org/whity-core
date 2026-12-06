/**
 * WHIT-1534: when an invitation to a customer's account is refused, the
 * server's reason comes through, so the contact page can say why in the
 * reader's language and link to where it is fixed.
 */

const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn(), POST: (...a: unknown[]) => POST(...a), PATCH: jest.fn() },
}));

import { ContactRequestError, contactsApi } from '@/lib/contacts/api';

describe('contactsApi.invite refusals (WHIT-1534)', () => {
  it('carries the server’s reason and words', async () => {
    POST.mockResolvedValue({
      data: undefined,
      error: { error: 'Choose the role customers get in Settings › Sign-up first.', details: { reason: 'no_customer_role' } },
      response: new Response(null, { status: 409 }),
    });

    const refused = await contactsApi.invite(61).catch((e: unknown) => e);
    expect(refused).toBeInstanceOf(ContactRequestError);
    expect((refused as ContactRequestError).status).toBe(409);
    expect((refused as ContactRequestError).reason).toBe('no_customer_role');
    expect((refused as ContactRequestError).serverMessage).toBe('Choose the role customers get in Settings › Sign-up first.');
  });

  it('has no reason when the server gave none', async () => {
    POST.mockResolvedValue({ data: undefined, error: { error: 'Failed' }, response: new Response(null, { status: 500 }) });

    const refused = await contactsApi.invite(61).catch((e: unknown) => e);
    expect((refused as ContactRequestError).reason).toBeNull();
  });
});
