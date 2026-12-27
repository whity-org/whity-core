/**
 * @jest-environment node
 *
 * Characterization tests for the typed API client (WC-168).
 *
 * These pin the auth behavior the legacy `lib/api-client.ts` wrapper had (deleted in WHIT-1046) —
 * `credentials: 'include'`, the X-Requested-With CSRF header (WC-160), and the
 * 401 → silent-refresh → single-retry flow — onto the openapi-fetch based
 * typed client, so the migration cannot regress auth or introduce refresh
 * loops. They run in the node environment because openapi-fetch builds real
 * `Request` objects (jsdom provides none).
 */

import {
  createApiClient,
  latestErrorReference,
  requestWith,
  SESSION_EXPIRED_EVENT,
  WORKSPACE_NEEDED_EVENT,
} from '@/lib/api/client';

/** Build a JSON Response the way the backend shapes it. */
function jsonResponse(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

/** A fetch mock that replays a scripted sequence of responses. */
function scriptedFetch(...responses: Response[]) {
  const calls: Request[] = [];
  const fn = jest.fn(async (request: Request): Promise<Response> => {
    calls.push(request.clone());
    const next = responses.shift();
    if (next === undefined) {
      throw new Error('scriptedFetch: no response scripted for this call');
    }
    return next;
  });
  return { fn, calls };
}

const BASE = 'http://backend.test';

function client(fetchImpl: (request: Request) => Promise<Response>) {
  return createApiClient({ baseUrl: BASE, fetch: fetchImpl });
}

describe('typed api client — request shaping', () => {
  it('sends credentials:include and the CSRF header on every request', async () => {
    const { fn, calls } = scriptedFetch(jsonResponse(200, { data: [] }));

    const result = await client(fn).GET('/api/v1/users');

    expect(fn).toHaveBeenCalledTimes(1);
    expect(calls[0].url).toBe(`${BASE}/api/v1/users`);
    expect(calls[0].method).toBe('GET');
    expect(calls[0].credentials).toBe('include');
    expect(calls[0].headers.get('X-Requested-With')).toBe('XMLHttpRequest');
    expect(result.data).toEqual({ data: [] });
  });

  it('lets caller-supplied headers win on clash (legacy behavior)', async () => {
    const { fn, calls } = scriptedFetch(jsonResponse(200, { data: [] }));

    await client(fn).GET('/api/v1/users', {
      headers: { 'X-Requested-With': 'CustomValue' },
    });

    expect(calls[0].headers.get('X-Requested-With')).toBe('CustomValue');
  });
});

describe('typed api client — 401 silent refresh', () => {
  it('refreshes once on 401 and retries the original request', async () => {
    const { fn, calls } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(200, { message: 'refreshed' }),
      jsonResponse(200, { data: [] })
    );

    const result = await client(fn).GET('/api/v1/users');

    expect(fn).toHaveBeenCalledTimes(3);

    // Second call is the refresh: POST /api/v1/auth/refresh with credentials
    // and the CSRF header (the backend rejects auth POSTs without it).
    expect(calls[1].url).toBe(`${BASE}/api/v1/auth/refresh`);
    expect(calls[1].method).toBe('POST');
    expect(calls[1].credentials).toBe('include');
    expect(calls[1].headers.get('X-Requested-With')).toBe('XMLHttpRequest');

    // Third call replays the original request exactly.
    expect(calls[2].url).toBe(`${BASE}/api/v1/users`);
    expect(calls[2].method).toBe('GET');
    expect(calls[2].credentials).toBe('include');
    expect(calls[2].headers.get('X-Requested-With')).toBe('XMLHttpRequest');

    // The caller sees the retry's payload, not the 401.
    expect(result.response.status).toBe(200);
    expect(result.data).toEqual({ data: [] });
  });

  it('returns the original 401 when the refresh fails — no retry', async () => {
    const { fn } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(401, { error: 'refresh denied' })
    );

    const result = await client(fn).GET('/api/v1/users');

    expect(fn).toHaveBeenCalledTimes(2);
    expect(result.response.status).toBe(401);
    expect(result.error).toEqual({ error: 'Authentication required' });
  });

  it('returns the original 401 when the refresh request throws', async () => {
    let call = 0;
    const fn = jest.fn(async (): Promise<Response> => {
      call += 1;
      if (call === 1) {
        return jsonResponse(401, { error: 'Authentication required' });
      }
      throw new Error('network down');
    });

    const result = await client(fn).GET('/api/v1/users');

    // The original call, the refresh, and its one retry after no reply (WHIT-1686).
    expect(fn).toHaveBeenCalledTimes(3);
    expect(result.response.status).toBe(401);
  });

  it('does not refresh again when the retry also returns 401 (no loop)', async () => {
    const { fn } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(200, { message: 'refreshed' }),
      jsonResponse(401, { error: 'still unauthorized' })
    );

    const result = await client(fn).GET('/api/v1/users');

    // Exactly three calls: original, refresh, retry. A loop would make more.
    expect(fn).toHaveBeenCalledTimes(3);
    expect(result.response.status).toBe(401);
  });

  it('preserves the method, body and content type on the retried request', async () => {
    const { fn, calls } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(200, { message: 'refreshed' }),
      jsonResponse(201, {
        data: { ids: [7], count: 1 },
      })
    );

    const body = {
      granteeType: 'role' as const,
      granteeId: 3,
      permissions: ['ous:read'],
      ouId: null,
    };
    const result = await client(fn).POST('/api/v1/delegations', { body });

    expect(fn).toHaveBeenCalledTimes(3);
    expect(calls[2].method).toBe('POST');
    expect(calls[2].headers.get('Content-Type')).toContain('application/json');
    expect(JSON.parse(await calls[2].text())).toEqual(body);
    expect(result.response.status).toBe(201);
    expect(result.data?.data.count).toBe(1);
  });

  it('does not attempt a refresh on non-401 errors', async () => {
    const { fn } = scriptedFetch(
      jsonResponse(403, { error: 'Insufficient permissions' })
    );

    const result = await client(fn).GET('/api/v1/delegations');

    expect(fn).toHaveBeenCalledTimes(1);
    expect(result.response.status).toBe(403);
    expect(result.error).toEqual({ error: 'Insufficient permissions' });
  });
});

