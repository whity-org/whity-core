/**
 * Plugin web extensions (`@whity/plugin-sdk/web`): a plugin's own React screen,
 * compiled into this app from the plugin's `web/` folder.
 *
 * Pinned from four sides:
 *   1. the contract: `defineWebExtension` refuses a malformed extension, and
 *      the relative-path rule `navigate()` and `href()` follow;
 *   2. the build step: it finds `plugins/<P>/web/whity-web-extension.tsx`, and
 *      the checked-in registrations match this repository's plugins;
 *   3. behaviour: the DemoCatalog extension renders at its feature, owns the
 *      addresses under it, and gets the host through `useWhityHost()`;
 *   4. the boundary: the registrations are a client module the shell renders
 *      (#964), and an extension imports nothing from this app.
 */

import React from 'react';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, realpathSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { act, render, screen, waitFor } from '@testing-library/react';
import {
  defineWebExtension,
  resolveExtensionHref,
  ScreenLayout,
  useWhityHost,
  type WebExtensionScreenProps,
} from '@whity/plugin-sdk/web';
import type { PluginFeature } from '@/lib/plugin-features';
import { DisplayPreferencesContextProvider, type DisplayPreferencesValue } from '@whity/ui/display-preferences';
import { ThemeModeProvider } from '@/lib/theme-mode-context';

let params: Record<string, string | string[]> = {};
let pathname = '/admin/x/demo-catalog';
let search = '';
const push = jest.fn();
const notFound = jest.fn(() => {
  throw new Error('NEXT_NOT_FOUND');
});
jest.mock('next/navigation', () => ({
  useParams: () => params,
  usePathname: () => pathname,
  useSearchParams: () => new URLSearchParams(search),
  useRouter: () => ({ push, replace: jest.fn() }),
  notFound: () => notFound(),
}));

let features: PluginFeature[] = [];
jest.mock('@/lib/plugin-features-context', () => ({
  usePluginFeatures: () => ({ features, isLoading: false }),
}));

const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn() },
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'rtl' }) }));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ user: { id: 7, email: 'amro@example.com', display_name: 'Amro Saleh', role: 'admin', tenant_id: 3 } }),
}));
jest.mock('@/lib/capabilities-context', () => ({
  useCapabilitiesContext: () => ({ has: (permission: string) => permission === 'demo_catalog:view', hasPermission: () => false }),
}));

import PluginFeaturePage from '@/app/(protected)/admin/x/[featureId]/page';
import PluginRecordPage from '@/app/(protected)/admin/x/[featureId]/[recordId]/page';
import PluginExtensionDeepPage from '@/app/(protected)/admin/x/[featureId]/[recordId]/[...rest]/page';
import { PluginWebExtensionRegistrations, COMPILED_WEB_EXTENSIONS } from '@/lib/generated/plugin-web-extensions';
import {
  extensionPath,
  isWebExtensionScreen,
  pluginAssetHref,
  pluginAssetsPath,
  registerWebExtension,
} from '@/lib/plugin-web-extensions';
import { unregisterPluginScreen } from '@/lib/plugin-ui-registry';
import { execFileSync } from 'node:child_process';

/** The build step, run as the build runs it (an ES module Jest does not load). */
const SCRIPT = path.join(__dirname, '..', 'scripts', 'plugin-web-extensions.mjs');
function runGenerator(...args: string[]): string {
  return execFileSync(process.execPath, [SCRIPT, ...args], { encoding: 'utf8' });
}

function feature(overrides: Partial<PluginFeature>): PluginFeature {
  return {
    id: 'demo-catalog',
    plugin: 'DemoCatalog',
    label: 'Demo Catalog',
    icon: 'box',
    group: 'plugins',
    order: 30,
    screen: 'custom',
    resource: null,
    action: null,
    embed: null,
    requiredPermission: 'demo_catalog:view',
    capabilities: { canCreate: true, canEdit: true, canDelete: true },
    ...overrides,
  };
}

