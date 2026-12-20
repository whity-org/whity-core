import React from 'react';
import { render } from '@testing-library/react';
import { ProviderIcon, providerName } from '@/components/sso-login-buttons';

/**
 * WHIT-1595: a sign-in provider says its own name in the reader's language and
 * shows its own icon, so a white-labelled Whity ID is swapped in by
 * configuration alone. display_name stays the fallback.
 */
describe('sign-in provider brand', () => {
  const orbit = {
    provider_key: 'whity_id',
    display_name: 'Orbit',
    display_names: { ar: 'مدار', en: 'Orbit', pt: 'Orbit PT' },
    icon_url: '/brand/orbit.svg',
  };

  it('picks the name in the reader’s language, then its base language, then display_name', () => {
    expect(providerName(orbit, 'ar')).toBe('مدار');
    expect(providerName(orbit, 'pt-BR')).toBe('Orbit PT');
    expect(providerName(orbit, 'fr')).toBe('Orbit');
    expect(providerName(orbit, null)).toBe('Orbit');
    expect(providerName({ provider_key: 'google', display_name: 'Google' }, 'ar')).toBe('Google');
    expect(providerName({ provider_key: 'google', display_name: 'Google', display_names: { ar: '  ' } }, 'ar')).toBe('Google');
  });

  it('shows the provider’s own icon instead of the built-in one', () => {
    const { container } = render(<ProviderIcon providerKey="whity_id" iconUrl={orbit.icon_url} />);
    expect(container.querySelector('img')?.getAttribute('src')).toBe('/brand/orbit.svg');
  });

  it('keeps the built-in icon when the provider has none', () => {
    const { container } = render(<ProviderIcon providerKey="google" iconUrl={null} />);
    expect(container.querySelector('img')).toBeNull();
    expect(container.querySelector('svg')).not.toBeNull();
  });
});
