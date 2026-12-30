/**
 * Decision 2.8: the workspace main colour reaches the page as CSS custom
 * properties, light on :root and dark on .dark. Everything the server sends is
 * re-validated before it reaches a <style> tag.
 */

import { brandThemeCss } from '@/lib/brand-theme-css';

describe('brandThemeCss', () => {
  it('writes the light set on :root and the dark set on .dark, dark last so it wins', () => {
    const css = brandThemeCss({
      light: { primary: '#b74c05', 'plane-rest': '-3px 3px 0 0 #b74c05' },
      dark: { primary: '#e97c47' },
    });
    expect(css).toBe(':root:where(:not(.dark)){--primary:#b74c05;--plane-rest:-3px 3px 0 0 #b74c05;}.dark{--primary:#e97c47;}');
  });

  it('is empty when the workspace has no main colour', () => {
    expect(brandThemeCss(null)).toBe('');
    expect(brandThemeCss(undefined)).toBe('');
    expect(brandThemeCss({ light: {}, dark: {} })).toBe('');
  });

  it('drops any name or value that could break out of the style tag', () => {
    const css = brandThemeCss({
      light: {
        primary: '#b74c05',
        'primary;}body{': '#000000',
        ring: 'red;}body{display:none',
        brand: 'url(https://example.com)',
        'chart-1': '#B74C05',
      },
      dark: 'not an object',
    });
    expect(css).toBe(':root:where(:not(.dark)){--primary:#b74c05;}');
  });
});

describe('brandThemeCss with a theme (WHIT-1225)', () => {
  it('writes type, shape, density and motion on :root and Higher contrast under data-contrast', () => {
    const css = brandThemeCss(
      {
        light: { primary: '#0b6e74', 'plane-rest': '0 2px 6px 0 #0b6e7440' },
        dark: { primary: '#5baeb4' },
        vars: {
          'font-sans': 'var(--font-ibm-plex-sans), var(--font-ibm-plex-sans-arabic), ui-sans-serif, system-ui, sans-serif',
          'text-sm': '1rem',
          'control-h': '44px',
          'wy-radius-card': '16px',
          'dur-base': '260ms',
          'ease-out': 'linear(0, 0.5, 1.012, 1)',
        },
      },
      { light: { 'muted-foreground': '#484848' }, dark: { 'muted-foreground': '#c8c8c8' } },
    );
    expect(css).toBe(
      ':root:where(:not(.dark)){--primary:#0b6e74;--plane-rest:0 2px 6px 0 #0b6e7440;}:root{' +
        '--font-sans:var(--font-ibm-plex-sans), var(--font-ibm-plex-sans-arabic), ui-sans-serif, system-ui, sans-serif;' +
        '--text-sm:1rem;--control-h:44px;--wy-radius-card:16px;--dur-base:260ms;--ease-out:linear(0, 0.5, 1.012, 1);--plane-offset:0px;}' +
        '.dark{--primary:#5baeb4;}' +
        ':root:where(:not(.dark))[data-contrast="high"]{--muted-foreground:#484848;}' +
        '.dark[data-contrast="high"]{--muted-foreground:#c8c8c8;}',
    );
  });

  it('drops unknown variables and values outside their pattern', () => {
    const css = brandThemeCss({
      light: {},
      dark: {},
      vars: {
        'font-sans': 'Comic Sans; } body { display:none',
        'text-sm': '1rem;}',
        'control-h': '44px',
        'radius': '0',
        'ease-out': 'url(x)',
        'wy-radius-card': 'calc(100%)',
      },
    });
    expect(css).toBe(':root{--control-h:44px;}');
  });

  it('writes the Cut and morph values only in their own shape (TH.17, TH.18)', () => {
    const css = brandThemeCss({
      light: {},
      dark: {},
      vars: { 'wy-corner-shape': 'bevel', 'wy-radius-control-pressed': '10px', 'wy-radius-control-selected': 'squircle' },
    });
    expect(css).toBe(':root{--wy-corner-shape:bevel;--wy-radius-control-pressed:10px;}');
    expect(brandThemeCss({ light: {}, dark: {}, vars: { 'wy-corner-shape': 'bevel;}body{x:y' } })).not.toContain('bevel');
  });

  it('writes a component family’s own corners only for the seven families (TH.21)', () => {
    const css = brandThemeCss({
      light: {},
      dark: {},
      vars: {
        'wy-buttons-radius-control': '20px',
        'wy-cards-corner-shape': 'bevel',
        'wy-avatars-radius-control': '0px',
        'wy-tables-radius-card': '1em',
        'wy-navigation-radius-control-selected': '8px',
      },
    });
    expect(css).toBe(':root{--wy-buttons-radius-control:20px;--wy-cards-corner-shape:bevel;--wy-navigation-radius-control-selected:8px;}');
  });
});

describe('brandThemeCss and a dark menu beside light pages (WHIT-1726)', () => {
  it('puts the menu in its own colours when the theme makes it dark', () => {
    const css = brandThemeCss({ light: { sidebar: '#24483a', 'sidebar-foreground': '#f3f6ee' }, dark: {} });
    expect(css).toContain('[data-slot="app-sidebar"]{--foreground:var(--sidebar-foreground);');
    expect(css).toContain('[data-sidebar-logo="only"]{background:#ffffff;');
  });

  it('leaves a light menu alone, and a menu that is dark only at night', () => {
    expect(brandThemeCss({ light: { sidebar: '#f3faf6' }, dark: { sidebar: '#0f1f19' } })).not.toContain('app-sidebar');
    expect(brandThemeCss({ light: { sidebar: 'black' }, dark: {} })).toBe('');
  });
});

describe('brandThemeCss and the logo on a menu in the brand colour (WHIT-2201)', () => {
  it('shows the logo for light ground when the brand colour is light', () => {
    const light = '[data-sidebar-logo="light"][data-sidebar-logo]{display:block;}';
    expect(brandThemeCss({ light: { brand: '#ffd84d', 'brand-foreground': '#0a0a0a' }, dark: {} })).toContain(light);
    expect(brandThemeCss({ light: { brand: '#12284c', 'brand-foreground': '#ffffff' }, dark: {} })).not.toContain(light);
  });
});

describe('brandThemeCss and the elevation styles (WHIT-2202)', () => {
  const withPlane = (plane: string, float?: string) =>
    brandThemeCss({ light: { 'plane-rest': plane, ...(float ? { 'shadow-float': float } : {}) }, dark: {} });

  it('keeps room for the offset plane, and none for the other styles', () => {
    expect(withPlane('-3px 3px 0 0 #1a1a1a')).not.toContain('--plane-offset');
    expect(withPlane('0 0 0 2px #1a1a1a')).toContain(':root{--plane-offset:0px;}');
    expect(withPlane('0 2px 6px 0 #1a1a1a40')).toContain(':root{--plane-offset:0px;}');
    expect(withPlane('0 0 0 2px red')).toBe('');
  });

  it('takes the plain shadows away in outline only', () => {
    expect(withPlane('0 0 0 2px #1a1a1a', '0 0 0 1px #e5e5e5')).toContain('.shadow-sm,.hover\\:shadow-sm:hover');
    expect(withPlane('0 0 0 2px #1a1a1a')).not.toContain('--tw-shadow');
  });
});

describe("a theme's light colours stay out of dark mode (WHIT-1726)", () => {
  it('never sets a light colour on plain :root', () => {
    expect(brandThemeCss({ light: { border: '#ebe5df' }, dark: { card: '#1c1814' } })).toBe(
      ':root:where(:not(.dark)){--border:#ebe5df;}.dark{--card:#1c1814;}'
    );
  });
});
