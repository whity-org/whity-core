import React from 'react';
import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import { useRouter } from 'next/navigation';
import LoginPage from '@/app/login/page';
import { AuthProvider } from '@/lib/auth-context';
import { forgetLeftWorkspace, rememberLeftWorkspace } from '@/lib/workspaces/left-workspace';
import { ToastProvider } from '@/lib/toast-context';
import { ToastContainer } from '@/components/ui/toast-container';

// Mock next/navigation
jest.mock('next/navigation', () => ({
  useRouter: jest.fn(),
}));

// Stub the federated-login buttons: they fetch the public providers list on
// mount, which would otherwise consume one of the queued fetch mocks below and
// desync the login sequence. Their behaviour is covered by e2e (sso.spec.ts).
jest.mock('@/components/sso-login-buttons', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { useEffect } = require('react');
  // The page waits for the providers list before drawing a form (WHIT-1686):
  // report a password-only server at once.
  return {
    SsoLoginButtons: ({ onLoaded }: { onLoaded?: (info: unknown) => void }) => {
      useEffect(() => {
        onLoaded?.({ providers: [], passwordSignIn: true, signUp: { workspace: false, joinSlug: null }, emailCode: false, botCheck: null });
      }, [onLoaded]);
      return null;
    },
  };
});

// The language switcher in the sign-in shell needs the LanguageProvider the
// root layout supplies; this suite renders the page on its own.
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  LanguageSwitcher: () => null,
}));

// The brand panel's "Verify a document" would match this suite's /verify/i
// queries for the 2FA button; it has its own suite (verify-document-dialog).
jest.mock('@/components/auth/sign-in-brand-panel', () => ({
  SignInBrandPanel: () => null,
}));

// The page talks to the typed client. This stands in for it with a thin adapter
// onto the global fetch mock below, so each test still queues responses and
// asserts the endpoint, method and JSON body of the call the page makes. The
// AuthProvider's calls go through it too.
jest.mock('@/lib/api/client', () => {
  const call = async (method: string, path: string, options?: { body?: unknown }) => {
    const init: RequestInit = { method };
    if (options?.body !== undefined) {
      init.body = JSON.stringify(options.body);
    }
    const response = await (global.fetch as jest.Mock)(path, init);
    // The real client answers a 401 with one refresh and a replay. The queued
    // mocks below expect that refresh request right after the AuthProvider's
    // /me call, so reproduce it for the startup call.
    if (path === '/api/v1/me' && response?.status === 401) {
      await (global.fetch as jest.Mock)('/api/v1/auth/refresh', { method: 'POST' });
    }
    const body = typeof response?.json === 'function' ? await response.json().catch(() => undefined) : undefined;
    const failed = (response?.status ?? 0) >= 400;
    return { data: failed ? undefined : body, error: failed ? body : undefined, response };
  };
  return {
    api: {
      GET: (path: string, options?: { body?: unknown }) => call('GET', path, options),
      POST: (path: string, options?: { body?: unknown }) => call('POST', path, options),
    },
  };
});

// Mock global fetch
global.fetch = jest.fn();

/** The six code boxes (the OtpInput), and what they hold together. */
const codeBoxes = () =>
  screen.getAllByRole('textbox', { name: /Code from the app on your phone/i }) as HTMLInputElement[];
const codeValue = () => codeBoxes().map((box) => box.value).join('');

const mockRouter = {
  push: jest.fn(),
};

