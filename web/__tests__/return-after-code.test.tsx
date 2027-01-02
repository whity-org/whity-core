/**
 * WHIT-2347: an emailed code, typed on the real sign-in page, leads back to the
 * page that was asked for, for somebody with an account and for somebody new.
 * Only the server is stood in for.
 */
import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useRouter } from 'next/navigation';
import LoginPage from '@/app/login/page';
import { AuthProvider } from '@/lib/auth-context';
import { rememberSignedOut } from '@/lib/return-path';
import { ToastProvider } from '@/lib/toast-context';

jest.mock('next/navigation', () => ({ useRouter: jest.fn(), usePathname: () => '/login' }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => false, loading: false }) }));
jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), LanguageSwitcher: () => null }));
jest.mock('@/components/auth/sign-in-brand-panel', () => ({ SignInBrandPanel: () => null }));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));

type Answer = { status: number; body?: unknown };
/** What the server says next; the last answer of a list stays. */
let mockAnswers: Record<string, Answer[]> = {};
const mockSent: Array<{ path: string; body: unknown }> = [];

jest.mock('@/lib/api/client', () => {
  const call = async (method: string, path: string, options?: { body?: unknown }) => {
    if (path.includes('/auth/email-code')) mockSent.push({ path, body: options?.body });
    const list = mockAnswers[`${method} ${path}`] ?? [{ status: 401 }];
    const { status, body } = list.length > 1 ? list.shift()! : list[0];
    if (path.endsWith('/login/2fa') || path.endsWith('/verify')) {
      if (status === 200) mockAnswers['GET /api/v1/me'] = [mockMe];
    }
    const ok = status < 400;
    return { data: ok ? body : undefined, error: ok ? undefined : body, response: { ok, status } };
  };
  return {
    SESSION_EXPIRED_EVENT: 'whity:session-expired',
    api: {
      GET: (path: string, options?: { body?: unknown }) => call('GET', path, options),
      POST: (path: string, options?: { body?: unknown }) => call('POST', path, options),
    },
  };
});

const push = jest.fn();
const ASKED = '/money/invoices/12?tab=lines#notes';
const mockMe: Answer = {
  status: 200,
  body: { user: { id: 3, email: 'sara@example.com', role: 'member', tenant_id: 4 }, memberships: [] },
};
const VERIFY = 'POST /api/v1/auth/email-code/verify';

const openSignIn = (next: string, services: unknown[] = [{ provider_key: 'orbit', display_name: 'Orbit' }]) => {
  mockAnswers['GET /api/v1/auth/sso/providers'] = [{
    status: 200,
    body: { data: services, password_sign_in: true, email_code: true, sign_up: { workspace: false, email_code: true } },
  }];
  window.history.pushState({}, '', `/login?next=${encodeURIComponent(next)}`);
  render(
    <AuthProvider>
      <ToastProvider>
        <LoginPage />
      </ToastProvider>
    </AuthProvider>,
  );
};
const askForCode = async () => {
  fireEvent.change(await screen.findByLabelText('Your email address'), { target: { value: 'sara@example.com' } });
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  await screen.findByTestId('email-code-verify');
};
const typeCode = async () => {
  const group = await screen.findByRole('group', { name: 'Code from the email' });
  fireEvent.paste(group.querySelector('input')!, { clipboardData: { getData: () => '123456' } });
};
const landsOn = async (address: string) => {
  await waitFor(() => expect(push).toHaveBeenCalled());
  await act(async () => undefined);
  expect([...new Set(push.mock.calls.map(([to]) => to))]).toEqual([address]);
};

beforeEach(() => {
  push.mockClear();
  mockSent.length = 0;
  (useRouter as jest.Mock).mockReturnValue({ push, replace: jest.fn() });
  rememberSignedOut(false);
  window.sessionStorage.clear();
  mockAnswers = {
    'GET /api/v1/me': [{ status: 401 }],
    'POST /api/v1/auth/email-code': [{ status: 202, body: { data: { challenge: 'c1', expires_in: 600, message: '' } } }],
    [VERIFY]: [{ status: 200, body: { user: { id: 3 } } }],
  };
});

describe('an emailed code leads back to the page that was asked for', () => {
  it('for somebody with an account', async () => {
    openSignIn(ASKED);
    await askForCode();
    await typeCode();
    await landsOn(ASKED);
    // The page is kept in this browser, and the code stays out of the address.
    expect(JSON.stringify(mockSent)).not.toContain('invoices');
    expect(window.location.href).not.toMatch(/123456|c1/);
  });

  it('for somebody new, who gives their name first', async () => {
    mockAnswers[VERIFY] = [
      { status: 422, body: { error: 'Enter your name', details: { name: 'required' } } },
      { status: 200, body: { user: { id: 3 } } },
    ];
    openSignIn(ASKED);
    await askForCode();
    await typeCode();
    fireEvent.change(await screen.findByLabelText('Your full name'), { target: { value: 'Awss Haddad' } });
    expect(push).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    await landsOn(ASKED);
  });

  it('after the two-step code, which still follows', async () => {
    mockAnswers[VERIFY] = [{ status: 202, body: { requires_2fa: true } }];
    mockAnswers['POST /api/v1/login/2fa'] = [{ status: 200, body: {} }];
    openSignIn(ASKED);
    await askForCode();
    await typeCode();
    const boxes = await screen.findAllByRole('textbox', { name: /Code from the app on your phone/i });
    expect(push).not.toHaveBeenCalled();
    fireEvent.change(boxes[0], { target: { value: '654321' } });
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    await landsOn(ASKED);
  });

  it.each(['https://evil.example/', '//evil.example', '/tasks?token=abc'])('but never to %s', async (bad) => {
    openSignIn(bad);
    await askForCode();
    await typeCode();
    await landsOn('/dashboard');
  });
});

describe('an account that only a sign-in service looks after gets no code', () => {
  it('so everybody is told to sign in the way they did before', async () => {
    openSignIn(ASKED);
    await askForCode();
    expect(screen.getByTestId('email-code-other-way')).toHaveTextContent('Sign in the way you did before.');
    expect(screen.getByTestId('sso-start-orbit')).toBeInTheDocument();
  });

  it('and nobody is where there is no service', async () => {
    openSignIn(ASKED, []);
    await askForCode();
    expect(screen.queryByTestId('email-code-other-way')).toBeNull();
  });
});
