/**
 * The operator's credit beside "Built on Whity" (branding.credit_label / _url).
 */
import { render, screen } from '@testing-library/react';
import { parseOperatorCredit } from '@/lib/operator-credit';
import { parseBrandingResponse } from '@/lib/branding-context';
import { OperatorCreditLine } from '@/components/operator-credit';

describe('parseOperatorCredit', () => {
  it('keeps the words, and the address only when it is https', () => {
    expect(parseOperatorCredit({ label: 'Enabled by Example Partner', url: null })).toEqual({ label: 'Enabled by Example Partner', url: null });
    expect(parseOperatorCredit({ label: 'Enabled by Example Partner', url: 'https://partner.example' })).toEqual({
      label: 'Enabled by Example Partner',
      url: 'https://partner.example',
    });
    expect(parseOperatorCredit({ label: 'Enabled by Example Partner', url: 'javascript:alert(1)' })).toEqual({
      label: 'Enabled by Example Partner',
      url: null,
    });
  });

  it('is null without words', () => {
    expect(parseOperatorCredit(null)).toBeNull();
    expect(parseOperatorCredit({ label: '  ', url: 'https://partner.example' })).toBeNull();
  });

  it('comes through the branding body', () => {
    const parsed = parseBrandingResponse({ data: { siteName: 'Example Bakery', credit: { label: 'Enabled by Example Partner', url: null } } });
    expect(parsed?.branding.credit).toEqual({ label: 'Enabled by Example Partner', url: null });
    expect(parseBrandingResponse({ data: { siteName: 'Example Bakery' } })?.branding.credit).toBeNull();
  });
});

describe('OperatorCreditLine', () => {
  it('links to the operator when it gave an address', () => {
    render(<OperatorCreditLine credit={{ label: 'Enabled by Example Partner', url: 'https://partner.example' }} />);
    const link = screen.getByRole('link', { name: 'Enabled by Example Partner' });
    expect(link).toHaveAttribute('href', 'https://partner.example');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
  });

  it('shows plain words without one, and nothing without a credit', () => {
    const { container, rerender } = render(<OperatorCreditLine credit={{ label: 'Enabled by Example Partner', url: null }} />);
    expect(screen.getByText('Enabled by Example Partner').tagName).toBe('SPAN');
    rerender(<OperatorCreditLine credit={null} />);
    expect(container).toBeEmptyDOMElement();
  });
});
