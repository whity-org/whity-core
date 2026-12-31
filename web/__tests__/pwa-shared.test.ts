/**
 * @jest-environment node
 */
import {
  buildManifest,
  installName,
  isCurrentWorker,
  killSwitchWorkerSource,
  manifestLang,
  serviceWorkerSource,
  workerVersion,
  type AppInstall,
} from '@/lib/pwa/shared';
import { offlineSkin } from '@/lib/pwa/offline-skin';
import { brandColour, parseSkin, parseTokens } from '@/lib/skin';
import compiled from '../../tests/fixtures/skin/compiled.json';

const install: AppInstall = {
  state: 'on',
  siteName: 'Whity',
  themeColor: '#0961bb',
  logoSquareUrl: null,
  version: 'abc123',
};

describe('the web app manifest (#1733)', () => {
  it("takes the chosen theme's colour when none was set by hand (WHIT-2264)", () => {
    const theme = parseTokens({ light: { primary: '#0B6E74' } });
    expect(brandColour(null, theme)).toBe('#0b6e74');
    expect(brandColour('#B74C05', theme)).toBe('#b74c05');
    expect(brandColour(null, parseTokens(null))).toBeNull();
  });

  it('installs standalone with the brand colour and maskable icons', () => {
    const m = buildManifest(install, 'en');
    expect(m).toMatchObject({ name: 'Whity', display: 'standalone', start_url: '/', scope: '/', theme_color: '#0961bb', lang: 'en', dir: 'ltr' });
    const icons = m.icons as Array<{ purpose: string; sizes: string; src: string }>;
    expect(icons.filter((i) => i.purpose === 'maskable').map((i) => i.sizes)).toEqual(['192x192', '512x512']);
    expect(icons.every((i) => i.src.endsWith('?v=abc123'))).toBe(true);
  });

  it("opens on the look's own page colour, and on white without one (WHIT-2271)", () => {
    expect(buildManifest(install, 'en').background_color).toBe('#ffffff');
    expect(buildManifest({ ...install, background: '#faf6ef' }, 'en').background_color).toBe('#faf6ef');
  });

  it('installs under the Arabic name, right to left, in Arabic', () => {
    expect(buildManifest(install, 'ar')).toMatchObject({ name: 'وايتي', short_name: 'وايتي', lang: 'ar', dir: 'rtl' });
  });

  it('keeps a workspace name as the workspace wrote it', () => {
    expect(installName('Example Bakery', 'ar')).toBe('Example Bakery');
    expect(buildManifest({ ...install, siteName: 'Example Bakery', themeColor: '#b74c05' }, 'en')).toMatchObject({
      name: 'Example Bakery',
      theme_color: '#b74c05',
    });
  });

  it('reads only Arabic as Arabic', () => {
    expect(manifestLang('ar')).toBe('ar');
    expect(manifestLang('ar-JO')).toBe('ar');
    expect(manifestLang('en')).toBe('en');
    expect(manifestLang(null)).toBe('en');
    expect(manifestLang('fr')).toBe('en');
  });
});

type Listener = (event: unknown) => void;

/** Runs a worker's source against a fake `self`, returning its listeners. */
function loadWorker(source: string, network: (req: Request) => Promise<Response>) {
  const listeners: Record<string, Listener> = {};
  const stored = new Map<string, Response>();
  const address = (req: Request | string) => (typeof req === 'string' ? new URL(req, 'https://app.whity.dev').href : req.url);
  const cache = {
    match: async (req: Request | string) => stored.get(address(req))?.clone(),
    put: async (req: Request | string, res: Response) => void stored.set(address(req), res),
  };
  const self = {
    location: { origin: 'https://app.whity.dev' },
    addEventListener: (type: string, fn: Listener) => (listeners[type] = fn),
    skipWaiting: jest.fn(),
    clients: { claim: jest.fn() },
    registration: { unregister: jest.fn(async () => true) },
  };
  const caches = {
    open: async () => cache,
    keys: async () => ['whity-static-old', 'someone-else'],
    delete: jest.fn(async () => true),
  };
  new Function('self', 'caches', 'fetch', source)(self, caches, network);

  const fetchEvent = async (url: string, mode: RequestMode = 'cors') => {
    let responded: Promise<Response> | undefined;
    const request = new Request(url);
    Object.defineProperty(request, 'mode', { value: mode });
    listeners.fetch({ request, respondWith: (p: Promise<Response>) => (responded = p) });
    return responded;
  };

  return { listeners, stored, self, caches, fetchEvent };
}

