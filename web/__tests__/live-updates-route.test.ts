/**
 * @jest-environment node
 *
 * `/api/live-updates` (design section 47 §4, WHIT-1495): the listening token stays on
 * this server, and anything but an open line tells the browser to keep polling.
 */
import { GET } from '@/app/api/live-updates/route';

const realFetch = global.fetch;
const calls: { url: string; headers: Headers }[] = [];
let api: () => Response;
let hub: () => Response;

beforeEach(() => {
  calls.length = 0;
  api = () => Response.json({ data: { token: 'listen-token', topics: ['/t/1/people/7', '/t/1/customers'] } });
  hub = () => new Response('data: {"chat":4,"kind":"message"}\n\n', { headers: { 'Content-Type': 'text/event-stream' } });
  global.fetch = jest.fn(async (url: string, init: RequestInit) => {
    calls.push({ url: String(url), headers: new Headers(init.headers) });
    return String(url).includes('/.well-known/mercure') ? hub() : api();
  }) as unknown as typeof fetch;
});
afterAll(() => {
  global.fetch = realFetch;
});

const ask = () => GET(new Request('http://whity.test/api/live-updates', { headers: { cookie: 'session=abc' } }));

it('asks as the reader, listens with the token, and passes on only the events', async () => {
  const response = await ask();
  expect(response.status).toBe(200);
  expect(response.headers.get('content-type')).toBe('text/event-stream');
  expect(await response.text()).toContain('"chat":4');

  expect(calls[0].url).toMatch(/\/api\/v1\/chat\/live$/);
  expect(calls[0].headers.get('cookie')).toBe('session=abc');
  expect(new URL(calls[1].url).searchParams.getAll('match')).toEqual(['/t/1/people/7', '/t/1/customers']);
  expect(calls[1].headers.get('authorization')).toBe('Bearer listen-token');
  // The hub never gets the session, and the reader never gets the token.
  expect(calls[1].headers.get('cookie')).toBeNull();
  expect(JSON.stringify([...response.headers])).not.toContain('listen-token');
});

it.each([
  [401, 401],
  [403, 403],
  [500, 503],
  [404, 503],
])('answers %i from the API with %i, and opens nothing', async (from, to) => {
  api = () => new Response(null, { status: from });
  expect((await ask()).status).toBe(to);
  expect(calls).toHaveLength(1);
});

it('answers 503 when there is no hub, or something else is at its address', async () => {
  hub = () => new Response('Not found', { status: 404 });
  expect((await ask()).status).toBe(503);
  hub = () => new Response('<html>', { headers: { 'Content-Type': 'text/html' } });
  expect((await ask()).status).toBe(503);
  hub = () => {
    throw new TypeError('fetch failed');
  };
  expect((await ask()).status).toBe(503);
});

it('closes the line, here and at the hub, once the reader may not come in any more', async () => {
  let closed = false;
  const say = (text: string) => new TextEncoder().encode(text);
  hub = () =>
    new Response(
      new ReadableStream({
        start(events) {
          events.enqueue(say('data: {"chat":4,"kind":"message"}\n\n'));
          // In two pieces, as a network may deliver it.
          events.enqueue(say('id: 1\ndata: {"access":'));
          events.enqueue(say('"ended"}\n\n'));
          events.enqueue(say('data: {"chat":5,"kind":"message"}\n\n'));
        },
        cancel() {
          closed = true;
        },
      }),
      { headers: { 'Content-Type': 'text/event-stream' } }
    );
  const text = await (await ask()).text();
  expect(text).toContain('"chat":4');
  expect(text).not.toContain('"chat":5');
  await new Promise((done) => setTimeout(done, 20));
  expect(closed).toBe(true);
});