function json(body: unknown, status = 200): Response {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) } as unknown as Response;
}

beforeEach(() => {
  mockApiFetch.mockReset();
  mockApiFetch.mockResolvedValue(json({ data: [] }));
  push.mockReset();
  notFound.mockClear();
  features = [feature({})];
});

// ---------------------------------------------------------------------------
// 1. The contract
// ---------------------------------------------------------------------------

describe('defineWebExtension', () => {
  const Screen = () => null;

  it('accepts a plugin with screens keyed by feature id', () => {
    const extension = defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-questions': Screen } });
    expect(Object.keys(extension.screens)).toEqual(['learnco-questions']);
    expect(Object.isFrozen(extension.screens)).toBe(true);
  });

  it('refuses a missing plugin name, no screens, or an id that is not a feature id', () => {
    expect(() => defineWebExtension({ plugin: '', screens: { a: Screen } })).toThrow(/name the plugin/);
    expect(() => defineWebExtension({ plugin: 'Learnco', screens: {} })).toThrow(/at least one screen/);
    expect(() => defineWebExtension({ plugin: 'Learnco', screens: { 'Learnco Questions': Screen } })).toThrow(
      /not a feature id/
    );
  });

  it('refuses an easy screen without an ordinary one', () => {
    expect(() => defineWebExtension({ plugin: 'Learnco', screens: { a: Screen }, easyScreens: { b: Screen } })).toThrow(/no ordinary screen/);
  });
});

describe('defineWebExtension actions', () => {
  const Screen = () => null;
  const action = { id: 'new-exam', feature: 'learnco-exams', label: { en: 'New exam', ar: 'امتحان جديد' }, to: 'new' };

  it('keeps well-formed actions', () => {
    const extension = defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-exams': Screen }, actions: [action] });
    expect(extension.actions).toEqual([action]);
  });

  it('refuses an action without both languages, with a duplicate id, or without a feature id', () => {
    const make = (actions: unknown[]) => () =>
      defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-exams': Screen }, actions: actions as never });
    expect(make([{ ...action, label: { en: 'New exam' } }])).toThrow(/English and Arabic/);
    expect(make([action, action])).toThrow(/unique/);
    expect(make([{ ...action, feature: 'Learnco Exams' }])).toThrow(/feature id/);
  });
});

describe('resolveExtensionHref', () => {
  const base = '/admin/x/learnco-exams';

  it('hangs a relative path off the feature and leaves an app address alone', () => {
    expect(resolveExtensionHref(base, '12')).toBe('/admin/x/learnco-exams/12');
    expect(resolveExtensionHref(base, './12/print')).toBe('/admin/x/learnco-exams/12/print');
    expect(resolveExtensionHref(base, '')).toBe(base);
    expect(resolveExtensionHref(base, '/admin/x/learnco-banks')).toBe('/admin/x/learnco-banks');
    expect(resolveExtensionHref(base, '?course=12')).toBe('/admin/x/learnco-exams?course=12');
    // A query-only change stays on the page the screen is on.
    expect(resolveExtensionHref(base, '?tab=marks', '/admin/x/learnco-exams/12')).toBe('/admin/x/learnco-exams/12?tab=marks');
    expect(resolveExtensionHref(base, '?tab=marks', '/admin/x/learnco-banks/3')).toBe('/admin/x/learnco-exams?tab=marks');
    expect(resolveExtensionHref(base, '13', '/admin/x/learnco-exams/12')).toBe('/admin/x/learnco-exams/13');
  });
});

describe('plugin assets', () => {
  it('serves a plugin’s files under /plugin-assets/<Plugin>, and refuses to leave them', () => {
    const base = pluginAssetsPath('Learnco');
    expect(base).toBe('/plugin-assets/Learnco');
    expect(pluginAssetHref(base, 'scan/zbar.wasm')).toBe('/plugin-assets/Learnco/scan/zbar.wasm');
    expect(pluginAssetHref(base, '/fonts/a b.woff2')).toBe('/plugin-assets/Learnco/fonts/a%20b.woff2');
    expect(pluginAssetHref(base, './logo.svg')).toBe('/plugin-assets/Learnco/logo.svg');
    expect(() => pluginAssetHref(base, '../Other/secret.js')).toThrow(/leaves the plugin/);
  });
});

