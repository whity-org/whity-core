import { serviceWorkerSource } from '@/lib/pwa/shared';
import { reportsIn } from '@/app/csp-report/route';

describe('PR F: Web PWA XSS, cache poisoning & proxy hardening (#2657, #2676, #2677)', () => {
  it('escapes </script> in PWA offlinePage inline script and sets CSP header (#2657)', () => {
    const sw = serviceWorkerSource({
      version: 'abc123',
      cacheStatic: true,
      name: {
        en: 'Safe',
        ar: '</script><script>alert(1)</script>',
      },
      themeColor: '#0961bb',
    });

    expect(() => new Function('self', 'caches', 'fetch', sw)).not.toThrow();
    expect(sw).toContain(".replace(/</g, '\\\\u003c')");
    expect(sw).toContain('Content-Security-Policy');
    expect(sw).toContain('X-Content-Type-Options');
  });

  it('handles null csp-report and null body fields without crashing (#2677)', () => {
    expect(reportsIn({ 'csp-report': null })).toEqual([]);
    expect(reportsIn([{ type: 'csp-violation', body: null }])).toEqual([]);
    expect(reportsIn({ 'csp-report': [] })).toEqual([]);
    expect(reportsIn({ 'csp-report': { 'violated-directive': 'script-src' } })).toHaveLength(1);
  });
});
