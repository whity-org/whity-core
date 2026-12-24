/**
 * Search on a phone (WHIT-1813, 54-phone-search): the field over the tab bar
 * steps away while the page is read and comes back; open, the best result is
 * nearest to the field and back closes it without leaving the page. On a page
 * with a list it is the field for that list.
 */

import React from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { CommandPalette } from '@whity/ui/command-palette';
import { DataTable } from '@whity/ui/data-table';
import { forgetPageSearch } from '@whity/ui/page-search';

let mockPathname = '/dashboard';
jest.mock('next/navigation', () => ({ usePathname: () => mockPathname }));
jest.mock('@whity/features/i18n', () => ({ useTranslation: () => mockT }));
const mockT = (_key: string, fallback: string, vars: Record<string, unknown> = {}) => fallback.replace(/\{(\w+)\}/g, (_, k) => String(vars[k]));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 1, tenant_id: 1 } }) }));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ items: [] }) }));
jest.mock('@/lib/nav-item-labels', () => ({ useNavItemLabels: () => ({}) }));

import { OPEN_COMMAND_PALETTE_EVENT } from '@/components/shell/open-search';
import { PageSearchHost } from '@/components/shell/page-search';
import { PhoneSearch } from '@/components/shell/phone-search';

const items = ['Northwind', 'Northwind Cafe'].map((label, i) => ({ id: String(i), label, group: 'Records', onSelect: jest.fn() }));
const palette = (over = {}) => <CommandPalette open phone onOpenChange={() => {}} items={items} closeLabel="Close" {...over} />;

describe('the field over the tab bar', () => {
  function page() {
    const view = render(<div><main /><PhoneSearch /></div>);
    const main = view.container.querySelector('main') as HTMLElement;
    Object.defineProperty(main, 'scrollHeight', { value: 3000 });
    Object.defineProperty(main, 'clientHeight', { value: 700 });
    const to = (top: number) => act(() => { main.scrollTop = top; main.dispatchEvent(new Event('scroll')); });
    const place = () => view.container.querySelector('[data-phone-search]')?.getAttribute('data-phone-search');
    return { ...view, to, place };
  }

  it('goes on the way down, comes back on the way up and at the end', () => {
    const { to, place } = page();
    to(10); to(20);
    expect(place()).toBe('here');
    to(60);
    expect(place()).toBe('away');
    to(55);
    expect(place()).toBe('away');
    to(40);
    expect(place()).toBe('here');
    to(900);
    expect(place()).toBe('away');
    to(2300);
    expect(place()).toBe('here');
  });

  it('is in its place on another page, and when a keyboard reaches it', () => {
    const { to, place, rerender } = page();
    to(100); to(400);
    expect(place()).toBe('away');
    mockPathname = '/contacts';
    rerender(<div><main /><PhoneSearch /></div>);
    expect(place()).toBe('here');
    to(500); to(800);
    expect(place()).toBe('away');
    act(() => screen.getByTestId('phone-search').focus());
    expect(place()).toBe('here');
    mockPathname = '/dashboard';
  });

  it('opens search', () => {
    const opened = jest.fn();
    window.addEventListener(OPEN_COMMAND_PALETTE_EVENT, opened);
    render(<PhoneSearch />);
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(opened).toHaveBeenCalledTimes(1);
    window.removeEventListener(OPEN_COMMAND_PALETTE_EVENT, opened);
  });
});

describe('search open on a phone', () => {
  it('has the cursor in the field at once and reads the best result first, its group name last', () => {
    render(palette());
    expect(screen.getByRole('combobox')).toHaveFocus();
    const list = screen.getByRole('listbox');
    expect(list.className).toContain('flex-col-reverse');
    expect([...list.children].map((row) => row.textContent)).toEqual(['Northwind', 'Northwind Cafe', 'Records']);
  });

  it('moves up to the next result', () => {
    render(palette());
    fireEvent.keyDown(screen.getByRole('combobox'), { key: 'ArrowUp' });
    expect(screen.getByRole('option', { name: 'Northwind Cafe' })).toHaveAttribute('aria-selected', 'true');
  });

  it('closes on a swipe down, not on one up or while there are more results above', () => {
    const onOpenChange = jest.fn();
    render(palette({ onOpenChange }));
    const swipe = (on: HTMLElement, from: number, to: number) => {
      fireEvent.touchStart(on, { touches: [{ clientX: 9, clientY: from }] });
      fireEvent.touchEnd(on, { changedTouches: [{ clientX: 9, clientY: to }] });
    };
    const field = screen.getByRole('combobox');
    swipe(field, 300, 200);
    const list = screen.getByRole('listbox');
    Object.defineProperty(list, 'scrollHeight', { value: 900, configurable: true });
    swipe(screen.getAllByRole('option')[0], 200, 300);
    expect(onOpenChange).not.toHaveBeenCalled();
    swipe(field, 200, 300);
    expect(onOpenChange).toHaveBeenCalledWith(false);
  });

  it('gives the focus back to the button that opened it', () => {
    const { rerender } = render(<><button type="button">Search</button>{palette({ open: false })}</>);
    screen.getByRole('button').focus();
    rerender(<><button type="button">Search</button>{palette()}</>);
    expect(screen.getByRole('combobox')).toHaveFocus();
    rerender(<><button type="button">Search</button>{palette({ open: false })}</>);
    expect(screen.getByRole('button')).toHaveFocus();
  });
});