describe('extensionPath', () => {
  it('is the decoded segments after the feature, and empty elsewhere', () => {
    expect(extensionPath('/admin/x/learnco-exams', '/admin/x/learnco-exams')).toEqual([]);
    expect(extensionPath('/admin/x/learnco-exams/12/print', '/admin/x/learnco-exams')).toEqual(['12', 'print']);
    expect(extensionPath('/admin/x/learnco-exams/a%20b', '/admin/x/learnco-exams')).toEqual(['a b']);
    // A sibling feature whose id merely starts the same is not under this one.
    expect(extensionPath('/admin/x/learnco-exams-archive/1', '/admin/x/learnco-exams')).toEqual([]);
    expect(extensionPath(null, '/admin/x/learnco-exams')).toEqual([]);
  });
});

describe('registerWebExtension', () => {
  it('refuses two plugins claiming one feature id, naming both', () => {
    const Screen = () => null;
    registerWebExtension(defineWebExtension({ plugin: 'Alpha', screens: { 'shared-id': Screen } }));
    try {
      expect(() =>
        registerWebExtension(defineWebExtension({ plugin: 'Beta', screens: { 'shared-id': Screen } }))
      ).toThrow(/claimed by both Alpha and Beta/);
    } finally {
      unregisterPluginScreen('shared-id');
    }
  });
});

// ---------------------------------------------------------------------------
// 2. The build step
// ---------------------------------------------------------------------------

