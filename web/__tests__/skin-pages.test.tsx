import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import NotFound from '@/app/not-found';
import { AuthCardPage } from '@/components/auth/auth-card-page';
import { PublicShell } from '@/components/auth/public-shell';
import { SkinPicker } from '@/components/skin/skin-picker';
import { SkinBrand } from '@/components/skin/skin-brand';
import { BrandingProvider } from '@/lib/branding-context';
import { brandingIn, parseSkin, skinAttributes, skinStyleCss } from '@/lib/skin';
import compiled from '../../tests/fixtures/skin/compiled.json';

jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), LanguageSwitcher: () => null }));

/** WHIT-1739: the skin on every page a person meets before the app, and choosing one. */
const host = { siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null, builtOnWhity: true };
const comet = parseSkin(compiled.comet.payload);
const inBrand = (page: React.ReactNode, branding: object = {}) => render(<BrandingProvider initial={{ ...host, ...branding }}>{page}</BrandingProvider>);
const card = <AuthCardPage title="Create your workspace" description="Two minutes">the form</AuthCardPage>;

test('without a skin the pages beside sign-in are the card they were', () => {
  const { container } = inBrand(card);
  expect(container.querySelector('[data-slot="skin-sign-in"]')).toBeNull();
  expect(container.querySelector('.max-w-md')).toHaveTextContent('Create your workspaceTwo minutesthe form');
});

test('with a skin they are its sign-in page, without the way in to verify a document', () => {
  const { container } = inBrand(card, { skin: comet, siteName: 'Comet Juniors' });
  expect(container.querySelector('[data-slot="skin-sign-in"]')).toHaveAttribute('data-layout', 'cover');
  expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Create your workspace');
  expect(screen.getByText('the form')).toBeInTheDocument();
  expect(screen.queryByTestId('verify-document-open')).not.toBeInTheDocument();
});

test('a page that is not there shows the brand, and Whity’s own without a skin', () => {
  const { unmount, container } = inBrand(<NotFound />, { skin: comet, siteName: 'Comet Juniors' });
  expect(screen.getByText('Comet Juniors')).toBeInTheDocument();
  expect(container.querySelector('img')?.getAttribute('src')).toBe(comet?.art.error?.light);
  unmount();
  const plain = inBrand(<NotFound />);
  expect(plain.container.querySelector('img')).toBeNull();
  expect(plain.container.querySelector('[data-slot="skin-wordmark"]')).toBeNull();
});

test('a name or logo set by hand wins over the skin’s', () => {
  const { unmount } = inBrand(<SkinBrand />, { skin: comet, siteName: 'City Juniors' });
  expect(screen.getByText('City Juniors')).toBeInTheDocument();
  unmount();
  inBrand(<PublicShell>page</PublicShell>, { skin: comet, siteName: 'City Juniors', logoWideUrl: '/uploaded.png' });
  expect(screen.getByAltText('City Juniors')).toHaveAttribute('src', '/uploaded.png');
});

