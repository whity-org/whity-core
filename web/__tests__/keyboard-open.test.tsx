/**
 * Whether a phone's keyboard is open (WHIT-1709): it counts as closed only a moment after
 * the field lets go, so a bar that comes back doesn't move the page under a tap that is
 * still landing.
 */

import React from 'react';
import { act, render, screen } from '@testing-library/react';
import { useKeyboardOpen } from '@whity/ui/phone-tab-bar';

function Page() {
  return (
    <>
      <input aria-label="Name" />
      <input aria-label="City" />
      <button type="button">Next</button>
      <p>{useKeyboardOpen() ? 'open' : 'closed'}</p>
    </>
  );
}

const focus = (element: HTMLElement) => act(() => element.focus());

it('stays open while a tap away from the field lands, and from one field to the next', () => {
  jest.useFakeTimers();
  const matchMedia = window.matchMedia;
  window.matchMedia = ((query: string) => ({ matches: query === '(pointer: coarse)' })) as unknown as typeof window.matchMedia;
  render(<Page />);

  focus(screen.getByLabelText('Name'));
  expect(screen.getByText('open')).toBeTruthy();

  focus(screen.getByRole('button'));
  act(() => void jest.advanceTimersByTime(200));
  expect(screen.getByText('open')).toBeTruthy();
  focus(screen.getByLabelText('City'));
  act(() => void jest.advanceTimersByTime(1000));
  expect(screen.getByText('open')).toBeTruthy();

  focus(screen.getByRole('button'));
  act(() => void jest.advanceTimersByTime(1000));
  expect(screen.getByText('closed')).toBeTruthy();

  window.matchMedia = matchMedia;
  jest.useRealTimers();
});