describe('the build step', () => {
  const made: string[] = [];
  afterAll(() => made.forEach((dir) => rmSync(dir, { recursive: true, force: true })));

  it('finds plugins/<P>/web/whity-web-extension.tsx and nothing else', () => {
    const root = mkdtempSync(path.join(tmpdir(), 'web-ext-'));
    made.push(root);
    const touch = (rel: string) => {
      mkdirSync(path.dirname(path.join(root, rel)), { recursive: true });
      writeFileSync(path.join(root, rel), 'export default {};');
    };
    touch('Learnco/web/whity-web-extension.tsx');
    touch('Acme/web/whity-web-extension.ts');
    touch('NoEntry/web/index.tsx');
    touch('PhpOnly/LearncoPlugin.php');
    touch('bad-name/web/whity-web-extension.tsx');

    expect(runGenerator('--list', root).trim().split('\n')).toEqual([
      'Acme\tplugins/Acme/web/whity-web-extension.ts',
      'Learnco\tplugins/Learnco/web/whity-web-extension.tsx',
    ]);
  });

  /** Run one of the script's exported helpers in a child node (Jest can't load the .mjs). */
  function runHelper(code: string): string {
    const specifier = JSON.stringify(pathToFileURL(SCRIPT).href);
    return execFileSync(process.execPath, ['--input-type=module', '-e', `import * as g from ${specifier};\n${code}`], {
      encoding: 'utf8',
    });
  }

  it('refuses a plugin web package that brings its own React, Next or @whity, or has no lockfile', () => {
    const root = mkdtempSync(path.join(tmpdir(), 'web-ext-pkg-'));
    made.push(root);
    const write = (rel: string, text: string) => {
      mkdirSync(path.dirname(path.join(root, rel)), { recursive: true });
      writeFileSync(path.join(root, rel), text);
    };
    write('Good/web/whity-web-extension.tsx', 'export default {};');
    write('Good/web/package.json', JSON.stringify({ dependencies: { 'pdfjs-dist': '^5.0.0' }, peerDependencies: { react: '*' } }));
    write('Good/web/package-lock.json', '{}');
    write('Bad/web/whity-web-extension.tsx', 'export default {};');
    write('Bad/web/package.json', JSON.stringify({ dependencies: { react: '^19.0.0', '@whity/ui': '*' } }));
    write('Plain/web/whity-web-extension.tsx', 'export default {};');

    const problems = JSON.parse(runHelper(`console.log(JSON.stringify(g.allWebPackageProblems(${JSON.stringify(root)})));`));
    expect(problems).toEqual([
      expect.stringContaining('plugins/Bad/web/package.json lists react in dependencies'),
      expect.stringContaining('lists @whity/ui in dependencies'),
      expect.stringContaining('plugins/Bad/web/package.json has no package-lock.json'),
    ]);
  });

  it('copies each plugin’s web/public to plugin-assets/<Plugin>, replacing the last copy', () => {
    const root = mkdtempSync(path.join(tmpdir(), 'web-ext-assets-'));
    made.push(root);
    const plugins = path.join(root, 'plugins');
    const out = path.join(root, 'out');
    mkdirSync(path.join(plugins, 'Learnco', 'web', 'public', 'scan'), { recursive: true });
    writeFileSync(path.join(plugins, 'Learnco', 'web', 'whity-web-extension.tsx'), 'export default {};');
    writeFileSync(path.join(plugins, 'Learnco', 'web', 'public', 'scan', 'zbar.wasm'), 'wasm');
    mkdirSync(path.join(out, 'Gone'), { recursive: true });
    writeFileSync(path.join(out, 'Gone', 'old.txt'), 'old');

    runHelper(`g.copyAssets(g.findExtensions(${JSON.stringify(plugins)}), ${JSON.stringify(plugins)}, ${JSON.stringify(out)});`);
    expect(readFileSync(path.join(out, 'Learnco', 'scan', 'zbar.wasm'), 'utf8')).toBe('wasm');
    expect(readdirSync(out)).toEqual(['Learnco']);
  });

  it('warns when a plugin’s web/.gitignore names files, whose styles Tailwind leaves out', () => {
    const root = mkdtempSync(path.join(tmpdir(), 'web-ext-ignored-'));
    made.push(root);
    for (const [plugin, ignored] of [['Built', '# made by the build\nnode_modules/\ndist/\n'], ['Plain', '/node_modules\n']]) {
      mkdirSync(path.join(root, plugin, 'web'), { recursive: true });
      writeFileSync(path.join(root, plugin, 'web', 'whity-web-extension.tsx'), 'export default {};');
      writeFileSync(path.join(root, plugin, 'web', '.gitignore'), ignored);
    }
    const plugins = JSON.stringify(root);
    expect(JSON.parse(runHelper(`console.log(JSON.stringify(g.ignoredFileWarnings(g.findExtensions(${plugins}), ${plugins})));`))).toEqual([
      expect.stringContaining('plugins/Built/web/.gitignore names dist/.'),
    ]);
  });

  // WHIT-1755: `@source "../../plugins/*/web"` looked right and matched nothing, and plugins/ is
  // ignored by git, which Tailwind obeys. Nothing failed: the screens just lost their styles.
  it('builds a class only a plugin uses into the stylesheet, although git ignores the plugin', () => {
    const REPO = path.join(__dirname, '..', '..');
    const root = realpathSync(mkdtempSync(path.join(tmpdir(), 'web-ext-css-')));
    made.push(root);
    for (const dir of ['.git', 'plugins/Acme/web', 'web/app', 'web/lib/generated']) mkdirSync(path.join(root, dir), { recursive: true });
    // This app's own stylesheet and ignore file, with a plugin dropped in as a product build does.
    for (const dir of ['node_modules', 'packages']) symlinkSync(path.join(REPO, dir), path.join(root, dir), 'junction');
    for (const file of ['web/app/globals.css', 'plugins/.gitignore']) copyFileSync(path.join(REPO, file), path.join(root, file));
    writeFileSync(
      path.join(root, 'plugins/Acme/web/whity-web-extension.tsx'),
      'export default () => <p className="[--only-in-a-plugin:1]" />;'
    );
    const css = runHelper(`
      import { readFileSync, writeFileSync } from 'node:fs';
      import { createRequire } from 'node:module';
      const root = ${JSON.stringify(root)};
      writeFileSync(root + '/web/lib/generated/plugin-web-extensions.css', g.renderSources(g.findExtensions(root + '/plugins')));
      const require = createRequire(${JSON.stringify(path.join(REPO, 'web', 'package.json'))});
      const from = root + '/web/app/globals.css';
      const tailwind = require('@tailwindcss/postcss');
      const postcss = createRequire(require.resolve('@tailwindcss/postcss'))('postcss');
      const built = await postcss([tailwind({ base: root + '/web' })]).process(readFileSync(from, 'utf8'), { from });
      process.stdout.write(built.css.includes('--only-in-a-plugin: 1') ? 'built' : 'missing');
    `);
    expect(css).toBe('built');
  }, 60_000);

  it('has its checked-in registrations in step with this repository’s plugins', () => {
    // --check exits non-zero (and execFileSync throws) when they differ.
    expect(() => runGenerator('--check')).not.toThrow();
    const checkedIn = readFileSync(path.join(__dirname, '..', 'lib', 'generated', 'plugin-web-extensions.tsx'), 'utf8');
    expect(checkedIn).toContain("import demoCatalogExtension from '../../../plugins/DemoCatalog/web/whity-web-extension';");
    expect(checkedIn).toContain("registerWebExtension(demoCatalogExtension, { folder: 'DemoCatalog' });");
    expect(COMPILED_WEB_EXTENSIONS).toContain('DemoCatalog');
  });
});