/** WHIT-1759: a wrong code sent twice used up two of the person's tries. */
describe('a 401 about what was sent, with an old session present', () => {
  const wrongCode = () =>
    new Response(JSON.stringify({ error: 'That code is not right' }), {
      status: 401,
      headers: { 'Content-Type': 'application/json', 'X-Auth-Refusal': 'credentials' },
    });

  it('sends a wrong email code exactly once', async () => {
    // A refresh would succeed, so only the header stops the second send.
    const { fn, calls } = scriptedFetch(wrongCode(), jsonResponse(200, {}), wrongCode());

    const result = await client(fn).POST('/api/v1/auth/email-code/verify', {
      body: { challenge: 'c1', code: '000000' },
    });

    expect(calls.map((c) => new URL(c.url).pathname)).toEqual(['/api/v1/auth/email-code/verify']);
    expect(result.response.status).toBe(401);
  });

  it('does the same for a path the spec cannot name', async () => {
    const { fn } = scriptedFetch(wrongCode(), jsonResponse(200, {}), wrongCode());

    const response = await requestWith(fn, '/api/v1/plugins/notes/unlock', { method: 'POST' });

    expect(fn).toHaveBeenCalledTimes(1);
    expect(response.status).toBe(401);
  });

  it('still renews an expired session first, then sends the wrong password once', async () => {
    const { fn, calls } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(200, {}),
      wrongCode()
    );

    const result = await client(fn).PATCH('/api/v1/me', { body: { current_password: 'x' } });

    expect(calls).toHaveLength(3);
    expect(result.response.status).toBe(401);
  });
});

describe('typed api client — module surface', () => {
  it('exports a ready-to-use singleton for app code', async () => {
    const mod = await import('@/lib/api/client');
    expect(typeof mod.api.GET).toBe('function');
    expect(typeof mod.api.POST).toBe('function');
    expect(typeof mod.api.PATCH).toBe('function');
    expect(typeof mod.api.DELETE).toBe('function');
  });
});

/**
 * Saying, once, that the session is over.
 *
 * `AuthGate` redirects on a null user but evaluates only at MOUNT, so a token
 * that expired mid-visit left a fully-rendered shell where every request 401'd
 * — and the sidebar, which turns its own failed fetch into an empty list,
 * showed no navigation at all. The product looked featureless rather than
 * signed out, which is exactly how it was reported.
 *
 * The second test is the one that matters more. Signing somebody out because
 * their laptop lost Wi-Fi for a moment would be a worse bug than the one being
 * fixed, and it is the kind that only shows up on bad networks — so the
 * distinction between "the server REFUSED the refresh" and "the refresh never
 * arrived" is pinned rather than trusted.
 */
