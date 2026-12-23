/** The buttons inside a field stay inside it, and off its text (WHIT-1830). */
import { render, screen } from '@testing-library/react';
import { Input } from '@whity/ui/input';

it('gives a number field’s width to the box its buttons sit in', () => {
  render(<Input type="number" className="w-24 text-end sm:max-w-40" aria-label="Share" defaultValue="50" />);
  const field = screen.getByRole('spinbutton', { name: 'Share' });
  expect(field.parentElement).toHaveClass('w-24', 'sm:max-w-40');
  expect(field.parentElement).not.toHaveClass('w-full');
  expect(field).toHaveClass('w-full', 'text-end');
  expect(field.parentElement).toContainElement(screen.getByRole('button', { name: 'Increase value' }));
});

it('leaves room beside a picked date for the clear button', () => {
  const { rerender } = render(<Input type="date" aria-label="First day" value="2026-12-23" onChange={() => undefined} />);
  const trigger = () => document.querySelector('[data-slot=date-picker-trigger]');
  expect(trigger()).toHaveClass('pe-14');
  rerender(<Input type="date" aria-label="First day" value="" onChange={() => undefined} />);
  expect(trigger()).toHaveClass('pe-8');
});
