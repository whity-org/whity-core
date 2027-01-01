import { render } from '@testing-library/react';
import { applySkinMenu } from '@/components/shell/use-shell-nav';
import { BrandingProvider, WorkspaceBrandProvider } from '@/lib/branding-context';
import { inLanguage, menuForRoles, parseSkin, skinStyleCss } from '@/lib/skin';
import compiled from '../../tests/fixtures/skin/compiled.json';

/** WHIT-1722: what of a skin reaches the page. */
const item = (id: string) => ({ id, label: id, href: `/${id}`, icon: null });
const groups = [
  { id: 'top', items: [item('dashboard'), item('inbox')] },
  { id: 'operations', label: 'Operations', items: [item('contacts'), item('stock')] },
  { id: 'settings', items: [item('settings-area')] },
];

test('a menu puts its entries first, keeps everything else reachable and Settings last', () => {
  const menu = { roles: ['*'], items: [{ id: 'contacts', label: { en: 'Players', ar: 'اللاعبون' } }, { id: 'not-yours' }], rest: 'more' as const };
  const out = applySkinMenu(groups, menu, 'ar', 'More');
  expect(out.map((group) => group.items.map((entry) => entry.id))).toEqual([['contacts'], ['dashboard', 'inbox', 'stock'], ['settings-area']]);
  expect(out[0].items[0].label).toBe('اللاعبون');
});

test('a menu keeps the heading of a plugin group it keeps together', () => {
  const own = [...groups, { id: 'lab', label: 'Lab', items: [item('cases'), item('trays')] }];
  const menu = { roles: ['*'], items: ['dashboard', 'contacts', 'cases', 'trays', 'inbox'].map((id) => ({ id, ...(id === 'trays' ? { open: true } : {}) })) };
  const out = applySkinMenu(own, menu, 'en', 'More');
  expect(out.map((group) => [group.label, group.items.map((entry) => entry.id)])).toEqual([
    [undefined, ['dashboard', 'contacts']],
    ['Lab', ['cases', 'trays']],
    [undefined, ['inbox']],
    ['Operations', ['stock']],
    [undefined, ['settings-area']],
  ]);
  expect(new Set(out.map((group) => group.id)).size).toBe(out.length);
  expect(out.filter((group) => group.startsOpen).map((group) => group.label)).toEqual(['Lab']);
});

test('a page inside Settings that the menu names gets its own place, and lights up only there', () => {
  const open = groups.map((group) => (group.id === 'settings' ? { ...group, items: [{ ...item('settings-area'), active: true }] } : group));
  const pages = [{ ...item('notifications'), active: true }, item('plugins')];
  const out = applySkinMenu(open, { roles: ['*'], items: [{ id: 'notifications' }] }, 'en', 'More', pages);
  expect(out[0].items).toEqual([expect.objectContaining({ id: 'notifications', active: true })]);
  expect(out.at(-1)!.items).toEqual([expect.objectContaining({ id: 'settings-area', active: false })]);
  expect(out.flatMap((group) => group.items).map((entry) => entry.id)).not.toContain('plugins');
});

test('without a menu the groups are untouched', () => {
  expect(applySkinMenu(groups, null, 'en', 'More')).toBe(groups);
});

test('the samples pass the browser check, and their menu is for every role', () => {
  const skin = parseSkin(compiled.comet.payload);
  expect(skin?.attributes.button).toBe('poster');
  expect(menuForRoles(skin, ['viewer'])?.items[0].id).toBe('dashboard');
  expect(skinStyleCss(skin)).toContain('@font-face');
  expect(inLanguage(skin?.brand.name, 'ar')).toBe('كوميت للناشئين');
});

test('an address elsewhere or an unknown variant never reaches the page', () => {
  const raw = JSON.parse(JSON.stringify(compiled.comet.payload)) as typeof compiled.comet.payload;
  raw.attributes.button = '"><script>';
  raw.signIn.artwork.light = 'https://elsewhere.example/a.svg';
  const skin = parseSkin(raw);
  expect(skin?.attributes.button).toBe('filled');
  expect(skin?.signIn.artwork ?? null).toBeNull();
});

describe('a public page of another workspace', () => {
  const root = document.documentElement;
  const host = { siteName: 'Platform', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null, builtOnWhity: true, skin: parseSkin(compiled.comet.payload) };
  const other = { name: 'Two', logo_wide_url: null, logo_square_url: null, theme: null };
  const styles = () => [...document.querySelectorAll('style[data-brand-theme]')].map((style) => style.textContent).join('');
  const page = (brand: object | null) => (
    <BrandingProvider initial={host} initialThemeCss=":root{--primary:#ff5a1f;}">
      {brand ? <WorkspaceBrandProvider brand={{ ...other, ...brand }}>page</WorkspaceBrandProvider> : 'page'}
    </BrandingProvider>
  );

  test('without a skin of its own it shows nothing of the skin around it, which comes back after', () => {
    const { rerender, unmount } = render(page(null));
    expect(root.dataset.skin).toBe('comet.juniors');
    rerender(page({}));
    expect(root.dataset.skin).toBeUndefined();
    expect(root.dataset.skinButton).toBeUndefined();
    expect(styles()).toBe('');
    rerender(page(null));
    expect(root.dataset.skinButton).toBe('poster');
    expect(styles()).toContain('#ff5a1f');
    unmount();
    expect(root.dataset.skin).toBeUndefined();
  });

  // WHIT-2312: a theme names only what it changes, so an outer one would show through the gaps.
  test('nothing of a theme without a skin around it stays either', () => {
    const themed = (brand: object | null) => (
      <BrandingProvider initial={{ ...host, skin: null }} initialThemeCss=":root{--font-sans:var(--font-cairo);}">
        {brand ? <WorkspaceBrandProvider brand={{ ...other, ...brand }}>page</WorkspaceBrandProvider> : 'page'}
      </BrandingProvider>
    );
    const { rerender } = render(themed({ theme: { light: { primary: '#1f6f43' }, dark: {} } }));
    expect(styles()).toContain('#1f6f43');
    expect(styles()).not.toContain('--font-sans');
    rerender(themed(null));
    expect(styles()).toContain('--font-sans');
  });

  test('the reader’s Higher contrast is in the page’s own colours', () => {
    render(page({ theme: { light: { primary: '#1f6f43' }, dark: {} }, theme_high: { light: { primary: '#0f3f23' }, dark: {} } }));
    expect(styles()).toContain('[data-contrast="high"]{--primary:#0f3f23;}');
  });

  test('with its own skin it shows that one', () => {
    render(page({ skin: compiled.fernlight.payload }));
    expect(root.dataset.skin).toBe(compiled.fernlight.payload.id);
    expect(root.dataset.skinButton).toBe('tonal');
    expect(styles()).not.toContain('#ff5a1f');
  });
});
