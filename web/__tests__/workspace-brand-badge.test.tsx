import React from 'react';
import { render } from '@testing-library/react';
import { BrandingProvider, WorkspaceBrandProvider, useBranding } from '@/lib/branding-context';

jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn() } }));

/**
 * WHIT-932: a page shown in a workspace's brand (verify, join, booking) takes
 * "Built on Whity" from the workspace's plan, not from the host it is seen on.
 */
function Credit() {
  return <span data-testid="credit">{String(useBranding().builtOnWhity)}</span>;
}

const host = {
  siteName: 'Whity',
  logoWideUrl: null,
  logoSquareUrl: null,
  faviconUrl: null,
  builtOnWhity: true,
} as unknown as Parameters<typeof BrandingProvider>[0]['initial'];

function creditFor(builtOnWhity: boolean | undefined): string | null {
  const brand = { name: 'Example Bakery', logo_wide_url: null, logo_square_url: null, theme: null, built_on_whity: builtOnWhity };
  const { getByTestId } = render(
    <BrandingProvider initial={host}>
      <WorkspaceBrandProvider brand={brand}>
        <Credit />
      </WorkspaceBrandProvider>
    </BrandingProvider>
  );
  return getByTestId('credit').textContent;
}

describe('WorkspaceBrandProvider and "Built on Whity"', () => {
  test("drops it when the workspace's plan removes it", () => {
    expect(creditFor(false)).toBe('false');
  });

  test('keeps it when the workspace shows it', () => {
    expect(creditFor(true)).toBe('true');
  });

  test("follows the host when the brand doesn't say", () => {
    expect(creditFor(undefined)).toBe('true');
  });
});
