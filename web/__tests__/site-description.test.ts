import { siteDescription } from '@/lib/site-description';

describe('the default page description', () => {
  it('says what Whity is for a business', () => {
    expect(siteDescription('Whity')).toBe(
      'Business software for invoices, stock, bookings, documents and approvals, in Arabic and English.'
    );
  });

  it('says nothing about Whity on a site with its own brand', () => {
    expect(siteDescription('Example Bakery')).toBeUndefined();
  });
});
