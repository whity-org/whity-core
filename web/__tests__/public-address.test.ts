import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { publicAddressFrom } from '@/lib/public-address';
import { metadata } from '@/app/register/layout';

const from = (values: Record<string, string>, hops = 0) => publicAddressFrom(new Headers(values), hops)?.href ?? null;

describe('the address page data is written with', () => {
  it('is the one the visitor used', () => {
    expect(from({ host: 'app.example.com', 'x-forwarded-proto': 'https' })).toBe('https://app.example.com/');
    expect(from({ host: 'localhost:3000', 'x-forwarded-proto': 'http' })).toBe('http://localhost:3000/');
    expect(from({ host: 'localhost:3000' })).toBe('http://localhost:3000/');
  });

  it('takes the nearest trusted proxy\'s word, not the visitor\'s', () => {
    const sent = { host: 'web:3000', 'x-forwarded-host': 'evil.example, app.example.com', 'x-forwarded-proto': 'http, https' };
    expect(from(sent, 1)).toBe('https://app.example.com/');
    expect(from({ ...sent, host: 'app.example.com' }, 0)).toBe('https://app.example.com/');
  });

  it('is left out when the host is not a plain host', () => {
    expect(from({})).toBeNull();
    expect(from({ host: 'a b/c' })).toBeNull();
    expect(from({ host: 'app.example.com:99999' })).toBeNull();
  });

  it('is what the root layout starts full addresses from', () => {
    const layout = readFileSync(join(__dirname, '../app/layout.tsx'), 'utf8');
    expect(layout).toContain('publicAddressFrom(await headers())');
    expect(layout).toContain('metadataBase: address');
  });

  it('names one sign-up page, whatever plan or add-on the link carried', () => {
    expect(metadata.alternates?.canonical).toBe('/register');
  });
});
