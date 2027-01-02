/**
 * WHIT-2342: after signing in, a person is on the page they asked for. Each way
 * of signing in is driven through the real sign-in page and session provider;
 * only the server and the providers' buttons list are stood in for.
 */
import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useRouter } from 'next/navigation';
import LoginPage from '@/app/login/page';
import { AuthGate } from '@/components/auth-gate';
import { AuthProvider, useAuth } from '@/lib/auth-context';
import { rememberSignedOut } from '@/lib/return-path';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('next/navigation', () => ({ useRouter: jest.fn(), usePathname: () => '/money/invoices/12' }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false, loading: false }) }));
jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), LanguageSwitcher: () => null }));
jest.mock('@/components/auth/sign-in-brand-panel', () => ({ SignInBrandPanel: () => null }));
jest.mock('@/components/auth/email-code-sign-in', () => ({
  EmailCodeSignIn: ({ onDone }: { onDone: (result: unknown) => void }) => (
    <button type="button" onClick={() => onDone(mockCodeResult)}>Enter the emailed code</button>
  ),
}));

let mockCodeResult: unknown = {};
type Answer = { status: number; body?: unknown };
let answers: Record<string, Answer | (() => Answer)> = {};

jest.mock('@/lib/api/client', () => {
  const call = async (method: string, path: string) => {
    const found = answers[`${method} ${path}`];
    const { status, body } = (typeof found === 'function' ? found() : found) ?? { status: 401 };
    const ok = status < 400;
    return { data: ok ? body : undefined, error: ok ? undefined : body, response: { ok, status } };
  };
  return {
    SESSION_EXPIRED_EVENT: 'whity:session-expired',
    api: { GET: (path: string) => call('GET', path), POST: (path: string) => call('POST', path) },
  };
});

const push = jest.fn();
const ASKED = '/money/invoices/12?tab=lines#notes';
const LOGIN = `/login?next=${encodeURIComponent(ASKED)}`;
const ME: Answer = {
  status: 200,
  body: { user: { id: 3, email: 'sara@example.com', role: 'member', tenant_id: 4 }, memberships: [] },
};
const WORKSPACES = [
  { tenant_id: 4, tenant_name: 'Example Bakery', role: 'member' },
  { tenant_id: 9, tenant_name: 'Sunrise', role: 'member' },
];
const providers = (emailCode = false): Answer => ({
  status: 200,
  body: { data: [{ provider_key: 'orbit', display_name: 'Orbit' }], password_sign_in: true, email_code: emailCode, sign_up: { workspace: false } },
});
/** From now on the server has a session. */
const signedIn = (answer: Answer) => () => {
  answers['GET /api/v1/me'] = ME;
  return answer;
};

const at = (address: string) => window.history.pushState({}, '', address);
const openSignIn = (address = LOGIN) => {
  at(address);
  render(
    <AuthProvider>
      <ToastProvider>
        <LoginPage />
      </ToastProvider>
    </AuthProvider>,
  );
};
const signInWithPassword = async () => {
  fireEvent.change(await screen.findByPlaceholderText('Enter your email'), { target: { value: 'sara@example.com' } });
  fireEvent.change(screen.getByPlaceholderText('Enter your password'), { target: { value: 'test-words' } });
  fireEvent.click(screen.getByRole('button', { name: /^sign in$/i }));
};
const enterCode = async () => {
  const boxes = await screen.findAllByRole('textbox', { name: /Code from the app on your phone/i });
  fireEvent.change(boxes[0], { target: { value: '123456' } });
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
};
const landsOn = async (address: string) => {
  await waitFor(() => expect(push).toHaveBeenCalled());
  await act(async () => undefined);
  expect([...new Set(push.mock.calls.map(([to]) => to))]).toEqual([address]);
};

beforeEach(() => {
  push.mockClear();
  (useRouter as jest.Mock).mockReturnValue({ push, replace: jest.fn() });
  rememberSignedOut(false);
  window.sessionStorage.clear();
  mockCodeResult = { kind: 'signed-in' };
  answers = { 'GET /api/v1/me': { status: 401 }, 'GET /api/v1/auth/sso/providers': providers() };
});

