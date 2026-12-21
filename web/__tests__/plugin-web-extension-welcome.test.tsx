/**
 * SDK 1.233: a plugin's own "No workspace yet" page (`defineWebExtension({ welcome })`).
 * The page itself is pinned in welcome-page.test.tsx; this pins the contract
 * and the one-per-build rule. Its own file, because it resets the registry.
 */

import { defineWebExtension } from '@whity/plugin-sdk/web';
import { registerWebExtension, registeredWelcomeSlot, resetWebExtensionsForTests } from '@/lib/plugin-web-extensions';

jest.mock('next/navigation', () => ({
  usePathname: () => '/welcome',
  useSearchParams: () => new URLSearchParams(),
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
}));
jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn() }, apiFetch: jest.fn() }));

afterEach(() => resetWebExtensionsForTests());

describe('defineWebExtension welcome (SDK 1.233)', () => {
  const Screen = () => null;
  const Page = () => null;

  it('defaults to create and needs_invite', () => {
    const extension = defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-home': Screen }, welcome: { component: Page } });
    expect(extension.welcome?.states).toEqual(['create', 'needs_invite']);
    expect(Object.isFrozen(extension.welcome)).toBe(true);
  });

  it('refuses a page that is not a component, or states it does not know', () => {
    expect(() =>
      defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-home': Screen }, welcome: { component: 'x' as never } })
    ).toThrow(/welcome: component/);
    expect(() =>
      defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-home': Screen }, welcome: { component: Page, states: [] } })
    ).toThrow(/states must name/);
    expect(() =>
      defineWebExtension({
        plugin: 'Learnco',
        screens: { 'learnco-home': Screen },
        welcome: { component: Page, states: ['expired' as never] },
      })
    ).toThrow(/states must name/);
  });

  it('lets only one plugin in a build fill the page', () => {
    resetWebExtensionsForTests();
    registerWebExtension(
      defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-home': Screen }, welcome: { component: Page } })
    );
    expect(registeredWelcomeSlot()).toMatchObject({ plugin: 'Learnco', assets: '/plugin-assets/Learnco', component: Page });
    expect(() =>
      registerWebExtension(
        defineWebExtension({ plugin: 'Otherco', screens: { 'otherco-home': Screen }, welcome: { component: Page } })
      )
    ).toThrow(/claimed by both Learnco and Otherco/);
    resetWebExtensionsForTests();
    expect(registeredWelcomeSlot()).toBeNull();
  });
});
