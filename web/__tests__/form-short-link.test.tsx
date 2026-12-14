import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { FormShortLink } from '@whity/features/forms';
import { readFormSlug } from '@/lib/form-return';

const LONG = `https://forms.example.test/f/${'a1'.repeat(32)}`;

describe('the short link of a form (WHIT-1618)', () => {
  it('saves a chosen ending in lowercase and shows why one was refused', async () => {
    const onChange = jest.fn().mockResolvedValueOnce('Another form already uses this ending.').mockResolvedValueOnce(null);
    render(<FormShortLink url={LONG} alias={null} disabled={false} onChange={onChange} />);
    expect(screen.getByText('forms.example.test/f/')).toBeInTheDocument();

    const box = screen.getByLabelText('Short link');
    await userEvent.type(box, 'Ethics-2027');
    await userEvent.click(screen.getByRole('button', { name: 'Save short link' }));
    expect(onChange).toHaveBeenCalledWith({ alias: 'ethics-2027' });
    expect(await screen.findByRole('alert')).toHaveTextContent('Another form already uses this ending.');
  });

  it('says what an ending may hold without asking the server', async () => {
    const onChange = jest.fn();
    render(<FormShortLink url={LONG} alias={null} disabled={false} onChange={onChange} />);
    await userEvent.type(screen.getByLabelText('Short link'), 'my form');
    await userEvent.click(screen.getByRole('button', { name: 'Save short link' }));
    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(onChange).not.toHaveBeenCalled();
  });

  it('makes one, and removes the one there is', async () => {
    const onChange = jest.fn().mockResolvedValue(null);
    const { unmount } = render(<FormShortLink url={LONG} alias={null} disabled={false} onChange={onChange} />);
    await userEvent.click(screen.getByRole('button', { name: 'Make one for me' }));
    expect(onChange).toHaveBeenLastCalledWith({ generate: true });
    unmount();
    render(<FormShortLink url="https://forms.example.test/f/ethics" alias="ethics" disabled={false} onChange={onChange} />);
    await userEvent.click(screen.getByRole('button', { name: 'Remove' }));
    expect(onChange).toHaveBeenLastCalledWith({ alias: null });
  });

  it('is carried through sign-in like the long one', () => {
    expect(readFormSlug('Ethics-2027')).toBe('ethics-2027');
    expect(readFormSlug('a1'.repeat(32))).toBe('a1'.repeat(32));
    for (const bad of ['//evil.test', 'a b', 'ab', '-x-', 'a/b', 'a'.repeat(50)]) expect(readFormSlug(bad)).toBeNull();
  });
});