describe('LoginPage - 2FA Flow', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    (useRouter as jest.Mock).mockReturnValue(mockRouter);
    // Default: fail with 401 so the silent-refresh fetch in initializeAuth
    // (POST /api/v1/auth/refresh) doesn't consume a Once-mock intended for the
    // login endpoint.
    (global.fetch as jest.Mock).mockResolvedValue({ ok: false, status: 401 });
  });

  test('says which workspace the person just left (WHIT-1366)', async () => {
    rememberLeftWorkspace('Orbit');
    const page = render(<ToastProvider><AuthProvider><LoginPage /></AuthProvider></ToastProvider>);
    expect(await screen.findByTestId('login-left-workspace')).toHaveTextContent('You left Orbit.');
    page.unmount();
    forgetLeftWorkspace();
    render(<ToastProvider><AuthProvider><LoginPage /></AuthProvider></ToastProvider>);
    await screen.findByLabelText(/email/i);
    expect(screen.queryByTestId('login-left-workspace')).toBeNull();
  });

  // Test 1: 202 response triggers 2FA input
  test('test202ResponseTriggers2FAInput', async () => {
    // Mock initial /api/me call from AuthProvider
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    // Mock login endpoint returning 202 (2FA required)
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
      json: async () => ({ requires_2fa: true }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    // Wait for component to mount and /api/me call to complete
    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Fill in login form
    const emailInput = screen.getByPlaceholderText('Enter your email') as HTMLInputElement;
    const passwordInput = screen.getByPlaceholderText('Enter your password') as HTMLInputElement;
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    // Wait for 2FA form to appear
    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Verify email/password fields are hidden
    expect(screen.queryByPlaceholderText('Enter your email')).not.toBeInTheDocument();
    expect(screen.queryByPlaceholderText('Enter your password')).not.toBeInTheDocument();

    // Verify 2FA input is visible
    expect(codeBoxes()[0]).toBeInTheDocument();
  });

  // Test 2: 2FA code input accepts only digits
  test('test2FACodeInputAcceptsOnlyDigits', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Type letters and special characters into 2FA code input
    const codeInput = codeBoxes()[0];
    fireEvent.change(codeInput, { target: { value: 'abc123def456' } });

    // Should only contain digits, max 6 chars
    expect(codeValue()).toBe('123456');
  });

  // Test 3: 2FA submission calls /api/login/2fa
  test('test2FASubmissionCallsApi', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: true,
      json: async () => ({ success: true }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Enter 2FA code
    const codeInput = codeBoxes()[0];
    fireEvent.change(codeInput, { target: { value: '123456' } });

    // Submit 2FA form
    const verifyButton = screen.getByRole('button', { name: 'Continue' });
    fireEvent.click(verifyButton);

    // Wait for API call
    await waitFor(() => {
      expect(global.fetch).toHaveBeenCalledWith(
        expect.stringContaining('/api/v1/login/2fa'),
        expect.objectContaining({
          method: 'POST',
          body: expect.stringContaining('123456'),
        })
      );
    });
  });

  // Test 4: Invalid 2FA code shows error
  test('testInvalid2FACodeShowsError', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
      json: async () => ({ message: 'Invalid code' }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Enter invalid 2FA code
    const codeInput = codeBoxes()[0];
    fireEvent.change(codeInput, { target: { value: '000000' } });

    // Submit 2FA form
    const verifyButton = screen.getByRole('button', { name: 'Continue' });
    fireEvent.click(verifyButton);

    // Wait for error message
    await waitFor(() => {
      expect(screen.getByText(/Invalid authenticator code/i)).toBeInTheDocument();
    });

    // Code field should be cleared
    expect(codeValue()).toBe('');
  });

  // Test 5: Back button returns to login form
  test('testBackButtonReturnsToLoginForm', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click back button
    const backButton = screen.getByRole('button', { name: 'Start again' });
    fireEvent.click(backButton);

    // Wait for login form to reappear
    await waitFor(() => {
      expect(screen.getByPlaceholderText('Enter your email')).toBeInTheDocument();
      expect(screen.getByPlaceholderText('Enter your password')).toBeInTheDocument();
    });

    // Verify 2FA form is hidden
    expect(screen.queryByText(/Open your code app/)).not.toBeInTheDocument();
  });

  // Test 6: Successful 2FA redirects to dashboard
  test('testSuccessful2FARedirectsToDashboard', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: true,
      json: async () => ({ success: true }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Enter valid 2FA code
    const codeInput = codeBoxes()[0];
    fireEvent.change(codeInput, { target: { value: '123456' } });

    // Submit 2FA form
    const verifyButton = screen.getByRole('button', { name: 'Continue' });
    fireEvent.click(verifyButton);

    // Wait for redirect
    await waitFor(() => {
      expect(mockRouter.push).toHaveBeenCalledWith('/dashboard');
    });
  });

  // WHIT-1956: what they built in the demo waits; it never takes them off their way.
  test.each([
    ['?form=ethics-2027', '/f/ethics-2027', false],
    ['', '/setup/template', true],
  ])('signing in at /login%s with a demo waiting goes to %s', async (query, to, asks) => {
    window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: { v: 1, kind: 'bakery' }, at: Date.now() }));
    window.history.replaceState(null, '', `/login${query}`);
    let signedIn = false;
    (global.fetch as jest.Mock).mockReset().mockImplementation(async (url: string) => {
      if (url === '/api/v1/login') signedIn = true;
      const ok = signedIn;
      const body = url === '/api/v1/workspace/templates' ? { data: { offerPicker: true, templates: [] } } : { user: { id: 1, email: 'user@example.com', role: 'user', tenant_id: 1 } };
      return { ok, status: ok ? 200 : 401, json: async () => body };
    });
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );
    fireEvent.change(await screen.findByPlaceholderText('Enter your email'), { target: { value: 'user@example.com' } });
    fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'password123' } });
    fireEvent.click(screen.getByRole('button', { name: /sign in/i }));

    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith(to));
    expect((global.fetch as jest.Mock).mock.calls.some(([url]) => url === '/api/v1/workspace/templates')).toBe(asks);
    window.localStorage.clear();
    window.history.replaceState(null, '', '/login');
  });

  // WHIT-1775: only a value shaped like a form's public link leads to `/f/...`.
  test.each([
    ['a1'.repeat(32), `/f/${'a1'.repeat(32)}`],
    ['ethics-2027', '/f/ethics-2027'],
    ['../admin/users', '/dashboard'],
    ['//elsewhere.test', '/dashboard'],
    ['ethics-2027?next=x', '/dashboard'],
    ['ethics-2027\n', '/dashboard'],
    ['a/b', '/dashboard'],
  ])('signed in, coming from form %j, goes to %s', async (form, to) => {
    window.history.replaceState(null, '', `/login?form=${encodeURIComponent(form)}`);
    (global.fetch as jest.Mock).mockReset().mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => ({ user: { id: 1, email: 'user@example.com', role: 'user', tenant_id: 1 } }),
    });
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => expect(mockRouter.push).toHaveBeenCalled());
    expect(mockRouter.push.mock.calls.every(([path]: [string]) => path === to)).toBe(true);
    window.history.replaceState(null, '', '/login');
  });

  // Test 7: 2FA submit button disabled until 6 digits entered
  test('test2FASubmitButtonDisabledUntil6Digits', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    const verifyButton = screen.getByRole('button', { name: 'Continue' });

    // Initially disabled
    expect(verifyButton).toBeDisabled();

    // Type 5 digits - still disabled
    const codeInput = codeBoxes()[0];
    fireEvent.change(codeInput, { target: { value: '12345' } });
    expect(verifyButton).toBeDisabled();

    // Type 6 digits - now enabled
    fireEvent.change(codeInput, { target: { value: '123456' } });
    expect(verifyButton).not.toBeDisabled();
  });

  // Test 8: Email/password cleared after successful password validation
  test('testEmailPasswordClearedAfterPasswordValidation', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    const emailInput = screen.getByPlaceholderText('Enter your email') as HTMLInputElement;
    const passwordInput = screen.getByPlaceholderText('Enter your password') as HTMLInputElement;
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });

    expect(emailInput.value).toBe('user@example.com');
    expect(passwordInput.value).toBe('password123');

    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Verify fields are hidden (2FA form is shown)
    expect(screen.queryByPlaceholderText('Enter your email')).not.toBeInTheDocument();
  });

  // Test 9: Recovery code link toggles recovery form
  test('testRecoveryCodeLinkTogglesRecoveryForm', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click recovery code link
    const recoveryLink = screen.getByRole('button', { name: 'I don’t have my phone' });
    fireEvent.click(recoveryLink);

    // Recovery form should appear (check for recovery code input)
    await waitFor(() => {
      expect(screen.getByPlaceholderText('XXXX-XXXX-XXXX')).toBeInTheDocument();
    });

    // Authenticator form should be hidden
    expect(screen.queryByText(/Open your code app/)).not.toBeInTheDocument();
  });

  // Test 10: Recovery code input uppercases, drops invalid chars, and
  // auto-formats to the issued XXXX-XXXX-XXXX backup-code shape (WC-120).
  test('testRecoveryCodeInputValidation', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click recovery code link
    const recoveryLink = screen.getByRole('button', { name: 'I don’t have my phone' });
    fireEvent.click(recoveryLink);

    // Lowercase + an invalid char are normalized; hyphens are re-inserted in
    // groups of four so the value matches the issued XXXX-XXXX-XXXX format
    // (here a partial code typed so far: abc1d*2 -> ABC1-D2).
    const recoveryInput = await waitFor(() => {
      return screen.getByPlaceholderText('XXXX-XXXX-XXXX') as HTMLInputElement;
    });

    fireEvent.change(recoveryInput, { target: { value: 'abc1d*2' } });
    expect(recoveryInput.value).toBe('ABC1-D2');

    // A full 12-char code pasted WITHOUT hyphens is accepted intact and
    // formatted to the canonical 14-char hyphenated form (no truncation).
    fireEvent.change(recoveryInput, { target: { value: 'A1B2C3D4E5F6' } });
    expect(recoveryInput.value).toBe('A1B2-C3D4-E5F6');

    // The same code pasted WITH hyphens normalizes to the identical value.
    fireEvent.change(recoveryInput, { target: { value: 'a1b2-c3d4-e5f6' } });
    expect(recoveryInput.value).toBe('A1B2-C3D4-E5F6');
  });

  // Test 11: Recovery code submit button disabled until a full backup code
  // (XXXX-XXXX-XXXX, 14 chars) is entered (WC-120).
  test('testRecoveryCodeSubmitButtonDisabledUntilFullCode', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click recovery code link
    const recoveryLink = screen.getByRole('button', { name: 'I don’t have my phone' });
    fireEvent.click(recoveryLink);

    const verifyRecoveryButton = await waitFor(() => {
      return screen.getByRole('button', { name: /Verify Recovery Code/i });
    });

    // Initially disabled
    expect(verifyRecoveryButton).toBeDisabled();

    // A partial code (fewer than 12 digits) is still disabled.
    const recoveryInput = screen.getByPlaceholderText('XXXX-XXXX-XXXX');
    fireEvent.change(recoveryInput, { target: { value: 'A1B2C3D4E5' } });
    expect(verifyRecoveryButton).toBeDisabled();

    // A full 12-digit code (formatted to 14 chars) enables the button.
    fireEvent.change(recoveryInput, { target: { value: 'A1B2C3D4E5F6' } });
    expect((recoveryInput as HTMLInputElement).value).toBe('A1B2-C3D4-E5F6');
    expect(verifyRecoveryButton).not.toBeDisabled();
  });

  // Test 12: Back to Authenticator button returns to authenticator form
  test('testBackToAuthenticatorButtonReturnsToAuthForm', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click recovery code link to switch to recovery form
    const recoveryLink = screen.getByRole('button', { name: 'I don’t have my phone' });
    fireEvent.click(recoveryLink);

    // Wait for recovery input to appear
    await waitFor(() => {
      expect(screen.getByPlaceholderText('XXXX-XXXX-XXXX')).toBeInTheDocument();
    });

    // Click back to authenticator button
    const backButton = screen.getByRole('button', { name: /Back to Authenticator/i });
    fireEvent.click(backButton);

    // Authenticator form should reappear
    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Recovery form should be hidden (input should not exist)
    expect(screen.queryByPlaceholderText('XXXX-XXXX-XXXX')).not.toBeInTheDocument();
  });

  // Test 13: Invalid recovery code shows error
  test('testInvalidRecoveryCodeShowsError', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
      json: async () => ({ message: 'Invalid recovery code' }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Trigger 2FA form
    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeInTheDocument();
    });

    // Click recovery code link
    const recoveryLink = screen.getByRole('button', { name: 'I don’t have my phone' });
    fireEvent.click(recoveryLink);

    // Wait for recovery input to appear
    const recoveryInput = await waitFor(() => {
      return screen.getByPlaceholderText('XXXX-XXXX-XXXX') as HTMLInputElement;
    });

    // Enter a full but invalid recovery code (well-formed 12-digit code so the
    // button enables; the mocked backend rejects it with 401).
    fireEvent.change(recoveryInput, { target: { value: 'BAD1BAD2BAD3' } });
    expect(recoveryInput.value).toBe('BAD1-BAD2-BAD3');

    // Submit recovery form
    const verifyRecoveryButton = screen.getByRole('button', { name: /Verify Recovery Code/i });
    fireEvent.click(verifyRecoveryButton);

    // Wait for error message
    await waitFor(() => {
      expect(screen.getByText(/Invalid recovery code/i)).toBeInTheDocument();
    });

    // Recovery form should still be visible (not switched back) - check input is still there
    expect(screen.getByPlaceholderText('XXXX-XXXX-XXXX')).toBeInTheDocument();
  });

  // WHIT-1686: a refused sign-in says so in plain words, inline only.
  test('testFailedLoginShowsAPlainAlertAndNoToast', async () => {
    // Mock initial /api/me call from AuthProvider
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    // Mock login endpoint returning 401 (invalid credentials)
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
      json: async () => ({}),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeTruthy();
    });

    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'wrong-password' } });
    fireEvent.click(submitButton);

    // Inline Alert (WC-98) still renders (getByText throws if absent).
    await waitFor(() => {
      expect(screen.getByText('That email and password don’t match an account here.')).toBeTruthy();
    });

    // No technical toast with the HTTP status any more.
    expect(screen.queryByText(/Login failed/i)).toBeNull();
    expect(screen.queryByText(/401/)).toBeNull();

    // WHIT-2094: the way to a new password is in the refusal, and once on the page.
    expect(screen.getByTestId('login-error')).toHaveTextContent('Forgot your password? Choose a new one');
    expect(screen.getByTestId('login-refused-new-password')).toHaveAttribute('href', '/forgot-password');
    expect(screen.getAllByText('Forgot your password?')).toHaveLength(1);
    expect(screen.getByText(/Lost your password and your code app\?/)).toBeInTheDocument();
    fireEvent.change(passwordInput, { target: { value: 'another' } });
    expect(screen.queryByTestId('login-refused-new-password')).toBeNull();
    expect(screen.getByRole('link', { name: 'Forgot your password?' })).toHaveAttribute('href', '/forgot-password');
  });

  test('says that access is paused, and offers neither a code nor a new workspace', async () => {
    // Mock initial /api/me call from AuthProvider
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    // Mock login endpoint returning 401 (invalid credentials)
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
      json: async () => ({ error: "Your access is paused. Ask your workspace's administrator.", details: { reason: 'access_paused' } }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeTruthy();
    });

    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'wrong-password' } });
    fireEvent.click(submitButton);

    // Inline Alert (WC-98) still renders (getByText throws if absent).
    await waitFor(() => {
      expect(screen.getByText('Your access is paused. Ask your workspace’s administrator.')).toBeTruthy();
    });

    // No technical toast with the HTTP status any more.
    expect(screen.queryByText(/Login failed/i)).toBeNull();
    expect(screen.queryByText(/don’t match/)).toBeNull();
    expect(screen.getByTestId('login-error').querySelector('a, button')).toBeNull();
  });

  // WC-75: the requires_2fa (202) path must NOT fire an error toast.
  // WHIT-2094: the offer must not say who has an account. The page draws the same
  // refusal whatever the address, and even if the two answers ever read differently.
  test('a refusal and its offer are the same for an address with an account and one without', async () => {
    const refusalFor = async (email: string, message: string) => {
      (global.fetch as jest.Mock)
        .mockResolvedValueOnce({ ok: false, status: 401 }) // /me
        .mockResolvedValueOnce({ ok: false, status: 401 }) // refresh
        .mockResolvedValueOnce({ ok: false, status: 401, json: async () => ({ message }) });
      const page = render(<AuthProvider><ToastProvider><LoginPage /></ToastProvider></AuthProvider>);
      fireEvent.change(await screen.findByPlaceholderText('Enter your email'), { target: { value: email } });
      fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'wrong-password' } });
      fireEvent.click(screen.getByRole('button', { name: /sign in/i }));
      expect(await screen.findByTestId('login-refused-new-password')).toBeInTheDocument();
      const html = page.container.innerHTML.replaceAll(email, '').replace(/(id|for|aria-[a-z]+)="[^"]*"/g, '');
      page.unmount();
      return html;
    };

    const known = await refusalFor('known@example.com', 'Invalid credentials');
    const unknown = await refusalFor('nobody@example.com', 'No such account');
    expect(unknown).toBe(known);
    expect(known).not.toContain('No such account');
  });

  test('test202DoesNotFireErrorToast', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: false,
      status: 401,
    });

    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
      json: async () => ({ requires_2fa: true }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeTruthy();
    });

    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'user@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    // Advances to the 2FA step (getByText throws if absent)...
    await waitFor(() => {
      expect(screen.getByText(/Open your code app/)).toBeTruthy();
    });

    // ...without firing any "Login failed" error toast.
    expect(screen.queryByText(/Login failed/i)).toBeNull();
  });

  // WC-525 UX gap: a caller with no enrolled device whose mandatory-2FA grace
  // period has expired gets requires_2fa_enrollment, NOT requires_2fa — the
  // login page must show the setup wizard, not an unsatisfiable code prompt.
  test('test202EnrollmentResponseTriggersSetupWizardNotCodePrompt', async () => {
    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/me
    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: false, status: 401 }); // /api/v1/auth/refresh

    (global.fetch as jest.Mock).mockResolvedValueOnce({
      status: 202,
      ok: false,
      json: async () => ({ requires_2fa_enrollment: true, enrollment_token: 'enroll.jwt.token' }),
    });

    // TwoFactorSetupWizard's own POST /api/v1/auth/2fa/setup (bearerToken path).
    (global.fetch as jest.Mock).mockResolvedValueOnce({
      ok: true,
      json: async () => ({ secret: 'JBSWY3DPEHPK3PXP', qrCodeUrl: 'otpauth://totp/Whity:user?secret=JBSWY3DPEHPK3PXP' }),
    });

    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeTruthy();
    });

    const emailInput = screen.getByPlaceholderText('Enter your email');
    const passwordInput = screen.getByPlaceholderText('Enter your password');
    const submitButton = screen.getByRole('button', { name: /sign in/i });

    fireEvent.change(emailInput, { target: { value: 'locked-out@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password123' } });
    fireEvent.click(submitButton);

    // The setup wizard appears (QR/secret from /2fa/setup)...
    await waitFor(() => {
      expect(screen.getByText(/Enable Two-Factor Authentication/i)).toBeTruthy();
    });
    expect(screen.getByText('JBSWY3DPEHPK3PXP')).toBeTruthy();

    // ...never the unsatisfiable "enter your existing code" prompt.
    expect(screen.queryByText(/Open your code app/)).toBeNull();

    // The setup call carried the enrollment token as a Bearer, not a session cookie.
    const setupCall = (global.fetch as jest.Mock).mock.calls.find(
      ([url]) => url === '/api/v1/auth/2fa/setup'
    );
    expect(setupCall?.[1]?.headers?.Authorization).toBe('Bearer enroll.jwt.token');

    // Afterwards the sign-in form has the address already, and says what is next (WHIT-1923).
    (global.fetch as jest.Mock).mockResolvedValueOnce({ ok: true, json: async () => ({ backup_codes: ['AAAA'] }) });
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    fireEvent.change(screen.getByLabelText(/Enter the 6-digit code/), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    expect(await screen.findByTestId('login-just-enrolled')).toHaveTextContent('sign in once more');
    expect(screen.getByPlaceholderText('Enter your email')).toHaveValue('locked-out@example.com');
    expect(screen.getByPlaceholderText('Enter your password')).toHaveValue('');
  });
});

