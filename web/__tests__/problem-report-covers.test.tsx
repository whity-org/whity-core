/** WHIT-2180: covering more of the picture by hand and with the keyboard. */
import { fireEvent, render, screen } from '@testing-library/react';
import { PictureCovers } from '@/components/problem-reports/picture-covers';

it('adds, moves, resizes, removes and takes back covers with the keyboard, and keeps them on the picture', () => {
  const done = jest.fn();
  const drawing = { canvas: document.createElement('canvas'), width: 1000, height: 500 };
  render(<PictureCovers drawing={drawing} covers={[{ x: 10, y: 10, w: 100, h: 50 }]} footer="" onDone={done} />);
  const result = () => {
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    return done.mock.calls.at(-1)![0];
  };
  const first = () => screen.getByRole('button', { name: /^Cover 1\./ });

  fireEvent.keyDown(first(), { key: 'ArrowRight' });
  fireEvent.keyDown(first(), { key: 'ArrowDown', shiftKey: true });
  expect(result()).toEqual([{ x: 18, y: 10, w: 100, h: 58 }]);
  for (let i = 0; i < 5; i++) fireEvent.keyDown(first(), { key: 'ArrowLeft' });
  expect(result()[0].x).toBe(0);

  fireEvent.click(screen.getByRole('button', { name: 'Add a cover' }));
  expect(result()).toHaveLength(2);
  fireEvent.keyDown(first(), { key: 'Delete' });
  expect(result()).toHaveLength(1);
  fireEvent.click(screen.getByRole('button', { name: 'Undo' }));
  expect(result()).toHaveLength(2);
});
