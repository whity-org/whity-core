import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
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
let signUp: { workspace: boolean; joinSlug: string | null; domains?: string[]; emailCode?: boolean } | undefined;
let emailCode = false;
let passwordSignIn = true;
jest.mock('@/components/sso-login-buttons', () => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { useEffect } = require('react');
  return {
    SsoLoginButtons: ({ onLoaded, form }: { onLoaded?: (info: { providers: unknown[]; passwordSignIn: boolean; signUp: unknown; emailCode: boolean; botCheck: null }) => void; form?: string }) => {
      useEffect(() => {
        onLoaded?.({ providers: [], passwordSignIn, signUp, emailCode, botCheck: null });
      }, [onLoaded]);
      return <span data-testid="sso-buttons" data-form={form ?? ''}>Continue with Whity ID</span>;
    },
  };
});

jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  LanguageSwitcher: () => null,
}));

jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));

jest.mock('@/components/auth/sign-in-brand-panel', () => ({
  SignInBrandPanel: () => null,
}));

let refusedWith = 401;
let codeSent = true;
jest.mock('@/lib/api/client', () => {
  const failed = async () => ({ data: undefined, error: undefined, response: { ok: false, status: refusedWith } });
  const POST = async (path: string) =>
    path === '/api/v1/auth/email-code' && codeSent ? { data: { data: { challenge: 'c1' } }, error: undefined, response: { ok: true, status: 200 } } : failed();
  return { api: { GET: failed, POST } };
});