describe('LoginPage - forgot-password / account-recovery links (WC-password-reset-2fa-recovery)', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    (useRouter as jest.Mock).mockReturnValue(mockRouter);
    (global.fetch as jest.Mock).mockResolvedValue({ ok: false, status: 401 });
  });

  test('renders links to forgot-password and account-recovery on the login form', async () => {
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/Sign in to your account/i)).toBeInTheDocument();
    });

    // Under the Sign in button, as TplSignInTwoColumn draws it (WHIT-1044).
    expect(screen.getByRole('link', { name: /forgot your password\?/i })).toHaveAttribute(
      'href',
      '/forgot-password'
    );
    expect(screen.getByRole('link', { name: /recover your account/i })).toHaveAttribute(
      'href',
      '/account-recovery'
    );
  });
});

describe('LoginPage - returning from SSO with several workspaces (WHIT-848)', () => {
  const memberships = [
    { tenant_id: 1, tenant_name: 'Example Bakery', role: 'admin' },
    { tenant_id: 4, tenant_name: 'Example Clinic', role: 'admin' },
  ];

  // Answer by URL: the auth provider's own calls make queued mocks order-dependent.
  const respond = (pending: () => Promise<unknown>) => {
    (global.fetch as jest.Mock).mockImplementation((url: string, init?: RequestInit) => {
      if (url === '/api/v1/auth/select-tenant' && (init?.method ?? 'GET') === 'GET') {
        return pending();
      }
      return Promise.resolve({ ok: false, status: 401, json: async () => ({}) });
    });
  };

  const renderReturn = () => {
    window.history.pushState({}, '', '/login?sso=select');
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );
  };

  beforeEach(() => {
    jest.clearAllMocks();
    (useRouter as jest.Mock).mockReturnValue(mockRouter);
  });

  afterEach(() => {
    window.history.pushState({}, '', '/login');
  });

  test('shows the picker from the pending selection, without asking for a password', async () => {
    respond(() =>
      Promise.resolve({ ok: true, status: 200, json: async () => ({ data: { memberships } }) })
    );
    renderReturn();

    expect(await screen.findByRole('button', { name: /Example Bakery/ })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Example Clinic/ })).toBeInTheDocument();
    expect(document.querySelector('input[type="password"]')).not.toBeInTheDocument();
    expect(window.location.search).toBe('');
  });

  test('lists a workspace once when the person holds several roles in it', async () => {
    const severalRoles = [
      { tenant_id: 1, tenant_name: 'Example Bakery', role: 'admin', roles: ['admin', 'baker'] },
      // One row per role, as an older server answers.
      { tenant_id: 4, tenant_name: 'Example Clinic', role: 'doctor' },
      { tenant_id: 4, tenant_name: 'Example Clinic', role: 'nurse' },
    ];
    respond(() =>
      Promise.resolve({ ok: true, status: 200, json: async () => ({ data: { memberships: severalRoles } }) })
    );
    renderReturn();

    expect(await screen.findAllByRole('button', { name: /Example Bakery/ })).toHaveLength(1);
    expect(screen.getAllByRole('button', { name: /Example Clinic/ })).toHaveLength(1);
    expect(screen.getByText('admin, baker')).toBeInTheDocument();
    expect(screen.getByText('doctor, nurse')).toBeInTheDocument();
  });

  test('choosing a workspace completes the sign-in for that workspace', async () => {
    respond(() =>
      Promise.resolve({ ok: true, status: 200, json: async () => ({ data: { memberships } }) })
    );
    renderReturn();

    fireEvent.click(await screen.findByRole('button', { name: /Example Clinic/ }));

    await waitFor(() => {
      const post = (global.fetch as jest.Mock).mock.calls.find(
        ([url, init]) => url === '/api/v1/auth/select-tenant' && init?.method === 'POST'
      );
      expect(post?.[1]?.body).toBe(JSON.stringify({ tenant_id: 4 }));
    });
  });

  // #3480: the server's sentence is English, so the page words the reason itself.
  test.each([
    [401, { reason: 'access_paused' }, /Your access is paused/, true],
    [403, { code: 'workspace_closing' }, /This workspace is closing/, true],
    [429, { code: 'rate_limited', retry_after: 60 }, /Too many tries/, true],
    [500, {}, /couldn’t open that workspace/, true],
    [401, { reason: 'sign_in_expired' }, /That took too long/, false],
  ])('says why a workspace did not open (%i %o)', async (status, details, words, stays) => {
    (global.fetch as jest.Mock).mockImplementation((url: string, init?: RequestInit) =>
      Promise.resolve(
        url !== '/api/v1/auth/select-tenant'
          ? { ok: false, status: 401, json: async () => ({}) }
          : init?.method === 'POST'
            ? { ok: false, status, json: async () => ({ error: 'English only', details }) }
            : { ok: true, status: 200, json: async () => ({ data: { memberships } }) }
      )
    );
    renderReturn();
    fireEvent.click(await screen.findByRole('button', { name: /Example Clinic/ }));

    // Once, with no status number and no toast beside it.
    expect(await screen.findAllByText(words)).toHaveLength(1);
    expect(screen.queryByText(new RegExp(String(status)))).toBeNull();
    expect(screen.queryByText(/English only/)).toBeNull();
    // A sign-in that ran out starts again; anything else leaves the list to choose from.
    expect(screen.queryAllByRole('button', { name: /Example Clinic/ })).toHaveLength(stays ? 1 : 0);
    expect(screen.queryAllByPlaceholderText('Enter your email')).toHaveLength(stays ? 0 : 1);
  });

  // WHIT-2136: the answer is a 202 with no session; it used to lead back to an empty sign-in page.
  test('a workspace that requires a code app opens its set-up', async () => {
    (global.fetch as jest.Mock).mockImplementation((url: string, init?: RequestInit) => {
      if (url === '/api/v1/auth/select-tenant') {
        return Promise.resolve(
          init?.method === 'POST'
            ? { ok: true, status: 202, json: async () => ({ requires_2fa_enrollment: true, enrollment_token: 'pick.jwt' }) }
            : { ok: true, status: 200, json: async () => ({ data: { memberships } }) }
        );
      }
      if (url === '/api/v1/auth/2fa/setup') {
        return Promise.resolve({ ok: true, status: 200, json: async () => ({ secret: 'JBSWY3DPEHPK3PXP', qrCodeUrl: '' }) });
      }
      return Promise.resolve({ ok: false, status: 401, json: async () => ({}) });
    });
    renderReturn();
    fireEvent.click(await screen.findByRole('button', { name: /Example Clinic/ }));

    expect(await screen.findByText(/You need a code app on your phone/)).toBeInTheDocument();
    const setup = (global.fetch as jest.Mock).mock.calls.find(([url]) => url === '/api/v1/auth/2fa/setup');
    expect(setup?.[1]?.headers?.Authorization).toBe('Bearer pick.jwt');
    expect(mockRouter.push).not.toHaveBeenCalled();
  });

  test('coming back from a provider without the code app opens its set-up, and promises no code afterwards', async () => {
    (global.fetch as jest.Mock).mockImplementation((url: string) => {
      if (url === '/api/v1/auth/2fa/setup') {
        return Promise.resolve({ ok: true, status: 200, json: async () => ({ secret: 'JBSWY3DPEHPK3PXP', qrCodeUrl: '' }) });
      }
      if (url === '/api/v1/auth/2fa/confirm') {
        return Promise.resolve({ ok: true, status: 200, json: async () => ({ backup_codes: ['AAAA'] }) });
      }
      return Promise.resolve({ ok: false, status: 401, json: async () => ({}) });
    });
    window.history.pushState({}, '', '/login?sso=enroll');
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );

    expect(await screen.findByText(/You need a code app on your phone/)).toBeInTheDocument();
    expect(window.location.search).toBe('');
    // The token is in a cookie: the page has none to send, and says it is not another site.
    const setup = (global.fetch as jest.Mock).mock.calls.find(([url]) => url === '/api/v1/auth/2fa/setup');
    expect(setup?.[1]?.headers?.Authorization).toBeUndefined();
    expect(setup?.[1]?.headers?.['X-Requested-With']).toBe('XMLHttpRequest');

    fireEvent.click(await screen.findByRole('button', { name: 'Next' }));
    fireEvent.change(screen.getByLabelText(/Enter the 6-digit code/), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    const said = await screen.findByTestId('login-just-enrolled');
    expect(said).toHaveTextContent('sign in once more, the same way');
    expect(said).not.toHaveTextContent('code your app shows');
  });

  test.each([
    ['an expired selection', () => Promise.resolve({ ok: false, status: 401 })],
    ['a network failure', () => Promise.reject(new Error('offline'))],
    [
      'a selection with no workspaces',
      () =>
        Promise.resolve({ ok: true, status: 200, json: async () => ({ data: { memberships: [] } }) }),
    ],
  ])('falls back to the sign-in form and message on %s', async (_name, pending) => {
    respond(pending);
    renderReturn();

    expect(await screen.findByText(/sign in to choose one/)).toBeInTheDocument();
    expect(document.querySelector('input[type="password"]')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Example Bakery/ })).not.toBeInTheDocument();
  });
});

