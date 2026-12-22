import { applySkinMenu } from '@/components/shell/use-shell-nav';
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
