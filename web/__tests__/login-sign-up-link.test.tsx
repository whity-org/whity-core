import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import { useRouter } from 'next/navigation';
import LoginPage from '@/app/login/page';
import { AuthProvider } from '@/lib/auth-context';
import { ToastProvider } from '@/lib/toast-context';

/**
 * "New here?" on the sign-in page offers only what the server will do: workspace
 * sign-up when the operator opened it, else the one workspace's join link, else
 * nothing (a self-hosted install for one organisation).
 */

jest.mock('next/navigation', () => ({
  useRouter: jest.fn(),
  useSearchParams: () => new URLSearchParams(),
}));

// The buttons report what the providers list said; the real one fetches it.
let signUp: { workspace: boolean; joinSlug: string | null } | undefined;
jest.mock('@/components/sso-login-buttons', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { useEffect } = require('react');
  return {
    SsoLoginButtons: ({ onLoaded, form }: { onLoaded?: (info: { providers: unknown[]; passwordSignIn: boolean; signUp: unknown }) => void; form?: string }) => {
      useEffect(() => {
        onLoaded?.({ providers: [], passwordSignIn: true, signUp });
      }, [onLoaded]);
      return <span data-testid="sso-buttons" data-form={form ?? ''}>Continue with Whity ID</span>;
    },
  };
});

jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  LanguageSwitcher: () => null,
}));

jest.mock('@/components/auth/sign-in-brand-panel', () => ({
  SignInBrandPanel: () => null,
}));

jest.mock('@/lib/api/client', () => {
  const failed = async () => ({ data: undefined, error: undefined, response: { ok: false, status: 401 } });
  return { api: { GET: failed, POST: failed } };
});

function renderLogin() {
  render(
    <AuthProvider>
      <ToastProvider>
        <LoginPage />
      </ToastProvider>
    </AuthProvider>
  );
}

describe('LoginPage "New here?" link', () => {
  beforeEach(() => {
    (useRouter as jest.Mock).mockReturnValue({ push: jest.fn() });
  });

  test('offers workspace sign-up when it is open', async () => {
    signUp = { workspace: true, joinSlug: null };
    renderLogin();

    const link = await screen.findByRole('link', { name: 'Create a workspace' });
    expect(link).toHaveAttribute('href', '/register');
  });

  test('hides it when sign-up is closed and no workspace takes sign-ups', async () => {
    signUp = { workspace: false, joinSlug: null };
    renderLogin();

    await waitFor(() => expect(screen.getByPlaceholderText('Enter your password')).toBeInTheDocument());
    expect(screen.queryByTestId('login-sign-up')).not.toBeInTheDocument();
    expect(screen.queryByText('Create a workspace')).not.toBeInTheDocument();
  });

  test("points to the one workspace's join link", async () => {
    signUp = { workspace: false, joinSlug: 'example-bakery' };
    renderLogin();

    const link = await screen.findByRole('link', { name: 'Create your account' });
    expect(link).toHaveAttribute('href', '/join/example-bakery');
    expect(screen.queryByText('Create a workspace')).not.toBeInTheDocument();
  });
});