describe('the picker', () => {
  const items = [
    { id: 'sample.fernlight', name: { en: 'Fernlight Clinic', ar: 'عيادة فيرنلايت' }, preview: {} },
    { id: 'comet.juniors', name: { en: 'Comet Juniors' }, preview: {} },
  ];
  const props = { canWrite: true, busy: false, preview: () => null };

  test('the installation chooses one, or goes back to Whity’s own look', async () => {
    const onUse = jest.fn();
    render(<SkinPicker {...props} scope="global" onUse={onUse} skins={{ current: 'comet.juniors', installation: 'comet.juniors', items }} />);
    expect(within(screen.getByText('Comet Juniors').closest('li')!).getByText('In use')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Use this skin: No skin' }));
    await waitFor(() => expect(onUse).toHaveBeenCalledWith(''));
  });

  test('a workspace is told what the installation uses', () => {
    render(<SkinPicker {...props} canWrite={false} scope="tenant" onUse={jest.fn()} skins={{ current: '', installation: 'sample.fernlight', items }} />);
    expect(screen.getByText('This installation uses Fernlight Clinic.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });
});

test('of a light and a dark logo one shows at a time, whatever the caller asks for', () => {
  const skin = { ...comet!, brand: { ...comet!.brand, logo: { light: '/l.svg', dark: '/d.svg' } } };
  const { container } = inBrand(<SkinBrand className="block text-3xl" />, { skin });
  const [light, dark] = container.querySelectorAll('img');
  expect(light).toHaveClass('block', 'dark:hidden');
  expect(dark).toHaveClass('hidden', 'dark:block');
  expect(dark).not.toHaveClass('block');
});

describe('pictures per language (SDK 1.248)', () => {
  const file = (name: string) => `/api/v1/skins/comet.juniors/${name}.svg?v=1`;
  const raw = {
    ...compiled.comet.payload,
    brand: {
      ...compiled.comet.payload.brand,
      logo: { light: file('logo'), dark: file('logo-dark'), ar: { light: file('logo-ar'), dark: null } },
      mark: { light: file('mark'), dark: null, ar: { light: file('mark-ar'), dark: null } },
    },
    art: { empty: { light: file('empty'), dark: file('empty-dark'), ar: { light: file('empty-ar'), dark: null } } },
  };
  const branding = { siteName: 'Comet Juniors', logoWideUrl: file('logo'), logoWideDarkUrl: file('logo-dark'), logoSquareUrl: file('mark'), faviconUrl: null, builtOnWhity: true, skin: parseSkin(raw) };

  test('a reader sees the logo of their language, else the default', () => {
    expect(brandingIn(branding, 'ar')).toMatchObject({ logoWideUrl: file('logo-ar'), logoWideDarkUrl: null, logoSquareUrl: file('mark-ar') });
    expect(brandingIn(branding, 'en')).toMatchObject({ logoWideUrl: file('logo'), logoWideDarkUrl: file('logo-dark'), logoSquareUrl: file('mark') });
    expect(brandingIn(branding, 'ar').skin?.art.empty).toEqual({ light: file('empty-ar'), dark: null });
  });

  test('a logo the workspace uploaded stays, in every language', () => {
    const own = { ...branding, logoWideUrl: '/uploaded.png', logoWideDarkUrl: null, skin: parseSkin({ ...raw, brand: { ...raw.brand, logo: null } }) };
    expect(brandingIn(own, 'ar')).toMatchObject({ logoWideUrl: '/uploaded.png', logoWideDarkUrl: null });
  });

  test('an address that is not the skin’s own is dropped with its language', () => {
    const bad = parseSkin({ ...raw, brand: { ...raw.brand, logo: { ...raw.brand.logo, ar: { light: 'https://example.com/x.svg' } } } });
    expect(bad?.brand.logo).toEqual({ light: file('logo'), dark: file('logo-dark') });
  });
});

test('the logo for where the product stands alone, a loader and an error drawing (SDK 1.256)', () => {
  const at = (name: string) => `/api/v1/skins/comet.juniors/${name}.svg?v=1`;
  const { payload } = compiled.comet;
  const skin = parseSkin({ ...payload, brand: { ...payload.brand, logo: { light: at('logo') }, standalone: { light: at('full') }, loader: { light: at('loader') }, icon: { app: at('icon'), maskable: 'https://example.com/x.svg' } } })!;
  expect(skin.brand.icon).toEqual({ app: at('icon'), maskable: null, tab: null });
  expect(skinAttributes(skin)).toHaveProperty('data-skin-loader');
  expect(skinStyleCss(skin)).toContain(`--skin-loader:url("${at('loader')}")`);

  const signIn = inBrand(<SkinBrand alone />, { skin });
  expect(signIn.container.querySelector('img')).toHaveAttribute('src', at('full'));
  signIn.unmount();
  const menu = inBrand(<SkinBrand />, { skin });
  expect(menu.container.querySelector('img')).toHaveAttribute('src', at('logo'));
});