// ---------------------------------------------------------------------------
// 3. Behaviour
// ---------------------------------------------------------------------------

describe('the DemoCatalog extension in the host', () => {
  it('renders at its feature and lists through the host’s session', async () => {
    params = { featureId: 'demo-catalog' };
    pathname = '/admin/x/demo-catalog';
    render(
      <>
        <PluginWebExtensionRegistrations />
        <PluginFeaturePage />
      </>
    );

    expect(isWebExtensionScreen('demo-catalog')).toBe(true);
    await waitFor(() => expect(mockApiFetch).toHaveBeenCalledWith('/api/v1/demo-catalog/items'));
    expect(screen.queryByText('No screen registered')).toBeNull();
  });

  it('owns the record address under its feature: /admin/x/demo-catalog/12 opens item 12', async () => {
    params = { featureId: 'demo-catalog', recordId: '12' };
    pathname = '/admin/x/demo-catalog/12';
    mockApiFetch.mockResolvedValue(
      json({ data: { id: 12, name: 'Cake', description: null, status: 'active', createdAt: null, updatedAt: null } })
    );
    render(
      <>
        <PluginWebExtensionRegistrations />
        <PluginRecordPage />
      </>
    );

    await waitFor(() => expect(mockApiFetch).toHaveBeenCalledWith('/api/v1/demo-catalog/items/12'));
    expect(screen.queryByText('This feature provides its own screen')).toBeNull();
  });

  it('is not found deeper down for a feature no extension renders', () => {
    features = [
      feature({ id: 'acme-things', plugin: 'Acme', screen: 'crud', resource: { basePath: '/api/v1/acme/things', titleField: null } }),
    ];
    params = { featureId: 'acme-things', recordId: '1', rest: ['print'] };
    pathname = '/admin/x/acme-things/1/print';
    jest.spyOn(console, 'error').mockImplementation(() => undefined);

    expect(() => render(<PluginExtensionDeepPage />)).toThrow('NEXT_NOT_FOUND');
    expect(notFound).toHaveBeenCalled();
  });

  it('shows the easy screen at the same address in easy mode, and the ordinary one with whole=1', () => {
    let seen: ReturnType<typeof useWhityHost> | null = null;
    const Ordinary = () => {
      seen = useWhityHost();
      return <p>ordinary</p>;
    };
    registerWebExtension(defineWebExtension({ plugin: 'EasyProbe', screens: { 'easy-probe': Ordinary }, easyScreens: { 'easy-probe': () => <p>easy</p> } }));
    features = [feature({ id: 'easy-probe', plugin: 'EasyProbe' })];
    params = { featureId: 'easy-probe' };
    pathname = '/admin/x/easy-probe';
    window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
    const page = (preferences: Partial<DisplayPreferencesValue>) => {
      const value: DisplayPreferencesValue = { textSize: 'standard', showTechnicalDetails: false, animations: 'full', update: () => {}, ...preferences };
      return render(
        <ThemeModeProvider>
          <DisplayPreferencesContextProvider value={value}>
            <PluginFeaturePage />
          </DisplayPreferencesContextProvider>
        </ThemeModeProvider>
      ).unmount;
    };

    try {
      let unmount = page({ appMode: 'easy' });
      expect(screen.getByText('easy')).toBeInTheDocument();
      unmount();

      search = 'whole=1';
      unmount = page({ appMode: 'easy' });
      expect(screen.getByText('ordinary')).toBeInTheDocument();
      expect(seen!.easy).toBe(true);
      // Light and dark change at once, without a reload.
      act(() => seen!.theme.set('dark'));
      expect(seen!.theme).toMatchObject({ mode: 'dark', preference: 'dark' });
      expect(document.documentElement).toHaveClass('dark');
      unmount();

      search = '';
      page({ appMode: 'easy', appModeOwn: true });
      expect(screen.getByText('ordinary')).toBeInTheDocument();
      expect(seen!.easy).toBe(false);
    } finally {
      search = '';
      localStorage.clear();
      document.documentElement.classList.remove('dark');
      unregisterPluginScreen('easy-probe');
    }
  });

  it('gives a screen the person, language, direction, permissions and its path', () => {
    let seen: ReturnType<typeof useWhityHost> | null = null;
    function Probe({ feature: probed }: WebExtensionScreenProps) {
      seen = useWhityHost();
      return <p>probe {probed.id}</p>;
    }
    registerWebExtension(defineWebExtension({ plugin: 'Probe', screens: { 'probe-screen': Probe } }));
    features = [feature({ id: 'probe-screen', plugin: 'Probe' })];
    params = { featureId: 'probe-screen', recordId: '12', rest: ['print'] };
    pathname = '/admin/x/probe-screen/12/print';
    search = 'course=12';

    try {
      render(<PluginExtensionDeepPage />);
      expect(screen.getByText('probe probe-screen')).toBeInTheDocument();
      const host = seen as unknown as ReturnType<typeof useWhityHost>;
      expect(host.user).toEqual({ id: 7, email: 'amro@example.com', displayName: 'Amro Saleh', workspaceId: 3 });
      expect(host.direction).toBe('rtl');
      expect(host.can('demo_catalog:view')).toBe(true);
      expect(host.can('demo_catalog:manage')).toBe(false);
      expect(host.basePath).toBe('/admin/x/probe-screen');
      expect(host.path).toEqual(['12', 'print']);
      expect(host.search.get('course')).toBe('12');
      expect(host.asset('scan/zbar 1.wasm')).toMatch(/^\/plugin-assets\/[^/]+\/scan\/zbar%201\.wasm$/);
      expect(host.text({ en: 'Exams', ar: 'الامتحانات' })).toBe(host.language.startsWith('ar') ? 'الامتحانات' : 'Exams');
      host.navigate('13');
      expect(push).toHaveBeenCalledWith('/admin/x/probe-screen/13');
      expect(host.href('?tab=marks')).toBe('/admin/x/probe-screen/12/print?tab=marks');
    } finally {
      search = '';
      unregisterPluginScreen('probe-screen');
    }
  });
});

