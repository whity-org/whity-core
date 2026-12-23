/**
 * Search on a phone (WHIT-1813, 54-phone-search): the field over the tab bar
 * steps away while the page is read and comes back; open, the best result is
 * nearest to the field, back closes it without leaving the page, and a list's
 * words go to "Everywhere" and return.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { CommandPalette } from '@whity/ui/command-palette';
import { DataTable, DataTablePhoneLabelsProvider } from '@whity/ui/data-table';

let mockPathname = '/dashboard';
jest.mock('next/navigation', () => ({ usePathname: () => mockPathname }));
jest.mock('@whity/features/i18n', () => ({ useTranslation: () => (_key: string, fallback: string) => fallback }));

import { OPEN_COMMAND_PALETTE_EVENT } from '@/components/shell/open-search';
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

describe('a list', () => {
  const original = window.matchMedia;
  beforeEach(() => {
    window.matchMedia = ((query: string) => ({ matches: query.includes('639.98'), addEventListener() {}, removeEventListener() {} })) as unknown as typeof window.matchMedia;
  });
  afterEach(() => { window.matchMedia = original; });

  it('hands its words to Everywhere and takes them back', async () => {
    const onOpen = jest.fn();
    const { container } = render(
      <DataTablePhoneLabelsProvider labels={{}} searchEverywhere={{ labels: { label: 'Search in', list: 'In this list', everywhere: 'Everywhere' }, onOpen }}>
        <DataTable data={[{ name: 'Awss Haddad' }, { name: 'Emad Nasser' }]} columns={[{ accessorKey: 'name', header: 'Name' }]} enableGlobalFilter globalFilterPlaceholder="Search people" />
      </DataTablePhoneLabelsProvider>,
    );
    expect(container.querySelector('[data-phone-dock]')).not.toBeNull();
    expect(screen.queryByRole('group', { name: 'Search in' })).toBeNull();
    const field = screen.getByRole('searchbox');
    act(() => field.focus());
    fireEvent.change(field, { target: { value: 'awss' } });
    const choice = screen.getByRole('group', { name: 'Search in' });
    expect(within(choice).getByRole('button', { name: 'In this list' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(within(choice).getByRole('button', { name: 'Everywhere' }));
    expect(onOpen).toHaveBeenCalledWith('awss', expect.any(Function));
    act(() => onOpen.mock.calls[0][1]('emad'));
    await waitFor(() => expect(field).toHaveValue('emad'));
    expect(field).toHaveFocus();
  });
});