describe('signing in lands on the page that was asked for', () => {
  it('with a password', async () => {
    answers['POST /api/v1/login'] = signedIn({ status: 200, body: {} });
    openSignIn();
    await signInWithPassword();
    await landsOn(ASKED);
  });

  it('with a password and the two-step code', async () => {
    answers['POST /api/v1/login'] = { status: 202, body: { requires_2fa: true } };
    answers['POST /api/v1/login/2fa'] = signedIn({ status: 200, body: {} });
    openSignIn();
    await signInWithPassword();
    await enterCode();
    await landsOn(ASKED);
  });

  it('with the two-step code and then a workspace', async () => {
    answers['POST /api/v1/login'] = { status: 202, body: { requires_2fa: true } };
    answers['POST /api/v1/login/2fa'] = { status: 200, body: { requires_tenant_selection: true, memberships: WORKSPACES } };
    answers['POST /api/v1/auth/select-tenant'] = signedIn({ status: 200, body: {} });
    openSignIn();
    await signInWithPassword();
    await enterCode();
    fireEvent.click(await screen.findByRole('button', { name: /Sunrise/ }));
    await landsOn(ASKED);
  });

  it('after being made to set up two-step first', async () => {
    answers['POST /api/v1/login'] = { status: 202, body: { requires_2fa_enrollment: true, enrollment_token: 'set-up' } };
    answers['POST /api/v1/auth/2fa/setup'] = { status: 200, body: { secret: 'EXAMPLEONLY', qrCodeUrl: '' } };
    answers['POST /api/v1/auth/2fa/confirm'] = { status: 200, body: { backup_codes: ['AAAA'] } };
    // The set-up calls with its own token, past the shared client.
    global.fetch = jest.fn((url: string) => {
      const { status, body } = (answers[`POST ${url}`] as Answer | undefined) ?? { status: 401 };
      return Promise.resolve({ ok: status < 400, status, json: async () => body });
    }) as unknown as typeof fetch;
    openSignIn();
    await signInWithPassword();
    fireEvent.click(await screen.findByRole('button', { name: 'Next' }));
    fireEvent.change(screen.getByLabelText(/Enter the 6-digit code/), { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByTestId('login-just-enrolled');
    expect(push).not.toHaveBeenCalled();

    // The same page, signing in once more: with the code now, or at the provider.
    expect(screen.getByTestId('sso-start-orbit')).toHaveAttribute('href', `/api/v1/auth/sso/orbit/start?next=${encodeURIComponent(ASKED)}`);
    answers['POST /api/v1/login'] = signedIn({ status: 200, body: {} });
    await signInWithPassword();
    await landsOn(ASKED);
  });

  it('with a code sent by email', async () => {
    answers['GET /api/v1/auth/sso/providers'] = providers(true);
    openSignIn();
    answers['GET /api/v1/me'] = ME;
    fireEvent.click(await screen.findByRole('button', { name: 'Enter the emailed code' }));
    await landsOn(ASKED);
  });

  it('with a code sent by email and then a workspace', async () => {
    answers['GET /api/v1/auth/sso/providers'] = providers(true);
    answers['POST /api/v1/auth/select-tenant'] = signedIn({ status: 200, body: {} });
    mockCodeResult = { kind: 'choose', memberships: WORKSPACES };
    openSignIn();
    fireEvent.click(await screen.findByRole('button', { name: 'Enter the emailed code' }));
    fireEvent.click(await screen.findByRole('button', { name: /Sunrise/ }));
    await landsOn(ASKED);
  });

  it('back from a provider, after choosing a workspace', async () => {
    answers['GET /api/v1/auth/select-tenant'] = { status: 200, body: { data: { memberships: WORKSPACES } } };
    answers['POST /api/v1/auth/select-tenant'] = signedIn({ status: 200, body: {} });
    openSignIn(`/login?sso=select&next=${encodeURIComponent(ASKED)}`);
    fireEvent.click(await screen.findByRole('button', { name: /Sunrise/ }));
    await landsOn(ASKED);
  });

  it('hands the page to the provider’s sign-in, also after one that failed', async () => {
    openSignIn(`/login?sso_error=denied&next=${encodeURIComponent(ASKED)}`);
    await waitFor(() =>
      expect(screen.getByTestId('sso-start-orbit')).toHaveAttribute('href', `/api/v1/auth/sso/orbit/start?next=${encodeURIComponent(ASKED)}`),
    );
  });

  it('leaves a form its own way back', async () => {
    const form = 'ab12'.repeat(16);
    openSignIn(`/login?form=${form}&next=%2Fforms%2F7`);
    await waitFor(() => expect(screen.getByTestId('sso-start-orbit')).toHaveAttribute('href', `/api/v1/auth/sso/orbit/start?form=${form}`));
  });

  it.each(['//evil.example', 'https://evil.example', '/\\evil.example', '/api/v1/auth/logout', '/login?next=%2Flogin'])(
    'opens home, saying nothing, when sent %s',
    async (bad) => {
      answers['POST /api/v1/login'] = signedIn({ status: 200, body: {} });
      openSignIn(`/login?next=${encodeURIComponent(bad)}`);
      expect(await screen.findByTestId('sso-start-orbit')).toHaveAttribute('href', '/api/v1/auth/sso/orbit/start');
      await signInWithPassword();
      await landsOn('/dashboard');
    },
  );
});

describe('a page opened without a session', () => {
  function SignOut() {
    const { logout } = useAuth();
    return <button type="button" onClick={() => void logout()}>Sign out</button>;
  }
  const openPage = (address: string) => {
    at(address);
    render(
      <AuthProvider>
        <AuthGate>
          <SignOut />
        </AuthGate>
      </AuthProvider>,
    );
  };

  it('goes to the sign-in page, which knows where they were going', async () => {
    openPage(ASKED);
    await landsOn(LOGIN);
  });

  it.each([
    ['the home page', '/dashboard'],
    ['a page with a secret in its address', '/tasks?token=abc'],
  ])('does not name %s', async (_what, address) => {
    openPage(address);
    await landsOn('/login');
  });

  it('comes back when the session ran out while they were on it', async () => {
    answers['GET /api/v1/me'] = ME;
    openPage(ASKED);
    await screen.findByRole('button', { name: 'Sign out' });
    act(() => void window.dispatchEvent(new Event('whity:session-expired')));
    await landsOn(LOGIN);
  });

  it('is not offered to the next person after signing out', async () => {
    answers['GET /api/v1/me'] = ME;
    answers['POST /api/v1/auth/logout'] = { status: 200, body: {} };
    openPage(ASKED);
    fireEvent.click(await screen.findByRole('button', { name: 'Sign out' }));
    await landsOn('/login');
  });
});
