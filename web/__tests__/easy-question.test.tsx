/**
 * The question after sign-in (WHIT-1812, docs/design/53-easy-mode.md section 7):
 * only where a workspace asks, nothing chosen for somebody who never answered,
 * and never again after "Don't ask me again".
 */
import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';

jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard', useRouter: () => ({ push: jest.fn() }) }));
const mockAuth = { user: { id: 7, tenant_id: 4 }, memberships: [{ tenant_id: 4, tenant_name: 'Example Bakery', kind: 'staff' }] };
jest.mock('@/lib/auth-context', () => ({ useAuth: () => mockAuth }));
jest.mock('@/lib/branding-context', () => ({ useBranding: () => ({ siteName: 'Whity', skin: null }), useHomePath: () => '/dashboard' }));
jest.mock('@/components/sidebar', () => ({ TenantSwitcher: () => null }));

let mockStored: Record<string, unknown> = {};
let mockTurn = true;
const mockPut = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: async () => ({ data: { data: mockStored }, response: { ok: true } }),
    PUT: async (...args: unknown[]) => mockPut(...args),
    POST: async () => ({ data: { data: { turn: mockTurn } } }),
  },
}));

import { DisplayPreferencesSettings } from '@/components/display-preferences-settings';
import { EasyQuestion } from '@/components/easy/easy-question';
import { AfterSignInProvider } from '@/lib/after-sign-in';
import { DisplayPreferencesProvider } from '@/lib/display-preferences-context';
import { ThemeModeProvider } from '@/lib/theme-mode-context';

const show = async (page: React.ReactNode = null) => {
  const view = render(
    <ThemeModeProvider>
      <DisplayPreferencesProvider>
        <AfterSignInProvider>
          <EasyQuestion />
          {page}
        </AfterSignInProvider>
      </DisplayPreferencesProvider>
    </ThemeModeProvider>
  );
  await act(async () => {});
  return view;
};
const question = () => screen.queryByRole('dialog', { name: 'How would you like to use Whity?' });
const PATH = '/api/v1/me/display-preferences';

beforeEach(() => {
  window.matchMedia = jest.fn().mockReturnValue({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() });
  localStorage.clear();
  mockStored = { appMode: null, askAppMode: true, appModeStart: 'full', appModeAsked: true };
  mockTurn = true;
  mockPut.mockReset();
});

it('asks somebody who never answered with nothing chosen, and needs a choice', async () => {
  await show();
  expect(question()).toBeInTheDocument();
  expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  expect(screen.getByRole('radio', { name: 'Easy' })).not.toBeChecked();
  expect(screen.getByRole('radio', { name: 'Full' })).not.toBeChecked();
  expect(screen.getByRole('checkbox', { name: 'Don\'t ask me again' })).not.toBeChecked();

  await userEvent.click(screen.getByRole('button', { name: 'Continue' }));
  expect(screen.getByRole('alert')).toHaveTextContent('Choose Easy or Full first.');
  expect(mockPut).not.toHaveBeenCalled();

  await userEvent.click(screen.getByRole('radio', { name: 'Easy' }));
  expect(screen.queryByRole('alert')).toBeNull();
  await userEvent.click(screen.getByRole('button', { name: 'Continue' }));
  expect(question()).toBeNull();
  expect(mockPut).toHaveBeenCalledWith(PATH, { body: { appMode: 'easy', askAppMode: true } });
});

it('shows the last answer, and stops asking once the box is ticked', async () => {
  mockStored = { ...mockStored, appMode: 'full' };
  await show();
  expect(screen.getByRole('radio', { name: 'Full' })).toBeChecked();
  await userEvent.click(screen.getByRole('checkbox', { name: 'Don\'t ask me again' }));
  await userEvent.click(screen.getByRole('button', { name: 'Continue' }));
  expect(mockPut).toHaveBeenCalledWith(PATH, { body: { appMode: 'full', askAppMode: false } });
});

it('leaves everything as it was on Escape', async () => {
  await show();
  await userEvent.keyboard('{Escape}');
  await waitFor(() => expect(question()).toBeNull());
  expect(mockPut).not.toHaveBeenCalled();
});

it.each([
  ['no workspace of theirs asks', { appModeAsked: false }, true],
  ['they ticked the box before', { askAppMode: false }, true],
  ['the server has no such setting', { appModeAsked: undefined }, true],
  ['it is a reload, not a sign-in', {}, false],
])('asks nothing when %s', async (_why, stored, turn) => {
  mockStored = { ...mockStored, ...stored };
  mockTurn = turn;
  await show();
  expect(question()).toBeNull();
});

it('can be turned on again in My settings, only where a workspace asks', async () => {
  mockTurn = false;
  mockStored = { ...mockStored, askAppMode: false };
  const { unmount } = await show(<DisplayPreferencesSettings />);
  const ask = screen.getByRole('switch', { name: /^Ask me after I sign in/ });
  expect(ask).not.toBeChecked();
  await userEvent.click(ask);
  expect(mockPut).toHaveBeenCalledWith(PATH, { body: { askAppMode: true } });
  unmount();

  mockStored = { ...mockStored, appModeAsked: false };
  await show(<DisplayPreferencesSettings />);
  expect(screen.queryByRole('switch', { name: /^Ask me after I sign in/ })).toBeNull();
});