describe('a page with a list', () => {
  const original = window.matchMedia;
  beforeEach(() => {
    forgetPageSearch();
    window.matchMedia = ((query: string) => ({ matches: query.includes('639.98'), addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia;
  });
  afterEach(() => { window.matchMedia = original; });

  const opened = jest.fn();
  const listen = (event: Event) => opened((event as CustomEvent).detail);
  beforeEach(() => { opened.mockClear(); window.addEventListener(OPEN_COMMAND_PALETTE_EVENT, listen); });
  afterEach(() => window.removeEventListener(OPEN_COMMAND_PALETTE_EVENT, listen));

  function page() {
    const view = render(
      <PageSearchHost>
        <main>
          <h1>People</h1>
          <DataTable data={[{ name: 'Awss Haddad' }, { name: 'Emad Nasser' }]} columns={[{ accessorKey: 'name', header: 'Name' }]} enableGlobalFilter globalFilterPlaceholder="Search by name" phone={{ mainAction: { label: 'Add someone', short: 'Add', onClick: () => {} } }} />
        </main>
        <PhoneSearch />
      </PageSearchHost>,
    );
    return { ...view, bar: view.container.querySelector('[data-phone-search]') as HTMLElement };
  }

  it('has one field, for the list first, with the list’s own button beside it', () => {
    const { bar, container } = page();
    expect(container.querySelector('[data-phone-dock]')).toBeNull();
    expect(screen.getAllByRole('searchbox')).toHaveLength(1);
    expect(within(bar).getByRole('button', { name: 'Add someone' })).toHaveTextContent(/^Add$/);
    const field = screen.getByRole('searchbox', { name: 'Search in People' });
    expect(screen.queryByRole('group', { name: 'Search in' })).toBeNull();
    act(() => field.focus());
    expect(bar).toHaveAttribute('data-phone-search', 'open');
    expect(screen.getByRole('button', { name: 'This page' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.change(field, { target: { value: 'awss' } });
    expect(screen.queryByText('Emad Nasser')).toBeNull();
    expect(screen.getByRole('status')).toHaveTextContent('awss');
    fireEvent.change(field, { target: { value: 'zzz' } });
    // Said once, above the list.
    expect(screen.getByText(/^Nothing in .*zzz/, { selector: 'main *' })).toBeInTheDocument();
    expect(screen.queryByText('No data available')).toBeNull();
    fireEvent.change(field, { target: { value: 'awss' } });
    fireEvent.click(screen.getByRole('button', { name: 'Everywhere' }));
    expect(opened).toHaveBeenCalledWith({ words: 'awss' });
    // It is remembered for this screen.
    expect(screen.queryByRole('searchbox')).toBeNull();
    expect(within(bar).getByTestId('phone-search')).toHaveTextContent('Search everywhere');
  });

  it('goes to the results while somebody types, and stays in its place', () => {
    const { bar, container } = page();
    const moved = jest.fn();
    const before = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = moved;
    const field = screen.getByRole('searchbox');
    act(() => field.focus());
    expect(moved).not.toHaveBeenCalled();
    fireEvent.change(field, { target: { value: 'awss' } });
    expect(moved).toHaveBeenCalledTimes(1);
    expect(moved.mock.instances[0]).toHaveAttribute('data-slot', 'page-search-note');
    const main = container.querySelector('main') as HTMLElement;
    Object.defineProperty(main, 'scrollHeight', { value: 3000 });
    act(() => { main.scrollTop = 300; main.dispatchEvent(new Event('scroll')); });
    act(() => field.blur());
    expect(bar).toHaveAttribute('data-phone-search', 'here');
    Element.prototype.scrollIntoView = before;
  });

  it('writes a command with its slash first in Arabic too', () => {
    render(palette({ items: [{ id: 'new', label: '/new', group: 'Commands', onSelect: jest.fn() }] }));
    expect(screen.getByText('/new')).toHaveAttribute('dir', 'ltr');
  });

  it('opens the commands for a slash, typed or pressed, and never searches the list for it', () => {
    page();
    const field = screen.getByRole('searchbox');
    act(() => field.focus());
    fireEvent.change(field, { target: { value: '/' } });
    expect(opened).toHaveBeenLastCalledWith({ words: '/', fromPage: true });
    expect(field).toHaveValue('');
    expect(screen.getByText('Awss Haddad')).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('page-search-slash'));
    expect(opened).toHaveBeenCalledTimes(2);
  });
});