describe('the service worker (#1733)', () => {
  const source = serviceWorkerSource({ version: 'v1', cacheStatic: true, name: { en: 'Whity', ar: 'وايتي' }, themeColor: '#0961bb' });

  it('never answers an API request, so nothing per account is ever stored', async () => {
    const network = jest.fn(async () => new Response('{"me":"amal"}'));
    const w = loadWorker(source, network);
    expect(await w.fetchEvent('https://app.whity.dev/api/v1/auth/me')).toBeUndefined();
    expect(await w.fetchEvent('https://app.whity.dev/api/v1/branding/asset/1/logo.png')).toBeUndefined();
    expect(w.stored.size).toBe(0);
  });

  it('serves pages from the network and never stores them', async () => {
    const w = loadWorker(source, async () => new Response('<html>signed in</html>'));
    const res = await w.fetchEvent('https://app.whity.dev/dashboard', 'navigate');
    expect(await res?.text()).toBe('<html>signed in</html>');
    expect(w.stored.size).toBe(0);
  });

  it('shows the offline page when a page cannot be reached', async () => {
    const w = loadWorker(source, async () => {
      throw new TypeError('offline');
    });
    const res = await w.fetchEvent('https://app.whity.dev/dashboard', 'navigate');
    expect(res?.status).toBe(503);
    const html = (await res?.text()) ?? '';
    expect(html).toContain('You are offline');
    expect(html).toContain('أنت غير متصل بالإنترنت');
  });

  it('keeps hashed build files, and only those', async () => {
    const sameOrigin = () => {
      const res = new Response('js');
      Object.defineProperty(res, 'type', { value: 'basic' });
      return res;
    };
    const w = loadWorker(source, async () => sameOrigin());
    await w.fetchEvent('https://app.whity.dev/_next/static/chunks/app.js');
    expect([...w.stored.keys()]).toEqual(['https://app.whity.dev/_next/static/chunks/app.js']);
    expect(await w.fetchEvent('https://app.whity.dev/favicon.ico')).toBeUndefined();
  });

  it('wears a theme chosen without a skin, and stays plain without either (WHIT-2271)', async () => {
    expect(offlineSkin(null, parseTokens(null))).toBeNull();
    const theme = offlineSkin(null, parseTokens({ light: { primary: '#c8f03c', 'primary-foreground': '#0c1f1c', background: '#f4f7ee' }, dark: {}, vars: { 'wy-radius-control': '0px' } }));
    expect(theme).toMatchObject({ logo: null, art: null, files: [] });
    const w = loadWorker(serviceWorkerSource({ version: 'v1', cacheStatic: false, name: { en: 'Northwind', ar: 'نورثويند' }, themeColor: '#c8f03c', skin: theme }), async () => {
      throw new TypeError('offline');
    });
    const html = (await (await w.fetchEvent('https://app.whity.dev/', 'navigate'))?.text()) ?? '';
    expect(html).toContain('--bg:#f4f7ee;');
    expect(html).toContain('--brand:#c8f03c;--on:#0c1f1c;');
    expect(html).toContain('--control:0px');
    expect(html).toContain('<span data-l="en">Northwind</span>');
    expect(html).not.toContain('undefined');
  });

  it('writes a dark label on a light main colour (WHIT-2271)', async () => {
    const w = loadWorker(serviceWorkerSource({ version: 'v1', cacheStatic: false, name: { en: 'Northwind', ar: 'نورثويند' }, themeColor: '#c8f03c', labelColor: '#171717' }), async () => {
      throw new TypeError('offline');
    });
    expect(await (await w.fetchEvent('https://app.whity.dev/', 'navigate'))?.text()).toContain('background:#c8f03c;color:#171717;');
  });

  it('escapes the workspace name on the offline page', async () => {
    const hostile = serviceWorkerSource({ version: 'v1', cacheStatic: false, name: { en: '<img src=x onerror=alert(1)>', ar: 'x' }, themeColor: '#0961bb' });
    const w = loadWorker(hostile, async () => {
      throw new TypeError('offline');
    });
    const html = (await (await w.fetchEvent('https://app.whity.dev/', 'navigate'))?.text()) ?? '';
    expect(html).not.toContain('<img src=x');
    expect(html).toContain('&lt;img src=x');
  });

  it('waits for the reader before swapping in a new version', () => {
    const w = loadWorker(source, async () => new Response(''));
    w.listeners.install({});
    expect(w.self.skipWaiting).not.toHaveBeenCalled();
    w.listeners.message({ data: { type: 'SKIP_WAITING' } });
    expect(w.self.skipWaiting).toHaveBeenCalled();
  });

  it('says which build it serves, and the page tells its own build from another (WHIT-1622)', () => {
    const w = loadWorker(serviceWorkerSource({ version: workerVersion('abc123', 'brand9'), cacheStatic: false, name: { en: 'Whity', ar: 'وايتي' }, themeColor: '#0961bb' }), async () => new Response(''));
    const port = { postMessage: jest.fn() };
    w.listeners.message({ data: { type: 'VERSION' }, ports: [port] });
    expect(port.postMessage).toHaveBeenCalledWith({ version: 'abc123-brand9' });
    expect(w.self.skipWaiting).not.toHaveBeenCalled();

    expect(isCurrentWorker('abc123-brand9', 'abc123')).toBe(true);
    expect(isCurrentWorker('abc999-brand9', 'abc123')).toBe(false);
    expect(isCurrentWorker('abc1234-brand9', 'abc123')).toBe(false);
    expect(isCurrentWorker(null, 'abc123')).toBe(false);
    expect(isCurrentWorker('dev-brand9', null)).toBe(false);
  });
});

