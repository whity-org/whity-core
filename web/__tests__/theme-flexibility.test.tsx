import { render, screen } from '@testing-library/react';
import { TenantLogo } from '@whity/ui/tenant-logo';
import { parseLogoWideSize } from '@/lib/logo-size';
import { brandThemeCss } from '@/lib/brand-theme-css';
import { adjustmentText, roleName } from '@/components/theme-picker';

// WHIT-1553: what a client's brand needs from the theme and branding.
const t = (_key: string, fallback: string, vars?: Record<string, string>) =>
  fallback.replace(/\{(\w+)\}/g, (_m, k: string) => vars?.[k] ?? '');

it('shows the dark logo in dark mode and the light one otherwise', () => {
  const { container } = render(<TenantLogo name="Example Bakery" src="/light.png" darkSrc="/dark.png" shape="wide" height="sign-in" />);
  const [light, dark] = Array.from(container.querySelectorAll('img'));
  expect(light.getAttribute('src')).toBe('/light.png');
  expect(light.className).toContain('dark:hidden');
  expect(dark.getAttribute('src')).toBe('/dark.png');
  expect(dark.className).toContain('dark:block');
  // Sized by the token, not by pixels.
  expect(light.className).toContain('h-(--logo-wide-h-sign-in)');
  expect(light.getAttribute('style')).toBeNull();
  expect(screen.getByRole('img', { name: 'Example Bakery' })).toBeInTheDocument();
});

it('keeps one logo when there is no dark one', () => {
  const { container } = render(<TenantLogo name="Example Bakery" src="/light.png" shape="wide" size={40} />);
  const images = container.querySelectorAll('img');
  expect(images).toHaveLength(1);
  expect(images[0].className).not.toContain('dark:hidden');
});

it('reads the logo size, standard for anything else', () => {
  expect(parseLogoWideSize('large')).toBe('large');
  expect(parseLogoWideSize('larger')).toBe('larger');
  expect(parseLogoWideSize('huge')).toBe('standard');
  expect(parseLogoWideSize(undefined)).toBe('standard');
});

it('writes the highlight and heading colours a theme sets', () => {
  const css = brandThemeCss({ light: { highlight: '#751851', heading: '#252468' }, dark: { heading: '#ededed' } });
  expect(css).toContain('--highlight:#751851;');
  expect(css).toContain('--heading:#252468;');
  expect(css).toContain('.dark{--heading:#ededed;}');
});

it('names the new roles and the kept seed in words', () => {
  expect(roleName('highlight', t)).toBe('Highlights');
  expect(roleName('heading', t)).toBe('Headings');
  expect(roleName('brand', t)).toBe('The brand panel');
  expect(adjustmentText('seed-kept', 'primary', t)).toContain('kept exactly');
});
