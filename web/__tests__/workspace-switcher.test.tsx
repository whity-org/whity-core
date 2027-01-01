/**
 * Easy workspace switching (WHIT-1801): logos, the ones in use first, the
 * keyboard, a search in both languages, the switcher on every phone page, and
 * no dead page after a switch.
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { TenantSwitcher as KitSwitcher } from '@whity/ui/tenant-switcher';
import { pageIsGone, recentFirst } from '@/lib/workspaces/recent';
import { KeepPage, forgetLastMenuForTests } from '@/lib/workspaces/keep-page';
import type { Membership } from '@/lib/auth-context';

const mockReplace = jest.fn();
const mockToast = jest.fn();
let mockSession = { epoch: 0, land: false };
let mockItems: { href: string }[] = [];
let mockMemberships: Membership[] = [];
const mockT = (_key: string, text: string) => text;
const mockRouter = { replace: mockReplace, push: jest.fn() };
jest.mock('@/components/problem-reports/report-problem', () => ({ ReportInBar: () => null, ReportInEditor: () => null, ReportOffer: () => null }));
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/x/lab/7', useRouter: () => mockRouter }));
jest.mock('@whity/features/i18n', () => ({ useTranslation: () => mockT }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ session: mockSession, memberships: mockMemberships, user: { tenant_id: 1 } }) }));
let mockBranding: Record<string, unknown> = { siteName: 'Comet', skin: null };
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard', useBranding: () => mockBranding }));
jest.mock('@/components/skin/skin-brand', () => ({ SkinBrand: () => <i data-testid="skin-wordmark" /> }));
jest.mock('@/components/shell/product-brand', () => ({ ProductBrand: () => <i data-testid="wordmark" /> }));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: mockItems, isLoading: false }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
jest.mock('@/components/sidebar', () => ({ TenantSwitcher: () => <i data-testid="switcher" /> }));

import { TopBar } from '@/components/shell/top-bar';

const member = (tenant_id: number, last_used_at: string | null = null): Membership => ({
  tenant_id, tenant_name: `W${tenant_id}`, role: 'admin', last_used_at,
});

const three = [
  { id: '1', name: 'Fernlight', logoUrl: '/fern.svg', logoDarkUrl: '/fern-dark.svg', role: 'Owner' },
  { id: '2', name: 'Aldermoor', role: 'Accountant' },
  { id: '3', name: 'Comet Juniors', role: 'Viewer' },
];

describe('the order', () => {
  it('is the one on screen, then the ones used last, then the rest as they came', () => {
    const list = [member(1), member(2, '2026-12-01T08:00:00Z'), member(3, '2026-12-20T08:00:00Z'), member(4), member(5)];
    expect(recentFirst(list, 5).map((m) => m.tenant_id)).toEqual([5, 3, 2, 1, 4]);
  });
});

describe('the list', () => {
  const open = async (workspaces: React.ComponentProps<typeof KitSwitcher>['workspaces'], onChange = jest.fn()) => {
    const user = userEvent.setup();
    render(<KitSwitcher workspaces={workspaces} currentId="1" onChange={onChange} />);
    await user.click(screen.getByRole('button', { name: /Switch workspace/ }));
    return { user, onChange };
  };

  it('shows each logo, name and role', async () => {
    await open(three);
    const rows = within(screen.getByRole('listbox', { name: 'Workspaces' })).getAllByRole('option');
    expect(rows.map((row) => row.textContent)).toEqual(['FernlightOwner', 'AAldermoorAccountant', 'CComet JuniorsViewer']);
    expect(rows[0].querySelectorAll('img')).toHaveLength(2);
  });

  it('starts on the current one, moves with the arrows and switches with Enter', async () => {
    const { user, onChange } = await open(three);
    expect(screen.getByRole('option', { name: /Fernlight/ })).toHaveFocus();
    await user.keyboard('{ArrowDown}{ArrowDown}{ArrowDown}');
    expect(screen.getByRole('option', { name: /Comet Juniors/ })).toHaveFocus();
    await user.keyboard('{Home}{ArrowDown}{Enter}');
    expect(onChange).toHaveBeenCalledWith('2');
  });

  it('finds a workspace by its other language and its handle, and Enter opens the first', async () => {
    const many = [...three, { id: '4', name: 'Northwind', handle: 'north' }, { id: '5', name: 'Sunrise', otherNames: ['شروق'] }];
    const { user, onChange } = await open(many);
    const box = screen.getByRole('searchbox');
    expect(box).toHaveFocus();
    await user.type(box, '@north');
    expect(screen.getAllByRole('option')).toHaveLength(1);
    await user.clear(box);
    await user.type(box, 'شروق');
    await user.keyboard('{ArrowDown}');
    expect(screen.getByRole('option', { name: /Sunrise/ })).toHaveFocus();
    await user.keyboard('{ArrowUp}');
    expect(box).toHaveFocus();
    await user.keyboard('{Enter}');
    expect(onChange).toHaveBeenCalledWith('5');
  });
});

describe('the top bar', () => {
  it('holds the switcher only for somebody in more than one workspace', () => {
    mockMemberships = [member(1)];
    const { rerender } = render(<TopBar />);
    expect(screen.queryByTestId('switcher')).toBeNull();
    expect(screen.getByRole('link', { name: 'Comet: home' })).toContainElement(screen.getByTestId('wordmark'));
    mockMemberships = [member(1), member(2)];
    rerender(<TopBar />);
    expect(screen.getByTestId('switcher')).toBeInTheDocument();
  });
});

describe('the logo in the phone’s top bar', () => {
  afterEach(() => { mockBranding = { siteName: 'Comet', skin: null }; });

  it('is the full one, also beside the switcher', () => {
    mockMemberships = [member(1), member(2)];
    const { rerender } = render(<TopBar />);
    expect(screen.getByTestId('wordmark')).toBeInTheDocument();
    mockBranding = { siteName: 'Comet', skin: {}, logoSquareUrl: '/mark.svg' };
    rerender(<TopBar />);
    expect(screen.getByTestId('skin-wordmark')).toBeInTheDocument();
    expect(screen.getByTestId('top-bar-brand').querySelector('img')).toBeNull();
    expect(screen.getByTestId('switcher')).toBeInTheDocument();
  });
});

describe('the page after a switch', () => {
  beforeEach(() => {
    forgetLastMenuForTests();
    mockReplace.mockReset();
    mockToast.mockReset();
    mockSession = { epoch: 0, land: false };
    mockItems = [{ href: '/dashboard' }, { href: '/admin/x/lab' }];
  });
  const switchTo = (hrefs: string[]) => {
    const { unmount } = render(<KeepPage />);
    unmount();
    mockSession = { epoch: 1, land: true };
    mockItems = hrefs.map((href) => ({ href }));
    render(<KeepPage />);
  };

  it('stays when the new workspace has it', () => {
    switchTo(['/dashboard', '/admin/x/lab']);
    expect(mockReplace).not.toHaveBeenCalled();
  });
  it('goes home and says why when it doesn’t', () => {
    switchTo(['/dashboard']);
    expect(mockReplace).toHaveBeenCalledWith('/dashboard');
    expect(mockToast).toHaveBeenCalledTimes(1);
  });
  it('leaves the page alone when the menu failed to load', () => {
    switchTo([]);
    expect(mockReplace).not.toHaveBeenCalled();
  });
  it('knows a page no menu names is everywhere', () => {
    expect(pageIsGone('/settings', ['/dashboard'], ['/chat'])).toBe(false);
    expect(pageIsGone('/admin/x/laboratory', ['/admin/x/lab'], [])).toBe(false);
  });
});