describe('the switched-off worker (#1733)', () => {
  it('clears only the app’s caches and unregisters itself', async () => {
    const w = loadWorker(killSwitchWorkerSource(), async () => new Response(''));
    let done: Promise<unknown> = Promise.resolve();
    w.listeners.activate({ waitUntil: (p: Promise<unknown>) => (done = p) });
    await done;
    expect(w.caches.delete).toHaveBeenCalledWith('whity-static-old');
    expect(w.caches.delete).not.toHaveBeenCalledWith('someone-else');
    expect(w.self.registration.unregister).toHaveBeenCalled();
    expect(w.listeners.fetch).toBeUndefined();
  });
});

describe('the offline page in a skin (WHIT-1754)', () => {
  const comet = offlineSkin(parseSkin(compiled.comet.payload), parseTokens(compiled.comet))!;
  const source = serviceWorkerSource({ version: 'v1', cacheStatic: true, name: { en: 'Comet Juniors', ar: 'كوميت للناشئين' }, themeColor: '#ff5a1f', skin: comet });
  const at = (file: string) => `https://app.whity.dev${file}`;

  it('wears the brand in its own colours, font and drawing, in both languages', async () => {
    const w = loadWorker(source, async () => {
      throw new TypeError('offline');
    });
    const res = await w.fetchEvent('https://app.whity.dev/dashboard', 'navigate');
    const html = (await res?.text()) ?? '';
    expect(html).toContain('--brand:#ff5a1f;--on:#171717;');
    expect(html).toContain('"skin-lalezar"');
    expect(html).toContain('كوميت للناشئين</span>');
    expect(html).toContain('src="/api/v1/skins/comet.juniors/error.svg?v=1.0.0"');
    expect(html).not.toContain('undefined');
    expect(html).not.toContain('class="mark"');
    expect(res?.headers.get('Content-Security-Policy')).toContain("img-src 'self'; font-src 'self'");
  });

  it('keeps the files that page shows, and no other, and one that fails stops nothing', async () => {
    const network = jest.fn(async (req: Request | string) => {
      if (String(req).includes('empty.svg')) throw new TypeError('gone');
      return new Response('file');
    });
    const w = loadWorker(source, network as never);
    let done: Promise<unknown> = Promise.resolve();
    w.listeners.install({ waitUntil: (p: Promise<unknown>) => (done = p) });
    await done;
    expect([...w.stored.keys()]).toEqual(comet.files.filter((file) => !file.includes('empty.svg')).map(at));
    expect(comet.files.some((file) => file.includes('cover'))).toBe(false);
    expect(await w.fetchEvent(at('/api/v1/skins/comet.juniors/cover.svg?v=1.0.0'))).toBeUndefined();
  });

  it('shows a kept file only when the network is gone', async () => {
    let online = true;
    const w = loadWorker(source, async () => {
      if (!online) throw new TypeError('offline');
      return new Response('new');
    });
    const font = comet.files.find((file) => file.endsWith('latin.woff2?v=1.0.0'))!;
    w.stored.set(at(font), new Response('kept'));
    expect(await (await w.fetchEvent(at(font)))?.text()).toBe('new');
    online = false;
    expect(await (await w.fetchEvent(at(font)))?.text()).toBe('kept');
  });

  it('gives a button its own corners when the skin sets them apart', () => {
    const tokens = { ...parseTokens(compiled.comet), vars: { 'wy-radius-control': '6px', 'wy-radius-card': '6px', 'wy-buttons-radius-control': '22px' } };
    expect(offlineSkin(parseSkin(compiled.comet.payload), tokens)!.css).toContain('--control:22px;--corner:6px');
  });

  it('keeps the logo of each language, and the page has both to choose from', async () => {
    const file = (name: string) => `/api/v1/skins/comet.juniors/${name}.svg?v=1`;
    const logo = { light: file('logo'), dark: file('logo-dark'), ar: { light: file('logo-ar'), dark: null } };
    const skin = offlineSkin(parseSkin({ ...compiled.comet.payload, brand: { ...compiled.comet.payload.brand, logo } }), parseTokens(compiled.comet))!;
    expect(skin.files).toEqual(expect.arrayContaining([file('logo'), file('logo-dark'), file('logo-ar')]));
    const w = loadWorker(serviceWorkerSource({ version: 'v1', cacheStatic: true, name: { en: 'Comet Juniors', ar: 'كوميت للناشئين' }, themeColor: '#ff5a1f', skin }), async () => {
      throw new TypeError('offline');
    });
    const html = (await (await w.fetchEvent(at('/dashboard'), 'navigate'))?.text()) ?? '';
    expect(html).toContain(`<picture data-l="en"><source media="(prefers-color-scheme:dark)" srcset="${file('logo-dark')}"><img src="${file('logo')}" alt=""></picture>`);
    expect(html).toContain(`<picture data-l="ar" hidden><img src="${file('logo-ar')}" alt=""></picture>`);
  });

  it('names an Arabic icon in the Arabic manifest only, and only when the skin has one', () => {
    const install = { state: 'on' as const, siteName: 'Comet Juniors', themeColor: '#ff5a1f', logoSquareUrl: '/m.svg', version: 'v1' };
    const icon = (lang: 'en' | 'ar', more = {}) => (buildManifest({ ...install, ...more }, lang).icons as { src: string }[])[0].src;
    expect(icon('ar', { arabicLogoSquareUrl: '/m-ar.svg' })).toBe('/app-icon/192?v=v1&lang=ar');
    expect(icon('en', { arabicLogoSquareUrl: '/m-ar.svg' })).toBe('/app-icon/192?v=v1');
    expect(icon('ar')).toBe('/app-icon/192?v=v1');
  });

  it('without a skin there is nothing to keep and the page is what it was', () => {
    expect(offlineSkin(null, parseTokens(null))).toBeNull();
    expect(installName('Comet Juniors', 'ar', 'كوميت للناشئين')).toBe('كوميت للناشئين');
    expect(installName('Comet Juniors', 'en', 'كوميت للناشئين')).toBe('Comet Juniors');
  });
});
