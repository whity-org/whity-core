/**
 * One search field on every page (WHIT-1813, 54-phone-search): a list hands its
 * search to the app's field, and each screen keeps its own text for this visit.
 */

import React, { useState } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { DataTable } from '@whity/ui/data-table';
import { Dialog, DialogContent, DialogTitle } from '@whity/ui/dialog';
import { createPageSearchStore, forgetPageSearch, PageSearchProvider, usePageSearchView, type PageSearchStore } from '@whity/ui/page-search';
import { EmptyFiltered } from '@whity/ui/page-states';
import { SearchField } from '@whity/ui/search-field';

const PEOPLE = ['Awss flour', 'Emad sugar', 'Rana flour'];
const onEverywhere = jest.fn();
const labels = {
  showing: (words: string) => `Showing results for ${words}`,
  nothing: (words: string, view: { name?: string; heading: string | null }) => `Nothing in ${view.name ?? view.heading} matches ${words}`,
  clear: 'Clear',
  everywhere: 'Search everywhere',
};

function AppField() {
  const view = usePageSearchView();
  return view ? <input aria-label="app field" value={view.words} onChange={(e) => view.onWords(e.target.value)} /> : null;
}
function List({ title, start = '' }: { title: string; start?: string }) {
  const [words, setWords] = useState(start);
  const shown = PEOPLE.filter((p) => p.includes(words));
  return (
    <main>
      <h1>{title}</h1>
      <SearchField value={words} onValueChange={setWords} label={`Search ${title}`} clearLabel="Clear search" />
      {shown.length === 0 && <EmptyFiltered title="None" clearLabel="Clear filters" onClear={() => setWords('')} />}
      <ul>{shown.map((p) => <li key={p}>{p}</li>)}</ul>
    </main>
  );
}

let store: PageSearchStore;
let view: ReturnType<typeof render> | null = null;
/** Goes to an address, as a link, the menu or Back does: another page is mounted. */
function go(address: string, page: React.ReactNode = <List title={address} />) {
  window.history.pushState({}, '', address);
  const tree = <PageSearchProvider value={{ store, labels, onEverywhere }}><AppField /><div key={address}>{page}</div></PageSearchProvider>;
  if (view) view.rerender(tree);
  else view = render(tree);
}
const field = () => screen.getByLabelText('app field');
const type = (words: string) => fireEvent.change(field(), { target: { value: words } });
const rows = () => screen.queryAllByRole('listitem').length;
/** The tab is loaded again: only what the tab stored is left. */
function reload(owner = '1:1') {
  view?.unmount();
  view = null;
  const stored = window.sessionStorage.getItem('whity.page-search');
  forgetPageSearch();
  if (stored) window.sessionStorage.setItem('whity.page-search', stored);
  store = createPageSearchStore(owner);
}

beforeEach(() => {
  forgetPageSearch();
  view = null;
  store = createPageSearchStore('1:1');
  onEverywhere.mockClear();
});

