/** WHIT-2300: amounts, phone numbers and dates in a result read from left to right between Arabic words too (CU.1). */
import { render } from '@testing-library/react';
import { Marked } from '@/components/shell/search-results';

const parts = (text: string, words: string[] = []) => {
  const { container } = render(<Marked text={text} words={words} />);
  expect(container.textContent).toBe(text);
  return [...container.querySelectorAll('bdi[dir=ltr]')].map((part) => part.textContent);
};

it.each([
  ['غير مدفوعة · $522.00', ['$522.00']],
  ['مدفوعة · JOD 312.000', ['JOD 312.000']],
  ['خصم −$35.00 على الطلب', ['−$35.00']],
  ['INV-2026-0114 · نورثويند', ['INV-2026-0114']],
  ['اتصل على +962 79 100 0142، من فضلك', ['+962 79 100 0142']],
  ['الهاتف (079) 100 0142', ['(079) 100 0142']],
  ['قبل 2027-01-05 أو 27/10/2026', ['2027-01-05', '27/10/2026']],
  ['في 27 Oct 2026 الساعة 14:30', ['27 Oct 2026', '14:30']],
  ['زبدة، صندوق 5 كغ (نحو 10)', ['5', '10']],
  ['١٢ صندوقًا من Northwind', []],
  ['$96.00', ['$96.00']],
])('%s', (text, wanted) => {
  expect(parts(text)).toEqual(wanted);
});

it('still underlines the words that matched, inside them too', () => {
  const { container } = render(<Marked text="فاتورة INV-2026-0114 · نورثويند" words={['فاتوره', '0114']} />);
  expect([...container.querySelectorAll('mark')].map((mark) => mark.textContent)).toEqual(['فاتورة', '0114']);
});
