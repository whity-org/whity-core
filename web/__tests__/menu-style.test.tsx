/** WHIT-2332 (SK.4): choosing where the menu stands, and that the bar hides nothing. */
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MenuStylePicker, type MenuChoice } from '@/components/skin/menu-style-picker';
import { parseBrandingResponse } from '@/lib/branding-context';

const mockSearch = jest.fn();
let mockBrand: object = {};
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { tenant_id: 4 }, memberships: [{ tenant_id: 4 }, { tenant_id: 5 }] }) }));
jest.mock('@/lib/branding-context', () => ({
  ...jest.requireActual('@/lib/branding-context'),
  useBranding: () => ({ siteName: 'Example Bakery', logoWideUrl: null, skin: null, ...mockBrand }),
  useHomePath: () => '/dashboard',
}));
jest.mock('@/components/sidebar', () => ({ AccountMenu: () => <button type="button">Account menu</button>, TenantSwitcher: () => <button type="button">Workspaces</button> }));
jest.mock('@/components/shell/open-search', () => ({ openSearch: () => mockSearch() }));
jest.mock('@/components/shell/page-search', () => ({ PageSearchField: () => null, useSearchName: () => 'Search' }));
jest.mock('@/components/shell/use-shell-nav', () => ({
  useShellNav: () => ({
    groups: [
      { id: 'work', label: 'Work', items: [{ id: 'home', label: 'Home', href: '/dashboard' }, { id: 'inbox', label: 'Inbox', href: '/inbox', active: true }] },
      { id: 'sales', label: 'Sales', items: [{ id: 'orders', label: 'Orders', href: '/orders' }, { id: 'quotes', label: 'Quotes', href: '/quotes' }] },
      { id: 'settings', label: 'Settings', items: [{ id: 'settings', label: 'Settings', href: '/admin/settings' }] },
    ],
  }),
}));

import { BrandBar } from '@/components/skin/brand-bar';

const menu: MenuChoice = { allowed: false, current: '', installation: '', everywhere: 'sidebar', styles: ['sidebar', 'topbar'] };
const props = { canWrite: true, busy: false, onUse: jest.fn(), onAllow: jest.fn() };
beforeEach(() => {
  jest.clearAllMocks();
  mockBrand = {};
});

test('a workspace that may not choose reads who decides, and gets nothing to press', () => {
  render(<MenuStylePicker {...props} scope="tenant" menu={{ ...menu, current: 'topbar' }} />);
  expect(screen.getByText(/people who run this installation choose the menu/)).toBeInTheDocument();
  expect(screen.getByText('Now: at the side.')).toBeInTheDocument();
  expect(screen.queryByRole('button')).toBeNull();
  expect(screen.queryByRole('switch')).toBeNull();
});

test('a workspace that may choose picks a menu, or goes back to everybody’s', async () => {
  render(<MenuStylePicker {...props} scope="tenant" menu={{ ...menu, allowed: true, current: 'topbar', installation: 'sidebar' }} />);
  expect(within(screen.getByText('Across the top').closest('li')!).getByText('In use')).toBeInTheDocument();
  expect(screen.queryByRole('switch')).toBeNull();
  await userEvent.click(screen.getByRole('button', { name: 'Use this menu: The same as everywhere' }));
  expect(props.onUse).toHaveBeenCalledWith('');
});

test('whoever runs the installation chooses for everybody and has the one switch', async () => {
  render(<MenuStylePicker {...props} scope="global" menu={menu} />);
  await userEvent.click(screen.getByRole('button', { name: 'Use this menu: Across the top' }));
  expect(props.onUse).toHaveBeenCalledWith('topbar');
  await userEvent.click(screen.getByRole('switch', { name: 'Workspaces may choose their own menu' }));
  expect(props.onAllow).toHaveBeenCalledWith(true);
});

test('somebody who may only look gets no way to change it', () => {
  render(<MenuStylePicker {...props} canWrite={false} scope="global" menu={menu} />);
  expect(screen.queryByRole('button')).toBeNull();
  expect(screen.getByRole('switch')).toBeDisabled();
});

test('the bar reaches every page, search, settings and the account by keyboard alone', async () => {
  mockBrand = { backToProduct: { url: 'https://learnco.example', label: 'Back to Learnco' } };
  render(<BrandBar />);
  const person = userEvent.setup();
  const reached: string[] = [];
  for (let step = 0; step < 12; step += 1) {
    await person.tab();
    const at = document.activeElement as HTMLElement;
    if (at === document.body) break;
    reached.push(at.getAttribute('aria-label') ?? at.textContent ?? '');
  }
  expect(reached).toEqual(['Example Bakery: home', 'Back to Learnco', 'Search', 'Workspaces', 'Account menu', 'Home', 'Inbox', 'Sales', 'Settings']);

  screen.getByRole('button', { name: 'Search' }).focus();
  await person.keyboard('{Enter}');
  expect(mockSearch).toHaveBeenCalled();

  screen.getByRole('button', { name: 'Sales' }).focus();
  await person.keyboard('{Enter}');
  expect((await screen.findAllByRole('menuitem')).map((item) => item.getAttribute('href'))).toEqual(['/orders', '/quotes']);
});

test('the server’s answer says where the menu stands, and an older server says nothing', () => {
  const read = (menuStyle?: string) => parseBrandingResponse({ data: { siteName: 'Example Bakery', menuStyle } })?.branding.menuStyle;
  expect([read('topbar'), read('sidebar'), read('floating'), read()]).toEqual(['topbar', 'sidebar', undefined, undefined]);
});