describe('typed api client — a refused refresh ends the session', () => {
  // This suite runs in the NODE environment (see the file docblock: openapi-fetch
  // needs real `Request` objects, which jsdom does not provide), so there is no
  // `window` to dispatch on. An `EventTarget` is exactly the contract
  // `announceSessionExpired` uses — addEventListener / dispatchEvent — so
  // standing one up here exercises the real path rather than a stub of it.
  //
  // It also means the production guard is under test: without the window this
  // installs, `typeof window === 'undefined'` must make the announcement a
  // no-op instead of a crash, which is what keeps this module importable during
  // SSR.
  beforeAll(() => {
    (globalThis as unknown as { window: EventTarget }).window = new EventTarget();
  });

  afterAll(() => {
    delete (globalThis as unknown as { window?: EventTarget }).window;
  });

  const listen = () => {
    const seen = jest.fn();
    window.addEventListener(SESSION_EXPIRED_EVENT, seen);
    return {
      seen,
      stop: () => window.removeEventListener(SESSION_EXPIRED_EVENT, seen),
    };
  };

  it('announces the expiry when the refresh is refused', async () => {
    const { seen, stop } = listen();
    const { fn } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(401, { error: 'refresh denied' })
    );

    await client(fn).GET('/api/v1/users');

    expect(seen).toHaveBeenCalledTimes(1);
    stop();
  });

  it('announces that a workspace is needed only when the server says so (WHIT-1994)', async () => {
    const seen = jest.fn();
    window.addEventListener(WORKSPACE_NEEDED_EVENT, seen);
    const { fn } = scriptedFetch(
      jsonResponse(409, { error: 'Taken' }),
      new Response('{}', { status: 409, headers: { 'X-Whity-Workspace-Needed': '1' } })
    );

    await requestWith(fn, '/api/v1/acme/items');
    expect(seen).not.toHaveBeenCalled();

    const answer = await requestWith(fn, '/api/v1/acme/items');
    expect(answer.status).toBe(409);
    expect(seen).toHaveBeenCalledTimes(1);
    window.removeEventListener(WORKSPACE_NEEDED_EVENT, seen);
  });

  it('stays silent when the refresh never reaches the server', async () => {
    // A dropped connection says nothing about whether the session is valid.
    const { seen, stop } = listen();
    let call = 0;
    const fn = jest.fn(async (): Promise<Response> => {
      call += 1;
      if (call === 1) {
        return jsonResponse(401, { error: 'Authentication required' });
      }
      throw new Error('network down');
    });

    await client(fn).GET('/api/v1/users');

    expect(seen).not.toHaveBeenCalled();
    stop();
  });

  it('stays silent when the refresh succeeds', async () => {
    // The ordinary path: a 15-minute token lapses, the refresh renews it, the
    // original request replays. Nobody should be signed out for that.
    const { seen, stop } = listen();
    const { fn } = scriptedFetch(
      jsonResponse(401, { error: 'Authentication required' }),
      jsonResponse(200, { ok: true }),
      jsonResponse(200, { data: [] })
    );

    await client(fn).GET('/api/v1/users');

    expect(seen).not.toHaveBeenCalled();
    stop();
  });

  it('says nothing on a non-401, where no refresh is attempted at all', async () => {
    const { seen, stop } = listen();
    const { fn } = scriptedFetch(jsonResponse(500, { error: 'boom' }));

    await client(fn).GET('/api/v1/users');

    expect(seen).not.toHaveBeenCalled();
    stop();
  });
});

describe('typed api client — the reference of the last server error', () => {
  it('keeps the X-Error-Reference of a 5xx for the error page', async () => {
    const failed = new Response('{}', {
      status: 500,
      headers: { 'X-Error-Reference': 'ERR-7F3A' },
    });
    const { fn } = scriptedFetch(failed);

    await client(fn).GET('/api/v1/users');

    expect(latestErrorReference()).toBe('ERR-7F3A');
  });
});

