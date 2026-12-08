/**
 * @jest-environment node
 *
 * WHIT-1523: a request made while the app restarts waits for it instead of
 * failing, against a real socket.
 */
import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';

type FetchBackend = typeof import('@/lib/fetch-backend').fetchBackend;

let server: Server | null = null;
let fetchBackend: FetchBackend;

beforeEach(() => {
  // The module remembers since when the backend is down.
  jest.resetModules();
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  fetchBackend = (require('@/lib/fetch-backend') as { fetchBackend: FetchBackend }).fetchBackend;
});

afterEach(async () => {
  await new Promise<void>((resolve) => (server ? server.close(() => resolve()) : resolve()));
  server = null;
});

/** A port nothing listens on yet. */
async function freePort(): Promise<number> {
  const probe = createServer();
  await new Promise<void>((resolve) => probe.listen(0, '127.0.0.1', resolve));
  const { port } = probe.address() as AddressInfo;
  await new Promise<void>((resolve) => probe.close(() => resolve()));
  return port;
}

describe('fetchBackend', () => {
  it('waits for a restarting backend and delivers a POST once, with its body', async () => {
    const port = await freePort();
    const bodies: string[] = [];
    setTimeout(() => {
      server = createServer((req, res) => {
        let body = '';
        req.on('data', (chunk) => (body += chunk));
        req.on('end', () => {
          bodies.push(body);
          res.end('ok');
        });
      }).listen(port, '127.0.0.1');
    }, 1200);

    const response = await fetchBackend(`http://127.0.0.1:${port}/x`, { method: 'POST', body: new TextEncoder().encode('{"a":1}').buffer });

    expect(await response.text()).toBe('ok');
    expect(bodies).toEqual(['{"a":1}']);
  });

  it('fails when the backend stays down, and the next request does not wait again', async () => {
    const url = `http://127.0.0.1:${await freePort()}/x`;
    await expect(fetchBackend(url, {}, undefined, 700)).rejects.toThrow('fetch failed');

    const started = Date.now();
    await expect(fetchBackend(url, {}, undefined, 700)).rejects.toThrow('fetch failed');
    expect(Date.now() - started).toBeLessThan(400);
  });

  it('never sends a request again once it was connected', async () => {
    const port = await freePort();
    let received = 0;
    server = createServer((req) => {
      received++;
      req.socket.destroy();
    });
    await new Promise<void>((resolve) => server?.listen(port, '127.0.0.1', resolve));

    await expect(fetchBackend(`http://127.0.0.1:${port}/x`, { method: 'POST', body: 'a' })).rejects.toThrow('fetch failed');
    expect(received).toBe(1);
  });

  it('stops waiting when the person is gone', async () => {
    const gone = new AbortController();
    gone.abort();
    const started = Date.now();
    await expect(fetchBackend(`http://127.0.0.1:${await freePort()}/x`, {}, gone.signal)).rejects.toThrow('fetch failed');
    expect(Date.now() - started).toBeLessThan(400);
  });
});
