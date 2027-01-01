/**
 * Easy mode's stored choice and frame (WHIT-1800, docs/design/53-easy-mode.md):
 * off until the person chooses, always a way out, the page kept where it is, and
 * never one person's frame for the next person on the same computer.
 */
import React from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

jest.mock('next/navigation', () => ({
  usePathname: () => mockPath,
  useRouter: () => ({ push: jest.fn() }),
}));

let mockPath = '/more';
let mockUser: { id: number; tenant_id: number } | null = { id: 7, tenant_id: 4 };
let mockMemberships = [{ tenant_id: 4, tenant_name: 'Example Bakery', role: 'owner' }];
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: mockUser, memberships: mockMemberships }) }));

let mockStored: Record<string, unknown> = {};
let mockAnswer: () => Promise<unknown>;
const mockPut = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: () => mockAnswer(), PUT: async (...args: unknown[]) => mockPut(...args) },
}));

jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: [] }) }));
let mockBrand: Record<string, unknown> = {};
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Example Bakery', skin: null, ...mockBrand }),
  useHomePath: () => '/dashboard',
}));
jest.mock('@/components/sidebar', () => ({
  Sidebar: () => <aside>Sidebar</aside>,
  TenantSwitcher: () => <button type="button">Change workspace</button>,
}));
jest.mock('@/components/shell/phone-nav', () => ({ MORE_PATH: '/more', PhoneNav: () => <div>Phone tabs</div> }));
jest.mock('@/components/shell/top-bar', () => ({ TopBar: () => <div>Top bar</div> }));
jest.mock('@/components/skin/brand-bar', () => ({ BrandBar: () => <div>Brand bar</div> }));
jest.mock('@/components/pwa/push-offer', () => ({ PushOffer: () => <div>Notifications ask</div> }));
jest.mock('@/components/pwa/app-switch-sheet', () => ({ AppSwitchSheet: () => null }));
jest.mock('@/components/auth-gate', () => ({ AuthGate: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
jest.mock('@/components/customer-area/customer-area-return', () => ({ CustomerAreaReturn: () => null }));
jest.mock('@/components/customer-area/customer-pages', () => ({ CustomerPages: ({ staff }: { staff: React.ReactNode }) => <>{staff}</> }));
jest.mock('@/components/shell/live-updates', () => ({ LiveUpdates: () => null }));
jest.mock('@/components/shell/app-command-palette', () => ({ AppCommandPalette: () => null }));
jest.mock('@/lib/plugin-web-extensions', () => ({ WebExtensionOverlays: () => null }));
jest.mock('@/components/shell/maintenance-notice', () => ({ MaintenanceNotice: () => <div>Maintenance tonight</div> }));
jest.mock('@/components/billing/plan-limit-banner', () => ({ PlanLimitBanner: () => null }));
jest.mock('@/components/billing/workspace-trial-banner', () => ({ WorkspaceTrialBanner: () => null }));
jest.mock('@/components/auth/two-step-reminder-banner', () => ({ TwoStepReminderBanner: () => null }));
jest.mock('@/components/auth/name-question', () => ({ NameQuestion: () => null }));
jest.mock('@/components/shell/data-table-labels', () => ({ DataTableLabels: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
jest.mock('@/components/billing/workspace-pause', () => ({
  WorkspacePauseBanner: () => null,
  WorkspacePauseGate: ({ children }: { children: React.ReactNode }) => <>{children}</>,
  WorkspacePauseProvider: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));

import ProtectedLayout from '@/app/(protected)/layout';
import { DisplayPreferencesProvider } from '@/lib/display-preferences-context';
import { ThemeModeProvider } from '@/lib/theme-mode-context';
import { ToastProvider, useToast } from '@/lib/toast-context';
import { SearchField } from '@whity/ui/search-field';

function Messages() {
  return (
    <>
      {useToast().toasts.map((toast) => (
        <div key={toast.id} role="status">
          {toast.message}
          {toast.action && <button type="button" onClick={toast.action.onClick}>{toast.action.label}</button>}
        </div>
      ))}
    </>
  );
}

const app = (
  <ThemeModeProvider>
    <ToastProvider>
      <DisplayPreferencesProvider>
        <ProtectedLayout>
          <input aria-label="A note" />
        </ProtectedLayout>
        <Messages />
      </DisplayPreferencesProvider>
    </ToastProvider>
  </ThemeModeProvider>
);

const leaveButtons = () => screen.queryAllByRole('button', { name: 'Leave easy mode' });

beforeEach(() => {
  window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
  localStorage.clear();
  mockPath = '/more';
  document.documentElement.className = '';
  mockUser = { id: 7, tenant_id: 4 };
  mockMemberships = [{ tenant_id: 4, tenant_name: 'Example Bakery', role: 'owner' }];
  mockStored = { appMode: null };
  mockBrand = {};
  mockAnswer = () => Promise.resolve({ data: { data: mockStored }, response: { ok: true } });
  mockPut.mockClear();
});

it('shows the full app to somebody who has not chosen, and to one whose server has no such setting', async () => {
  for (const stored of [{ appMode: null }, {}, { appMode: 'full' }]) {
    mockStored = stored;
    const { unmount } = render(app);
    await act(async () => {});
    expect(screen.getByText('Sidebar')).toBeInTheDocument();
    expect(leaveButtons()).toHaveLength(0);
    unmount();
  }
});

// WHIT-2332: the menu chosen in Settings, over the skin's own.
it('puts the menu where it was chosen, and keeps easy mode’s own bars', async () => {
  for (const [brand, shown, gone] of [
    [{ menuStyle: 'topbar' }, 'Brand bar', 'Sidebar'],
    [{ menuStyle: 'sidebar', skin: { shell: { layout: 'topbar' } } }, 'Sidebar', 'Brand bar'],
    [{ skin: { shell: { layout: 'topbar' } } }, 'Brand bar', 'Sidebar'],
  ] as const) {
    mockBrand = brand;
    const { unmount } = render(app);
    await act(async () => {});
    expect(screen.getByText(shown)).toBeInTheDocument();
    expect(screen.queryByText(gone)).toBeNull();
    expect(screen.getByText('Phone tabs')).toBeInTheDocument();
    unmount();
  }
  mockBrand = { menuStyle: 'topbar' };
  mockStored = { appMode: 'easy' };
  render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  expect(screen.queryByText('Brand bar')).toBeNull();
});

it('puts the easy bars in place of the menu, and keeps notices about the workspace', async () => {
  mockStored = { appMode: 'easy' };
  render(app);
  // One in the top bar and one in the phone's bar; CSS shows one of them.
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  for (const gone of ['Sidebar', 'Top bar', 'Phone tabs', 'Notifications ask']) {
    expect(screen.queryByText(gone)).toBeNull();
  }
  expect(screen.getByText('Maintenance tonight')).toBeInTheDocument();
  const [bar] = screen.getAllByRole('navigation', { name: 'Main' });
  expect(within(bar).getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/dashboard');
  expect(within(bar).getByRole('link', { name: 'All of Whity' })).toHaveAttribute('aria-current', 'page');
});

it("keeps a list's own search field in easy mode, which has no search field of the app's (WHIT-1813)", async () => {
  const list = (
    <ThemeModeProvider>
      <ToastProvider>
        <DisplayPreferencesProvider>
          <ProtectedLayout>
            <SearchField value="" onValueChange={() => {}} label="Search visits" clearLabel="Clear" />
          </ProtectedLayout>
        </DisplayPreferencesProvider>
      </ToastProvider>
    </ThemeModeProvider>
  );
  mockStored = { appMode: 'easy' };
  const { unmount } = render(list);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  expect(screen.getByRole('searchbox', { name: 'Search visits' })).toBeInTheDocument();
  expect(document.querySelector('[data-phone-search]')).toBeNull();
  unmount();

  mockStored = { appMode: 'full' };
  render(list);
  await screen.findByText('Sidebar');
  await waitFor(() => expect(screen.queryByRole('searchbox', { name: 'Search visits' })).toBeNull());
});

it('stays out of the way where a plugin brings its own easy mode, here only', async () => {
  mockStored = { appMode: 'easy', appModeStart: 'easy', appModeOwn: true };
  const { unmount } = render(app);
  await act(async () => {});
  expect(screen.getByText('Sidebar')).toBeInTheDocument();
  expect(leaveButtons()).toHaveLength(0);
  unmount();

  // Another workspace of theirs, without that plugin.
  mockUser = { id: 7, tenant_id: 5 };
  mockStored = { appMode: 'easy' };
  render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
});

it('says so on a page without an easy version, but not on All of Whity or in the full app', async () => {
  const line = /This is the full page/;
  mockStored = { appMode: 'easy' };
  let { unmount } = render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  expect(screen.queryByText(line)).toBeNull();
  unmount();

  mockPath = '/settings/display';
  ({ unmount } = render(app));
  await waitFor(() => expect(screen.getByText(line)).toBeInTheDocument());
  unmount();

  mockStored = { appMode: 'full' };
  render(app);
  await waitFor(() => expect(screen.getByText('Sidebar')).toBeInTheDocument());
  expect(screen.queryByText(line)).toBeNull();
});

it('leaves at once without losing what was typed, and offers the way back', async () => {
  mockStored = { appMode: 'easy' };
  render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  await userEvent.type(screen.getByLabelText('A note'), 'flour');

  await userEvent.click(leaveButtons()[0]);
  expect(leaveButtons()).toHaveLength(0);
  expect(screen.getByLabelText('A note')).toHaveValue('flour');
  expect(mockPut).toHaveBeenLastCalledWith('/api/v1/me/display-preferences', { body: { appMode: 'full' } });

  await userEvent.click(screen.getByRole('button', { name: 'Back to easy mode' }));
  expect(leaveButtons()).toHaveLength(2);
  expect(screen.getByLabelText('A note')).toHaveValue('flour');
  expect(mockPut).toHaveBeenLastCalledWith('/api/v1/me/display-preferences', { body: { appMode: 'easy' } });
});

it('shows the right frame before the account answers, for that person only', async () => {
  localStorage.setItem('whity-app-mode', '7:easy');
  mockAnswer = () => new Promise(() => {});
  const { unmount } = render(app);
  expect(leaveButtons()).toHaveLength(2);
  unmount();

  mockUser = { id: 8, tenant_id: 4 };
  render(app);
  expect(leaveButtons()).toHaveLength(0);
});

it('never shows the full app first on a browser that does not know the person, and waits a few seconds at most', async () => {
  jest.useFakeTimers();
  try {
    mockAnswer = () => new Promise(() => {});
    const { unmount } = render(app);
    expect(screen.getByRole('status')).toHaveTextContent('Loading...');
    expect(screen.queryByText('Sidebar')).toBeNull();
    act(() => void jest.advanceTimersByTime(3000));
    expect(screen.getByText('Sidebar')).toBeInTheDocument();
    unmount();

    // A failed answer is not waited for.
    mockAnswer = () => Promise.reject(new Error('offline'));
    render(app);
    await act(async () => {});
    expect(screen.getByText('Sidebar')).toBeInTheDocument();
  } finally {
    jest.useRealTimers();
  }
});

it('remembers that somebody has not chosen, so they wait once only', async () => {
  const { unmount } = render(app);
  expect(await screen.findByText('Sidebar')).toBeInTheDocument();
  expect(localStorage.getItem('whity-app-mode')).toBe('7:none:4:full');
  unmount();
  mockAnswer = () => new Promise(() => {});
  render(app);
  expect(screen.getByText('Sidebar')).toBeInTheDocument();
});

it('starts somebody who has not chosen with what their workspace wants, and their own answer wins', async () => {
  mockStored = { appMode: null, appModeStart: 'easy' };
  const first = render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  first.unmount();

  // Another workspace may start them differently, so this browser asks the account there.
  mockAnswer = () => new Promise(() => {});
  const here = render(app);
  expect(leaveButtons()).toHaveLength(2);
  here.unmount();
  mockUser = { id: 7, tenant_id: 5 };
  const elsewhere = render(app);
  expect(screen.getByRole('status')).toHaveTextContent('Loading...');
  elsewhere.unmount();

  mockUser = { id: 7, tenant_id: 4 };
  mockStored = { appMode: 'full', appModeStart: 'easy' };
  mockAnswer = () => Promise.resolve({ data: { data: mockStored }, response: { ok: true } });
  render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(0));
  expect(screen.getByText('Sidebar')).toBeInTheDocument();
});

it('changes light and dark with the setting the rest of the app uses', async () => {
  mockStored = { appMode: 'easy' };
  render(app);
  const dark = await screen.findByRole('radio', { name: 'Dark' });
  expect(screen.getByRole('radio', { name: 'Light' })).toBeChecked();
  await userEvent.click(dark);
  expect(dark).toBeChecked();
  expect(document.documentElement).toHaveClass('dark');
  expect(localStorage.getItem('whity.theme')).toBe('dark');
});

it('offers another workspace only to somebody who has one', async () => {
  mockStored = { appMode: 'easy' };
  const { unmount } = render(app);
  await waitFor(() => expect(leaveButtons()).toHaveLength(2));
  expect(screen.queryByRole('button', { name: 'Change workspace' })).toBeNull();
  unmount();
  mockMemberships = [...mockMemberships, { tenant_id: 5, tenant_name: 'Learnco', role: 'member' }];
  render(app);
  expect(await screen.findByRole('button', { name: 'Change workspace' })).toBeInTheDocument();
});

it('always shows the product’s logo, beside the workspace’s name too', async () => {
  mockStored = { appMode: 'easy' };
  mockBrand = { siteName: 'Whity', logoWideUrl: '/wide.svg', logoSquareUrl: '/mark.svg', logoSquareDarkUrl: '/mark-dark.svg' };
  const { unmount } = render(app);
  const alone = await screen.findByTestId('easy-brand');
  expect(alone).toHaveAccessibleName('Whity: home');
  expect([...alone.querySelectorAll('img')].map((img) => img.getAttribute('src'))).toEqual(['/wide.svg']);
  unmount();
  mockMemberships = [...mockMemberships, { tenant_id: 5, tenant_name: 'Learnco', role: 'member' }];
  render(app);
  expect(await screen.findByRole('button', { name: 'Change workspace' })).toBeInTheDocument();
  // The mark on a phone, the whole logo where there is room; CSS shows one of them.
  expect([...screen.getByTestId('easy-brand').querySelectorAll('img')].map((img) => img.getAttribute('src'))).toEqual(['/mark.svg', '/mark-dark.svg', '/wide.svg']);
});

it('goes to the page itself from the first link', async () => {
  mockStored = { appMode: 'easy' };
  render(app);
  await userEvent.click(await screen.findByRole('link', { name: 'Skip to the page' }));
  expect(document.activeElement).toContainElement(screen.getByLabelText('A note'));
});
