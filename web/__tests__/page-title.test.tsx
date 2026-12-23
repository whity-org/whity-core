import { render, screen } from '@testing-library/react';
import { PageTitle, countLines } from '@whity/ui/page-title';

const box = (top: number, height = 40) => ({ top, bottom: top + height, left: 10, right: 210 - top });

describe('PageTitle', () => {
  const observer = global.ResizeObserver;
  afterEach(() => {
    global.ResizeObserver = observer;
    jest.restoreAllMocks();
  });

  function show(boxes: { top: number; bottom: number }[]) {
    global.ResizeObserver = class {
      constructor(private readonly run: () => void) {}
      observe() { this.run(); }
      unobserve() {}
      disconnect() {}
    } as unknown as typeof ResizeObserver;
    jest.spyOn(HTMLElement.prototype, 'getClientRects').mockReturnValue(boxes as unknown as DOMRectList);
    render(<h1><PageTitle>Final examination</PageTitle></h1>);
    return screen.getByText('Final examination');
  }

  it('counts lines, not boxes: a line with both scripts has several', () => {
    expect(countLines([])).toBe(0);
    expect(countLines([box(0), box(4, 32), box(0), box(50)])).toBe(2);
    expect(countLines([box(100), box(0), box(50)])).toBe(3);
  });

  it('is long from its third line on', () => {
    const title = show([box(0), box(50)]);
    expect(title).not.toHaveAttribute('data-long');
    expect(title.style.getPropertyValue('--title-line')).toBe('150px');
    document.body.innerHTML = '';
    expect(show([box(0), box(50), box(100)])).toHaveAttribute('data-long');
  });
});
