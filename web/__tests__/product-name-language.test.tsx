import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { useTranslation } from '@whity/features/i18n';
import { AppLanguageProvider } from '@/lib/app-language-provider';

/** WHIT-1819: an Arabic sentence names the product as the product writes itself in Arabic. */
let branding: Record<string, unknown>;
jest.mock('@/lib/branding-context', () => ({ useBranding: () => branding }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 1 } }) }));
jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard' }));

const NAMES = { en: 'Learnco', ar: 'ليرنكو' };

function Ask() {
  return <p>{useTranslation('common')('ask', 'How easy is {product}?')}</p>;
}

function open(language: string, productName: string) {
  branding = { productName, skin: { name: { en: 'Bold' }, brand: { name: NAMES }, words: { strings: {} } } };
  global.fetch = jest.fn(async (url: string) => ({
    ok: true,
    status: 200,
    json: async () =>
      url === '/api/v1/languages'
        ? { languages: [{ code: 'en', name: 'English', direction: 'ltr' }, { code: 'ar', name: 'العربية', direction: 'rtl' }] }
        : url === '/api/v1/settings/language'
          ? { language_code: language }
          : { translations: {} },
  })) as unknown as typeof fetch;
  render(<AppLanguageProvider><Ask /></AppLanguageProvider>);
}

afterEach(() => localStorage.clear());

it.each([
  ['ar', 'Learnco', 'How easy is ليرنكو?'],
  ['en', 'Learnco', 'How easy is Learnco?'],
  ['ar', 'Orbit', 'How easy is Orbit?'],
])('in %s, a product called %s', async (language, name, sentence) => {
  open(language, name);
  await waitFor(() => expect(document.documentElement.lang).toBe(language));
  await waitFor(() => expect(screen.getByText(sentence)).toBeInTheDocument());
});
