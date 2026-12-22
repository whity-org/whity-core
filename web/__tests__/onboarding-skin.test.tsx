import { render, screen } from '@testing-library/react';
import { BrandingProvider } from '@/lib/branding-context';
import { parseSkin } from '@/lib/skin';
import compiled from '../../tests/fixtures/skin/compiled.json';

jest.mock('next/navigation', () => ({ useRouter: () => ({ replace: jest.fn(), push: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { tenant_id: 0 }, loading: false }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true, loading: false }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/hooks/useFetch', () => ({ useFetch: () => ({ data: null, loading: true, error: null, refetch: jest.fn() }) }));
import OnboardingPage from '@/app/onboarding/page';

/** WHIT-1754: the operator's first steps wear the skin. */
const host = { siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null, builtOnWhity: true };

test('the first steps show the product’s brand, and Whity’s rocket only without a skin', () => {
  const { container, unmount } = render(<BrandingProvider initial={host}><OnboardingPage /></BrandingProvider>);
  expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Set up your instance');
  expect(container.querySelector('.tabler-icon-rocket')).not.toBeNull();
  unmount();
  const skinned = render(<BrandingProvider initial={{ ...host, siteName: 'Comet Juniors', skin: parseSkin(compiled.comet.payload) }}><OnboardingPage /></BrandingProvider>);
  expect(screen.getByText('Comet Juniors')).toBeInTheDocument();
  expect(skinned.container.querySelector('.tabler-icon-rocket')).toBeNull();
});
