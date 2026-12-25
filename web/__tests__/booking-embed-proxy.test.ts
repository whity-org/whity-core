/**
 * @jest-environment node
 *
 * WHIT-1445 (design section 39 §9.1, AP.24): `/book/{workspace}/embed` is the
 * one page another site may frame, and only the sites the workspace listed
 * under Your website. The list comes from the backend; anything that isn't a
 * list of https origins, or a backend that can't answer, frames nowhere.
 */
import { NextRequest } from 'next/server';
import { proxy } from '@/proxy';
import { cleanAncestors, embedWorkspace, EMBED_KEEP_MS, EMBED_TTL_MS, resetEmbedPolicyCache } from '@/lib/booking/embed-policy';
import { resetHiddenIdsCache } from '@/lib/routes/hidden-cache';
import nextConfig from '@/next.config';

const realFetch = global.fetch;

function backend(frameAncestors: unknown, ok = true) {
  global.fetch = jest.fn(async (url: string | URL) => {
    if (String(url).includes('/api/v1/public/booking/')) {
      return { ok, status: ok ? 200 : 500, json: async () => ({ data: { frame_ancestors: frameAncestors } }) };
    }
    return { ok: true, status: 200, json: async () => ({ data: { nav: [], settings: [] } }) };
  }) as unknown as typeof fetch;
}

describe('the booking widget page', () => {
  beforeEach(() => {
    resetHiddenIdsCache();
    resetEmbedPolicyCache();
  });
  afterAll(() => {
    global.fetch = realFetch;
  });

  it('knows its address and nothing else', () => {
    expect(embedWorkspace('/book/example-bakery/embed')).toBe('example-bakery');
    expect(embedWorkspace('/book/example-bakery')).toBeNull();
    expect(embedWorkspace('/book/Example-Bakery/embed')).toBe('example-bakery');
    expect(embedWorkspace('/book/%65xample-bakery/embed')).toBe('example-bakery');
    expect(embedWorkspace('/book/example_bakery/embed')).toBeNull();
    expect(embedWorkspace('/book/example-bakery/embed/x')).toBeNull();
  });

  it('keeps only https origins', () => {
    expect(cleanAncestors("'none'")).toBe("'none'");
    expect(cleanAncestors('https://example-bakery.com https://shop.example-bakery.com:8443')).toBe('https://example-bakery.com https://shop.example-bakery.com:8443');
    for (const bad of ['*', 'https://*.example.com', 'http://example.com', "https://example.com 'unsafe-inline'", 'https://example.com/x', '', null, 42]) {
      expect(cleanAncestors(bad)).toBe("'none'");
    }
  });

  it('is framed only by the listed sites', async () => {
    backend('https://example-bakery.com');
    const response = await proxy(new NextRequest(new URL('/book/example-bakery/embed', 'http://whity.test')));
    expect(response.headers.get('Content-Security-Policy')).toBe('frame-ancestors https://example-bakery.com');
  });

  it('has the same list however its address is written, and nobody for a name no workspace can have', async () => {
    backend('https://example-bakery.com');
    const policy = async (path: string) => (await proxy(new NextRequest(new URL(path, 'http://whity.test')))).headers.get('Content-Security-Policy');
    for (const path of ['/book/Example-Bakery/embed', '/book/%65xample-bakery/embed', '/book/EXAMPLE-BAKERY/embed/']) {
      expect(await policy(path)).toBe('frame-ancestors https://example-bakery.com');
    }
    for (const path of ['/book/example_bakery/embed', '/book/-/embed', '/book/%E0%A4%A/embed', '/book/a%2Fb/embed']) {
      expect(await policy(path)).toBe("frame-ancestors 'none'");
    }
  });

  it('is framed by nobody when the backend fails or sends something odd', async () => {
    backend('https://example-bakery.com', false);
    expect((await proxy(new NextRequest(new URL('/book/a-bakery/embed', 'http://whity.test')))).headers.get('Content-Security-Policy')).toBe("frame-ancestors 'none'");
    backend('*');
    expect((await proxy(new NextRequest(new URL('/book/b-bakery/embed', 'http://whity.test')))).headers.get('Content-Security-Policy')).toBe("frame-ancestors 'none'");
  });

  it("asks the backend with the visitor's own address", async () => {
    process.env.TRUSTED_PROXY_HOPS = '1';
    try {
      backend('https://example-bakery.com');
      await proxy(new NextRequest(new URL('/book/example-bakery/embed', 'http://whity.test'), { headers: { 'x-forwarded-for': '203.0.113.7' } }));
      const call = (global.fetch as jest.Mock).mock.calls.find(([url]) => String(url).includes('/public/booking/'));
      expect(new Headers(call?.[1]?.headers).get('x-whity-client-ip')).toBe('203.0.113.7');
    } finally {
      delete process.env.TRUSTED_PROXY_HOPS;
    }
  });

  it('keeps the last good list for a while when the backend refuses, and never keeps the refusal', async () => {
    const policy = async () => (await proxy(new NextRequest(new URL('/book/example-bakery/embed', 'http://whity.test')))).headers.get('Content-Security-Policy');
    const clock = jest.spyOn(Date, 'now');
    const start = 1_800_000_000_000;
    try {
      clock.mockReturnValue(start);
      backend(null, false);
      expect(await policy()).toBe("frame-ancestors 'none'");
      backend('https://example-bakery.com');
      expect(await policy()).toBe('frame-ancestors https://example-bakery.com');

      backend(null, false);
      clock.mockReturnValue(start + EMBED_TTL_MS + 1);
      expect(await policy()).toBe('frame-ancestors https://example-bakery.com');
      clock.mockReturnValue(start + EMBED_KEEP_MS + 1);
      expect(await policy()).toBe("frame-ancestors 'none'");
    } finally {
      clock.mockRestore();
    }
  });

  it('leaves every other page to the static headers', async () => {
    backend('https://example-bakery.com');
    const response = await proxy(new NextRequest(new URL('/book/example-bakery', 'http://whity.test')));
    expect(response.headers.get('Content-Security-Policy')).toBeNull();
    const rules = await nextConfig.headers!();
    const main = rules.find((r) => r.headers.some((h) => h.key === 'X-Frame-Options'));
    const embed = rules.find((r) => r.source === '/book/:workspace/embed');
    expect(main?.source).toContain('book/[^/]+/embed');
    expect(embed?.headers.some((h) => h.key === 'X-Frame-Options' || h.key === 'Content-Security-Policy')).toBe(false);
  });
});
