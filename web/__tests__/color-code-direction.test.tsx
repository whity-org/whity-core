import { fireEvent, render, screen } from '@testing-library/react';
import { ColorPicker } from '@whity/ui/color-picker';

/** In Arabic a code such as #F59E0B was drawn as "F59E0B#": it starts with a letter. */
describe('a colour code on a right-to-left page', () => {
  it('is always written left to right', () => {
    render(
      <div dir="rtl">
        <ColorPicker value="#f59e0b" />
      </div>
    );
    expect(screen.getByText('#f59e0b')).toHaveAttribute('dir', 'ltr');

    fireEvent.click(screen.getByRole('button', { name: /f59e0b/i }));
    expect(screen.getByPlaceholderText('#000000')).toHaveAttribute('dir', 'ltr');
    for (const shown of screen.getAllByText('#f59e0b')) expect(shown).toHaveAttribute('dir', 'ltr');
  });

  it('leaves the words of an empty field to the page', () => {
    render(<ColorPicker placeholder="اختر لوناً" />);
    expect(screen.getByText('اختر لوناً')).not.toHaveAttribute('dir');
  });
});
