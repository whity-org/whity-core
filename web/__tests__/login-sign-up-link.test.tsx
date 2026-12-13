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

  // WHIT-1616: a password-only server has no "above" to continue with.
  test("from a form with no sign-in provider: the form's own workspace, and the way back", async () => {
    signUp = { workspace: false, joinSlug: 'another-workspace' };
    const slug = 'ab12'.repeat(16);
    window.history.replaceState(null, '', `/login?form=${slug}&next=/forms/5&join=example-bakery`);
    renderLogin();

    const link = await screen.findByRole('link', { name: 'Create your account' });
    expect(link).toHaveAttribute('href', `/join/example-bakery?form=${slug}&next=%2Fforms%2F5`);
    expect(screen.queryByTestId('form-sign-in-note')).not.toBeInTheDocument();
    window.history.replaceState(null, '', '/login');
  });

  test('from a form whose workspace takes no sign-ups: no link', async () => {
    signUp = { workspace: false, joinSlug: 'another-workspace' };
    window.history.replaceState(null, '', `/login?form=${'ab12'.repeat(16)}&next=/forms/5`);
    renderLogin();

    await waitFor(() => expect(screen.queryByTestId('login-sign-up')).not.toBeInTheDocument());
    window.history.replaceState(null, '', '/login');
  });
});
