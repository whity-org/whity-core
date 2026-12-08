/**
 * @jest-environment node
 *
 * `/odata/v1/...` on the web tier forwards the data feed to the backend
 * (WHIT-1470). It forwards the feed key and the scheme the client used, never
 * the browser's cookies, and only the feed's own shapes.
 */

const BACKEND = 'http://backend.test';

jest.mock('@/lib/backend-url', () => ({
  backendUrl: () => BACKEND,
}));

import { GET } from '@/app/odata/v1/[[...path]]/route';
import { isFeedSubpath } from '@/lib/forward-feed';

const originalFetch = global.fetch;
afterEach(() => {
  global.fetch = originalFetch;
});

function capture(response: Response) {
  const calls: { url: string; init: RequestInit }[] = [];
  global.fetch = jest.fn(async (url: string | URL | Request, init?: RequestInit) => {
    calls.push({ url: String(url), init: init ?? {} });
    return response;
  }) as typeof fetch;
  return calls;
}

describe('/odata/v1 proxy', () => {
  it('forwards the key, the query and the scheme, and drops cookies', async () => {
    const calls = capture(new Response('{"value":[]}', { status: 200, headers: { 'content-type': 'application/json', 'set-cookie': 'x=1' } }));

    const response = await GET(
      new Request("https://web.test/odata/v1/Invoices?$filter=status%20eq%20'paid'", {
        headers: { Authorization: 'Basic a2V5Ondmaw==', Cookie: 'access_token=session', 'User-Agent': 'PowerBI' },
      }),
      { params: Promise.resolve({ path: ['Invoices'] }) },
    );

    expect(calls).toHaveLength(1);
    expect(decodeURIComponent(calls[0].url)).toBe(`${BACKEND}/odata/v1/Invoices?$filter=status eq 'paid'`);
    const headers = new Headers(calls[0].init.headers);
    expect(headers.get('authorization')).toBe('Basic a2V5Ondmaw==');
    expect(headers.get('cookie')).toBeNull();
    expect(headers.get('user-agent')).toBe('PowerBI');
    expect(headers.get('x-forwarded-proto')).toBe('https');
    expect(response.status).toBe(200);
    expect(response.headers.get('set-cookie')).toBeNull();
  });

  it('serves the service document at /odata/v1 and refuses other shapes', async () => {
    const calls = capture(new Response('{}', { status: 200 }));
    await GET(new Request('https://web.test/odata/v1'), { params: Promise.resolve({}) });
    expect(calls[0].url).toBe(`${BACKEND}/odata/v1/`);

    const refused = await GET(new Request('https://web.test/odata/v1/../api/me'), { params: Promise.resolve({ path: ['..', 'api', 'me'] }) });
    expect(refused.status).toBe(404);
    expect(calls).toHaveLength(1);
  });

  it('knows the feed shapes', () => {
    expect(isFeedSubpath([])).toBe(true);
    expect(isFeedSubpath(['$metadata'])).toBe(true);
    expect(isFeedSubpath(['InvoiceLines'])).toBe(true);
    expect(isFeedSubpath(['Invoices', '$count'])).toBe(true);
    expect(isFeedSubpath(['invoices'])).toBe(false);
    expect(isFeedSubpath(['Invoices', 'x'])).toBe(false);
  });
});
