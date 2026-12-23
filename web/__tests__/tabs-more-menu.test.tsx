/**
 * Tabs that don't fit the strip go into its More menu, with their counts, and
 * the strip never scrolls (WHIT-1815). jsdom lays nothing out, so every tab here
 * is 100px wide and the strip as wide as the test says.
 */
import React, { useState } from 'react';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Tabs, TabsList, TabsMoreLabelProvider, TabsTrigger } from '@whity/ui/tabs';

let room = 1000;
let resized: (() => void)[] = [];
const kept: [string, PropertyDescriptor | undefined][] = [];
const visibleTabs = (list: Element) => Array.from(list.querySelectorAll<HTMLElement>('[role="tab"]')).filter((tab) => !tab.hidden);

beforeAll(() => {
  const measure = (name: string, get: (this: HTMLElement) => number) => {
    kept.push([name, Object.getOwnPropertyDescriptor(HTMLElement.prototype, name)]);
    Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get });
  };
  measure('clientWidth', function () { return room; });
  measure('offsetWidth', function () { return this.hidden ? 0 : 100; });
  measure('scrollWidth', function () { return this.getAttribute('role') === 'tablist' ? Math.max(room, visibleTabs(this).length * 100) : 0; });
});
afterAll(() => {
  for (const [name, was] of kept) {
    if (was) Object.defineProperty(HTMLElement.prototype, name, was);
    else delete (HTMLElement.prototype as unknown as Record<string, unknown>)[name];
  }
});
const realObserver = global.ResizeObserver;
beforeEach(() => {
  resized = [];
  global.ResizeObserver = class {
    constructor(callback: () => void) { resized.push(callback); }
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
});
afterEach(() => { global.ResizeObserver = realObserver; });

const onClick = jest.fn();
function Strip() {
  const [tab, setTab] = useState('a');
  return (
    <TabsMoreLabelProvider label="المزيد">
      <Tabs value={tab} onValueChange={setTab}>
        <TabsList aria-label="Sections">
          <TabsTrigger value="a">Alpha</TabsTrigger>
          <TabsTrigger value="b">Beta</TabsTrigger>
          <TabsTrigger value="c">Gamma</TabsTrigger>
          <TabsTrigger value="d">Delta <span data-testid="count">7</span></TabsTrigger>
          <TabsTrigger value="e" onClick={onClick}>Epsilon</TabsTrigger>
        </TabsList>
      </Tabs>
    </TabsMoreLabelProvider>
  );
}
const shown = () => visibleTabs(screen.getByRole('tablist')).map((tab) => tab.textContent);

it('has no menu when every tab fits', () => {
  room = 500;
  render(<Strip />);
  expect(shown()).toEqual(['Alpha', 'Beta', 'Gamma', 'Delta 7', 'Epsilon']);
});

it('moves what does not fit into the menu, and a choice there opens that tab in the strip', async () => {
  room = 350;
  render(<Strip />);
  expect(shown()).toEqual(['Alpha', 'Beta', 'المزيد']);

  await userEvent.click(screen.getByRole('tab', { name: 'المزيد' }));
  const menu = await screen.findByRole('menu');
  expect(within(menu).getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['Gamma', 'Delta 7', 'Epsilon']);
  // The copy in the menu doesn't repeat ids tests and labels look up.
  expect(screen.getAllByTestId('count')).toHaveLength(1);

  await userEvent.click(within(menu).getByRole('menuitem', { name: 'Epsilon' }));
  expect(onClick).toHaveBeenCalledTimes(1);
  expect(shown()).toEqual(['Alpha', 'Epsilon', 'المزيد']);
  expect(screen.getByRole('tab', { name: 'Epsilon' })).toHaveAttribute('aria-selected', 'true');
});

it('brings the tabs back when there is room again', () => {
  room = 250;
  render(<Strip />);
  expect(shown()).toEqual(['Alpha', 'المزيد']);
  room = 900;
  act(() => resized.forEach((callback) => callback()));
  expect(shown()).toEqual(['Alpha', 'Beta', 'Gamma', 'Delta 7', 'Epsilon']);
});