describe('each screen’s own text', () => {
  it('goes along to the next screen, and an edit there leaves the first alone', () => {
    go('/a'); type('flour');
    expect(rows()).toBe(2);
    go('/b');
    expect(field()).toHaveValue('flour');
    expect(rows()).toBe(2);
    type('sugar');
    go('/a');
    expect(field()).toHaveValue('flour');
    expect(rows()).toBe(2);
    go('/b');
    expect(field()).toHaveValue('sugar');
  });

  it('stays cleared where it was cleared', () => {
    go('/a'); type('flour');
    go('/b'); fireEvent.click(screen.getByRole('button', { name: 'Clear' }));
    expect(rows()).toBe(3);
    go('/a');
    expect(field()).toHaveValue('flour');
    go('/b');
    expect(field()).toHaveValue('');
  });

  it('goes to a screen that was opened before, if nothing was typed there', () => {
    go('/c');
    go('/a'); type('flour');
    go('/c');
    expect(field()).toHaveValue('flour');
  });

  it('passes over a page without a list', () => {
    go('/a'); type('flour');
    go('/record/7', <main><h1>Record</h1></main>);
    expect(screen.queryByLabelText('app field')).toBeNull();
    go('/b');
    expect(field()).toHaveValue('flour');
  });

  it('lets a link’s own search win, and a link’s filter', () => {
    go('/a'); type('flour');
    go('/b?q=sugar', <List title="b" start="sugar" />);
    expect(field()).toHaveValue('sugar');
    go('/d'); type('salt');
    go('/d?tag=3');
    expect(field()).toHaveValue('');
    go('/d');
    expect(field()).toHaveValue('salt');
    go('/e?tag=3');
    expect(field()).toHaveValue('');
  });

  it('outlives a reload of the tab', () => {
    go('/a'); type('flour');
    reload();
    go('/a');
    expect(field()).toHaveValue('flour');
    go('/b');
    expect(field()).toHaveValue('flour');
  });

  it('is gone in another workspace, on the open list too, and stays gone back in the first', () => {
    go('/a'); type('flour');
    act(() => store.belongTo('1:2'));
    expect(field()).toHaveValue('');
    go('/b');
    expect(field()).toHaveValue('');
    act(() => store.belongTo('1:1'));
    go('/a');
    expect(field()).toHaveValue('');
  });

  it('is gone after signing out, and for somebody else in the same tab', () => {
    go('/a'); type('flour');
    reload('2:1');
    go('/a');
    expect(field()).toHaveValue('');
    type('sugar');
    forgetPageSearch();
    expect(window.sessionStorage.getItem('whity.page-search')).toBeNull();
  });

  it('remembers Everywhere for the screen it was chosen on', () => {
    go('/a'); act(() => store.setPlace('everywhere'));
    go('/b');
    expect(store.place()).toBe('page');
    go('/a');
    expect(store.place()).toBe('everywhere');
  });
});

describe('one field', () => {
  it('is the app’s: the list draws none, and says what it shows', () => {
    go('/a');
    expect(screen.queryByRole('searchbox')).toBeNull();
    type('flour');
    expect(screen.getByText('Showing results for flour')).toBeInTheDocument();
    type('zzz');
    expect(screen.getByText('Nothing in /a matches zzz')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Search everywhere' }));
    expect(onEverywhere).toHaveBeenCalledWith('zzz');
  });

  it('is the list’s own where the app has none', () => {
    render(<PageSearchProvider value={null}><List title="a" /></PageSearchProvider>);
    expect(screen.getByRole('searchbox')).toBeInTheDocument();
  });

  it('leaves a dialog its own, and a second list on the page', () => {
    go('/a', <><List title="a" /><Dialog open><DialogContent aria-describedby={undefined}><DialogTitle>Pick</DialogTitle><SearchField value="" onValueChange={() => {}} label="In the dialog" clearLabel="x" /></DialogContent></Dialog></>);
    expect(screen.getAllByRole('searchbox', { hidden: true })).toHaveLength(1);
    expect(screen.getByRole('searchbox', { name: 'In the dialog' })).toBeInTheDocument();
    go('/two', <><SearchField value="" onValueChange={() => {}} label="First" clearLabel="x" /><SearchField value="" onValueChange={() => {}} label="Second" clearLabel="x" /></>);
    expect(screen.getByRole('searchbox')).toHaveAccessibleName('Second');
  });

  it('filters a table, and asks a table’s server at once for text that came along', () => {
    const table = (search?: { value: string; onSearchChange: (v: string) => void }) => (
      <DataTable data={PEOPLE.map((name) => ({ name }))} columns={[{ accessorKey: 'name', header: 'Name' }]} enableGlobalFilter={!search} search={search} />
    );
    go('/a', table()); type('flour');
    expect(screen.getAllByRole('row')).toHaveLength(3);
    const onSearchChange = jest.fn();
    go('/b', table({ value: '', onSearchChange }));
    expect(onSearchChange).toHaveBeenCalledWith('flour');
  });

  it('goes with a table that shows a message in place of its rows, and comes back', () => {
    const table = (overrideContent?: React.ReactNode) => (
      <DataTable data={[{ name: 'Awss' }]} columns={[{ accessorKey: 'name', header: 'Name' }]} enableGlobalFilter overrideContent={overrideContent} />
    );
    go('/a', table());
    expect(field()).toBeInTheDocument();
    go('/a', table(<p>Access denied</p>));
    expect(screen.getByText('Access denied')).toBeInTheDocument();
    expect(screen.queryByLabelText('app field')).toBeNull();
    go('/a', table());
    expect(field()).toBeInTheDocument();
  });
});