/** Past the email: the way to a password stands under the code. */
async function toPassword(address = 'sam@example.com', label = 'Your email address') {
  fireEvent.change(await screen.findByLabelText(label), { target: { value: address } });
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Use my password instead' }));
}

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

  // WHIT-1617, WHIT-1620: an emailed code, before the password or in place of it.
  // WHIT-2156: the page asks for the email and nothing else.
  test('asks only for the email, and has the password under the code', async () => {
    signUp = { workspace: false, joinSlug: 'example-bakery' };
    emailCode = true;
    renderLogin();

    const email = await screen.findByLabelText('Your email address');
    expect(email).toHaveFocus();
    expect(screen.queryByPlaceholderText('Enter your password')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Create your account' })).toHaveAttribute('href', '/join/example-bakery');
    expect(screen.getByRole('heading', { name: /^Sign in with / })).toBeInTheDocument();
    expect(screen.getByText('Use your email. No password needed.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Use my password instead' })).not.toBeInTheDocument();

    fireEvent.change(email, { target: { value: 'sam@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(await screen.findByRole('heading', { name: 'Check your email' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Use my password instead' }));
    expect(screen.getByPlaceholderText('Enter your password')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('Enter your email')).toHaveValue('sam@example.com');
    fireEvent.click(screen.getByRole('button', { name: 'Email me a code instead' }));
    expect(screen.getByLabelText('Your email address')).toHaveValue('sam@example.com');
    expect(screen.getByRole('heading', { name: /^Sign in with / })).toBeInTheDocument();
    emailCode = false;
  });

  test('has the password at once when no code could be sent', async () => {
    signUp = { workspace: false, joinSlug: null };
    emailCode = true;
    codeSent = false;
    refusedWith = 503;
    renderLogin();
    fireEvent.change(await screen.findByLabelText('Your email address'), { target: { value: 'sam@example.com' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Use my password instead' }));
    expect(screen.getByPlaceholderText('Enter your email')).toHaveValue('sam@example.com');
    emailCode = false;
    codeSent = true;
    refusedWith = 401;
  });

  // WHIT-1686: also from a form's "Sign in another way": somebody who joined
  // with a code has no password to type.
  test('from a form, the code is first too, and the password never flashes', async () => {
    signUp = { workspace: false, joinSlug: null };
    emailCode = true;
    window.history.replaceState(null, '', `/login?form=${'ab12'.repeat(16)}&next=/forms/5`);
    renderLogin();

    expect(await screen.findByLabelText('Your email address')).toBeInTheDocument();
    expect(screen.queryByPlaceholderText('Enter your password')).not.toBeInTheDocument();
    window.history.replaceState(null, '', '/login');
    emailCode = false;
  });

  describe('from a form that takes a code, when the sign-in is refused (WHIT-1775)', () => {
    const offer = 'Get a code by email instead';
    const slug = 'ab12'.repeat(16);

    beforeEach(() => {
      emailCode = true;
      signUp = { workspace: false, joinSlug: null };
      window.history.replaceState(null, '', `/login?form=${slug}&next=/forms/5&join=example-bakery`);
    });
    afterEach(() => {
      emailCode = false;
      refusedWith = 401;
      window.history.replaceState(null, '', '/login');
    });

    const refuse = async (address: string) => {
      fireEvent.change(screen.getByPlaceholderText('Enter your email'), { target: { value: address } });
      fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'something' } });
      fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
      return screen.findByTestId('login-error');
    };

    test.each([401, 403, 429, 500])('a %i offers the code, once, and brings the address along', async (status) => {
      refusedWith = status;
      renderLogin();
      await toPassword();

      const error = await refuse('sam@example.com');
      expect(error).toHaveTextContent(offer);
      expect(error).not.toHaveTextContent('New here?');
      expect(screen.getAllByRole('button', { name: offer })).toHaveLength(1);

      fireEvent.click(screen.getByRole('button', { name: offer }));
      expect(await screen.findByLabelText('Your email address')).toHaveValue('sam@example.com');
    });

    test('after three it is the main button, and stays so while typing', async () => {
      renderLogin();
      await toPassword();

      await refuse('one@example.com');
      await refuse('two@example.com');
      expect(screen.getByRole('button', { name: 'Sign in' })).toHaveAttribute('data-variant', 'default');
      await refuse('three@example.com');
      await waitFor(() => expect(screen.getByRole('button', { name: offer })).toHaveAttribute('data-variant', 'default'));
      expect(screen.getByRole('button', { name: 'Sign in' })).toHaveAttribute('data-variant', 'outline');

      fireEvent.change(screen.getByPlaceholderText('Enter your email'), { target: { value: 'four@example.com' } });
      expect(screen.getAllByRole('button', { name: offer })).toHaveLength(1);
    });

    test('not when the form takes no code', async () => {
      emailCode = false;
      renderLogin();
      await screen.findByPlaceholderText('Enter your password');
      expect(await refuse('sam@example.com')).not.toHaveTextContent(offer);
    });
  });

  test('names the domains the site takes sign-ups from, and catches a near miss', async () => {
    signUp = { workspace: false, joinSlug: 'learnco', domains: ['learnco.example.edu'] };
    emailCode = true;
    renderLogin();

    const email = await screen.findByLabelText('Whity email');
    expect(screen.getByText('Use your @learnco.example.edu email. No password needed.')).toBeInTheDocument();
    expect(email).toHaveAttribute('placeholder', 'name@learnco.example.edu');
    fireEvent.change(email, { target: { value: 'sam@learnco.example.com' } });
    expect(screen.getByTestId('email-code-suggestion')).toHaveTextContent('Did you mean sam@learnco.example.edu?');
    fireEvent.click(screen.getByRole('button', { name: 'Use this address' }));
    expect(email).toHaveValue('sam@learnco.example.edu');
    expect(screen.queryByTestId('email-code-suggestion')).not.toBeInTheDocument();
    emailCode = false;
  });

  test('a refused password offers the way in for somebody new, in the same words for every address', async () => {
    signUp = { workspace: false, joinSlug: 'learnco' };
    renderLogin();

    fireEvent.change(await screen.findByPlaceholderText('Enter your email'), { target: { value: 'new@example.edu' } });
    fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'guess' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    const alert = await screen.findByTestId('login-error');
    expect(alert).toHaveTextContent('That email and password don’t match an account here.');
    expect(screen.getByTestId('login-no-match-sign-up')).toHaveAttribute('href', '/join/learnco');
    expect(alert).not.toHaveTextContent('Invalid credentials');
  });

  // WHIT-1687: where the code creates the account, "New here?" leads to it.
  test('where an emailed code creates the account, newcomers are sent to the code, not a password sign-up', async () => {
    signUp = { workspace: false, joinSlug: 'learnco', emailCode: true };
    emailCode = true;
    renderLogin();

    await screen.findByLabelText('Your email address');
    expect(screen.queryByRole('link', { name: 'Create your account' })).not.toBeInTheDocument();

    await toPassword('new@example.edu');
    fireEvent.change(screen.getByPlaceholderText('Enter your email'), { target: { value: 'new@example.edu' } });
    fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'guess' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
    fireEvent.click(await screen.findByTestId('login-no-match-sign-up'));
    expect(screen.getByLabelText('Your email address')).toHaveValue('new@example.edu');
    emailCode = false;
  });

  test('with passwords off, the code is the way in', async () => {
    signUp = { workspace: false, joinSlug: null };
    emailCode = true;
    passwordSignIn = false;
    renderLogin();

    expect(await screen.findByLabelText('Your email address')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Use my password instead' })).not.toBeInTheDocument();
    emailCode = false;
    passwordSignIn = true;
  });
});