// ---------------------------------------------------------------------------
// 4. The boundary
// ---------------------------------------------------------------------------

describe('ScreenLayout', () => {
  const WEB = path.join(__dirname, '..');

  it('marks full width, and focus (which is full width too), as a hidden marker', () => {
    const { container, rerender } = render(<ScreenLayout width="full" />);
    let marker = container.querySelector('[data-whity-screen-layout]') as HTMLElement;
    expect(marker.hidden).toBe(true);
    expect(marker.hasAttribute('data-full-width')).toBe(true);
    expect(marker.hasAttribute('data-whity-focus')).toBe(false);

    rerender(<ScreenLayout focus />);
    marker = container.querySelector('[data-whity-screen-layout]') as HTMLElement;
    expect(marker.hasAttribute('data-full-width')).toBe(true);
    expect(marker.hasAttribute('data-whity-focus')).toBe(true);

    rerender(<ScreenLayout />);
    marker = container.querySelector('[data-whity-screen-layout]') as HTMLElement;
    expect(marker.hasAttribute('data-full-width')).toBe(false);
    expect(marker.hasAttribute('data-whity-focus')).toBe(false);
  });

  it('is read by the staff shell: chrome, root and content are marked, and the CSS hides the chrome', () => {
    const shell = readFileSync(path.join(WEB, 'app', '(protected)', 'layout.tsx'), 'utf8');
    expect(shell).toMatch(/data-shell-root=""/);
    // The third is "Report a problem" under the page, for a navigation across the top (WHIT-2180).
    expect(shell.match(/data-shell-chrome=""/g)?.length).toBe(3);
    expect(shell).toMatch(/data-shell-content=""/);
    // The sidebar (or a skin's bar) and the top bar sit inside the chrome.
    expect(shell).toMatch(/data-shell-chrome=""[^>]*>\s*\{!easy && \(topbar \? <BrandBar \/> : <Sidebar \/>\)\}/);
    expect(shell).toMatch(/data-shell-chrome=""[^>]*>[\s\S]{0,80}\{!topbar && <TopBar \/>\}/);

    const css = readFileSync(path.join(WEB, 'app', 'globals.css'), 'utf8');
    expect(css).toMatch(/body:has\(\[data-whity-focus\]\) \[data-shell-chrome\]/);
    expect(css).toMatch(/@media print \{\s*\[data-shell-chrome\]/);
    // Easy mode's own bars stay on a screen in focus (SDK 1.252).
    expect(css).toMatch(/\[data-shell-root\] > nav:not\(\[data-easy-bar\]\)/);
  });
});

describe('the boundary', () => {
  const WEB = path.join(__dirname, '..');
  const REPO = path.join(WEB, '..');

  it('renders the generated registrations from the shell, as a client module', () => {
    const generated = readFileSync(path.join(WEB, 'lib', 'generated', 'plugin-web-extensions.tsx'), 'utf8');
    expect(generated.trimStart().startsWith("'use client';")).toBe(true);
    const layout = readFileSync(path.join(WEB, 'app', 'layout.tsx'), 'utf8');
    expect(layout).toMatch(
      /import\s*\{[^}]*\bPluginWebExtensionRegistrations\b[^}]*\}\s*from\s*['"]@\/lib\/generated\/plugin-web-extensions['"]/
    );
    expect(layout).toMatch(/<PluginWebExtensionRegistrations\s*\/>/);
  });

  it('keeps extensions off this app’s internals: no `@/` imports under plugins/*/web', () => {
    const offenders: string[] = [];
    const walk = (dir: string) => {
      for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory() && entry.name !== 'node_modules') walk(full);
        else if (/\.[cm]?tsx?$/.test(entry.name) && /from\s+['"]@\//.test(readFileSync(full, 'utf8'))) {
          offenders.push(path.relative(REPO, full));
        }
      }
    };
    const found = runGenerator('--list').trim().split('\n').filter(Boolean).map((line) => line.split('\t')[0]);
    expect(found.length).toBeGreaterThan(0); // a scan of nothing proves nothing
    for (const plugin of found) walk(path.join(REPO, 'plugins', plugin, 'web'));
    expect(offenders).toEqual([]);
  });
});
