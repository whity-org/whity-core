/**
 * @jest-environment node
 *
 * A call made with an API key (WHIT-1497) goes through the `/api` proxy as the
 * key alone, never beside the browser's session, and says which scheme the
 * client used, because keys work over HTTPS only.
 */
jest.mock('@/lib/backend-url', () => ({ backendUrl: () => 'http://backend.test' }));
jest.mock('next/headers', () => ({
  cookies: jest.fn(async () => ({ getAll: () => [{ name: 'access_token', value: 'session' }] })),
}));

import { GET } from '@/app/api/[...path]/route';

async function forwarded(headers: Record<string, string>): Promise<Headers> {
  let sent = new Headers();
  global.fetch = jest.fn(async (_url: unknown, init?: RequestInit) => {
    sent = new Headers(init?.headers);
    return new Response('{}', { status: 200 });
  }) as unknown as typeof fetch;
  await GET(new Request('https://web.test/api/v1/contacts', { headers }));
  return sent;
}

describe('/api proxy with an API key', () => {
  const realFetch = global.fetch;
  afterEach(() => {
    global.fetch = realFetch;
  });

  it('forwards the key without the session, and the scheme', async () => {
    const sent = await forwarded({
      Authorization: 'Bearer wak_abc',
      Cookie: 'access_token=session',
      'Idempotency-Key': 'order-17',
      'X-Forwarded-Proto': 'http',
    });
    expect(sent.get('authorization')).toBe('Bearer wak_abc');
    expect(sent.get('cookie')).toBeNull();
    expect(sent.get('idempotency-key')).toBe('order-17');
    expect(sent.get('x-forwarded-proto')).toBe('https');
  });

  it('keeps the session for every other call', async () => {
    const sent = await forwarded({ Authorization: 'Bearer eyJ', Cookie: 'access_token=session' });
    expect(sent.get('cookie')).toBe('access_token=session');
  });
});