describe('LoginPage - two-step sign-in with several workspaces', () => {
  const memberships = [
    { tenant_id: 1, tenant_name: 'Example Bakery', role: 'admin' },
    { tenant_id: 4, tenant_name: 'Example Clinic', role: 'admin' },
  ];

  beforeEach(() => {
    jest.clearAllMocks();
    (useRouter as jest.Mock).mockReturnValue(mockRouter);
    // Answer by URL: the auth provider's own calls make queued mocks order-dependent.
    (global.fetch as jest.Mock).mockImplementation((url: string, init?: RequestInit) => {
      if (url === '/api/v1/login') {
        return Promise.resolve({ ok: false, status: 202, json: async () => ({ requires_2fa: true }) });
      }
      if (url === '/api/v1/login/2fa') {
        return Promise.resolve({
          ok: true,
          status: 200,
          json: async () => ({ requires_tenant_selection: true, memberships }),
        });
      }
      if (url === '/api/v1/auth/select-tenant' && init?.method === 'POST') {
        return Promise.resolve({ ok: true, status: 200, json: async () => ({}) });
      }
      return Promise.resolve({ ok: false, status: 401, json: async () => ({}) });
    });
  });

  test.each([
    ['ran out', { reason: 'sign_in_expired' }, /That took too long/, true],
    ['is paused', { reason: 'access_paused' }, /Your access is paused/, false],
    ['had a wrong code', undefined, /Invalid authenticator code/, false],
  ])('a sign-in that %s is not told the wrong thing', async (_what, details, words, startsAgain) => {
    (global.fetch as jest.Mock).mockImplementation((url: string) =>
      Promise.resolve(
        url === '/api/v1/login'
          ? { ok: false, status: 202, json: async () => ({ requires_2fa: true }) }
          : { ok: false, status: 401, json: async () => (url === '/api/v1/login/2fa' ? { error: 'English only', details } : {}) }
      )
    );
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
          <ToastContainer />
        </ToastProvider>
      </AuthProvider>
    );
    fireEvent.change(await screen.findByPlaceholderText('Enter your email'), { target: { value: 'amro@example.com' } });
    fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'password123' } });
    fireEvent.click(screen.getByRole('button', { name: /sign in/i }));
    await screen.findByText(/Open your code app/);
    fireEvent.change(codeBoxes()[0], { target: { value: '000000' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    expect((await screen.findAllByText(words)).length).toBeGreaterThan(0);
    expect(screen.queryByText(/401/)).toBeNull();
    expect(screen.queryAllByPlaceholderText('Enter your email')).toHaveLength(startsAgain ? 1 : 0);
  });

  test('a correct code shows the workspace picker instead of leaving without a session', async () => {
    render(
      <AuthProvider>
        <ToastProvider>
          <LoginPage />
        </ToastProvider>
      </AuthProvider>
    );

    fireEvent.change(await screen.findByPlaceholderText('Enter your email'), {
      target: { value: 'amro@example.com' },
    });
    fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'password123' } });
    fireEvent.click(screen.getByRole('button', { name: /sign in/i }));

    await screen.findByText(/Open your code app/);
    fireEvent.change(codeBoxes()[0], { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    fireEvent.click(await screen.findByRole('button', { name: /Example Clinic/ }));
    expect(mockRouter.push).not.toHaveBeenCalledWith('/login');

    await waitFor(() => {
      const post = (global.fetch as jest.Mock).mock.calls.find(
        ([url, init]) => url === '/api/v1/auth/select-tenant' && init?.method === 'POST'
      );
      expect(post?.[1]?.body).toBe(JSON.stringify({ tenant_id: 4 }));
    });
  });
});