describe('apiFetch — the same rules for a URL the spec cannot name', () => {
  beforeAll(() => {
    (globalThis as unknown as { window: EventTarget }).window = new EventTarget();
  });

  afterAll(() => {
    delete (globalThis as unknown as { window?: EventTarget }).window;
  });

  it('sends the CSRF header and cookies, and returns the response', async () => {
    const { fn, calls } = scriptedFetch(jsonResponse(200, { data: [1] }));

    const response = await requestWith(fn, '/api/v1/plugins/notes/items?page=2');

    expect(calls[0].url).toBe('http://localhost/api/v1/plugins/notes/items?page=2');
    expect(calls[0].credentials).toBe('include');
    expect(calls[0].headers.get('X-Requested-With')).toBe('XMLHttpRequest');
    expect(await response.json()).toEqual({ data: [1] });
  });

  it('sends nothing to an address with a dot step, however it is written', async () => {
    const { fn, calls } = scriptedFetch(jsonResponse(200, { data: [] }));

    for (const step of ['..', '%2e%2e', '.%2E', '.', '.\t.']) {
      const response = await requestWith(fn, `/api/v1/x/notes/${step}/${step}/items`, { method: 'POST' });
      expect(response.status).toBe(400);
    }
    expect((await requestWith(fn, '/api/v1/x/notes\\..\\items')).status).toBe(400);
    expect(calls).toHaveLength(0);

    // Dots inside a step, or in the query, are ordinary text.
    expect((await requestWith(fn, '/api/v1/files/v1.2..final.pdf?from=../a')).status).toBe(200);
  });

  it('refreshes once on a 401 and replays the body', async () => {
    const { fn, calls } = scriptedFetch(
      jsonResponse(401, {}),
      jsonResponse(200, {}),
      jsonResponse(201, { id: 3 })
    );

    const response = await requestWith(fn, '/api/v1/plugins/notes/items', {
      method: 'POST',
      body: JSON.stringify({ title: 'Flour order' }),
      headers: { 'Content-Type': 'application/json' },
    });

    expect(response.status).toBe(201);
    expect(calls[1].url).toBe('http://localhost/api/v1/auth/refresh');
    expect(await calls[2].text()).toBe(JSON.stringify({ title: 'Flour order' }));
  });

  it('never refreshes for a sign-in route', async () => {
    const { fn } = scriptedFetch(jsonResponse(401, { error: 'Wrong password' }));

    const response = await requestWith(fn, '/api/v1/login', { method: 'POST', body: '{}' });

    expect(response.status).toBe(401);
    expect(fn).toHaveBeenCalledTimes(1);
  });

  it('announces a refused refresh', async () => {
    const seen = jest.fn();
    window.addEventListener(SESSION_EXPIRED_EVENT, seen);
    const { fn } = scriptedFetch(jsonResponse(401, {}), jsonResponse(401, {}));

    const response = await requestWith(fn, '/api/v1/plugins/notes/items');

    expect(response.status).toBe(401);
    expect(seen).toHaveBeenCalledTimes(1);
    window.removeEventListener(SESSION_EXPIRED_EVENT, seen);
  });
});

describe('typed api client — the payment wall', () => {
  const replace = jest.fn();
  beforeAll(() => {
    const target = new EventTarget() as EventTarget & { location: { pathname: string; replace: jest.Mock } };
    target.location = { pathname: '/dashboard', replace };
    (globalThis as unknown as { window: unknown }).window = target;
  });

  afterAll(() => {
    delete (globalThis as unknown as { window?: unknown }).window;
  });

  // Runs first: the redirect happens once per page load.
  it('a refused workspace switch stays on the page, for the switcher to explain (2026-11-22)', async () => {
    const { fn } = scriptedFetch(jsonResponse(402, { error: 'Payment Required' }));
    const api = client(fn);

    const result = await api.POST('/api/v1/auth/switch-tenant', { body: { tenant_id: 2 } });

    expect(result.response.status).toBe(402);
    expect(replace).not.toHaveBeenCalled();
  });

  it('sends a walled workspace to Billing once, however many calls come back 402', async () => {
    const { fn } = scriptedFetch(jsonResponse(402, {}), jsonResponse(402, {}));
    const api = client(fn);

    const [first, second] = await Promise.all([api.GET('/api/v1/users'), api.GET('/api/v1/roles')]);

    expect(first.response.status).toBe(402);
    expect(second.response.status).toBe(402);
    expect(replace).toHaveBeenCalledTimes(1);
    expect(replace).toHaveBeenCalledWith('/billing');
  });
});
