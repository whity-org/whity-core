import React from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useRouter } from 'next/navigation';
import LoginPage from '@/app/login/page';
import RegisterPage from '@/app/register/page';
import { SignInServicesCard } from '@/components/admin/sign-in-services-card';
import { SsoLoginButtons } from '@/components/sso-login-buttons';
import { AuthProvider } from '@/lib/auth-context';
import { ToastProvider } from '@/lib/toast-context';

/** WHIT-2344: several sign-in services beside each other. */

jest.mock('next/navigation', () => ({
  useRouter: jest.fn(),
  useSearchParams: () => new URLSearchParams(),
}));
let language = 'en';
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  LanguageSwitcher: () => null,
  useLanguageCode: () => language,
}));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/components/auth/sign-in-brand-panel', () => ({ SignInBrandPanel: () => null }));

const get = jest.fn();
const patch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...args: unknown[]) => get(...args),
    PATCH: (...args: unknown[]) => patch(...args),
    POST: async () => ({ data: undefined, error: undefined, response: { ok: false, status: 401 } }),
  },
}));

const ORBIT = { provider_key: 'whity_id', display_name: 'Orbit', display_names: { en: 'Orbit', ar: 'مدار' }, icon_url: null, creates_workspace: false };
const GOOGLE = { provider_key: 'google', display_name: 'Google', display_names: {}, icon_url: null, creates_workspace: false };
let page: Record<string, unknown>;
let global_: Record<string, string>;

beforeEach(() => {
  language = 'en';
  page = { data: [ORBIT, GOOGLE], password_sign_in: false, sign_in_note: null, sign_in_link: null };
  global_ = {
    'auth.sign_in_order': '',
    'auth.sign_in_note_en': '',
    'auth.sign_in_note_ar': '',
    'auth.sign_in_link_url': '',
    'auth.sign_in_link_en': '',
    'auth.sign_in_link_ar': '',
  };
  (useRouter as jest.Mock).mockReturnValue({ push: jest.fn() });
  patch.mockReset();
  get.mockReset();
  get.mockImplementation(async (path: string) =>
    path === '/api/v1/auth/sso/providers'
      ? { data: page, response: { ok: true, status: 200 } }
      : path === '/api/v1/settings/global'
        ? { data: { data: { global: { ...global_ }, registry: [] } }, response: { ok: true, status: 200 } }
        : { data: undefined, error: undefined, response: { ok: false, status: 401 } }
  );
});

/** Each button's words and look, in the order on the page. */
async function buttons(): Promise<[string | null, string | null][]> {
  return (await screen.findAllByRole('link', { name: /^(Continue with|المتابعة عبر)/ })).map((a) => [
    a.textContent,
    a.getAttribute('data-variant'),
  ]);
}

describe('the buttons', () => {
  test('keep the server’s order, and the first is filled where nothing else is the way in', async () => {
    render(<SsoLoginButtons />);
    expect(await buttons()).toEqual([
      ['Continue with Orbit', 'default'],
      ['Continue with Google', 'outline'],
    ]);
  });

  test.each([
    ['the password form', { password_sign_in: true }],
    ['the emailed-code form', { email_code: true }],
  ])('are all outline beside %s', async (_form, with_) => {
    page = { ...page, ...with_ };
    render(<SsoLoginButtons codeForm />);
    expect((await buttons()).map(([, look]) => look)).toEqual(['outline', 'outline']);
  });

  test('one service alone looks as it always did', async () => {
    page = { ...page, data: [ORBIT] };
    render(<SsoLoginButtons />);
    expect(await buttons()).toEqual([['Continue with Orbit', 'outline']]);
    expect(screen.queryByTestId('sign-in-note')).not.toBeInTheDocument();
  });

  test('the line is the reader’s own, and is text, never HTML', async () => {
    page = {
      ...page,
      sign_in_note: { en: '<b>Used Orbit?</b>', ar: 'استخدمت مدار من قبل؟' },
      sign_in_link: { url: 'https://help.example.test', text: { en: 'Get help' } },
    };
    const { unmount } = render(<SsoLoginButtons />);
    expect(await screen.findByTestId('sign-in-note')).toHaveTextContent('<b>Used Orbit?</b> Get help');
    unmount();

    language = 'ar';
    render(<SsoLoginButtons />);
    // No Arabic words for the link: everyone sees the ones there are.
    expect(await screen.findByTestId('sign-in-note')).toHaveTextContent('استخدمت مدار من قبل؟ Get help');
  });
});

describe('a sign-in at a service that didn’t work', () => {
  const open = async () => {
    await act(async () => {
      render(
        <AuthProvider>
          <ToastProvider>
            <LoginPage />
          </ToastProvider>
        </AuthProvider>
      );
    });
  };
  afterEach(() => {
    jest.useRealTimers();
    window.history.replaceState(null, '', '/');
  });

  test('stays by the buttons, is announced, and is not there after a reload', async () => {
    jest.useFakeTimers();
    window.history.replaceState(null, '', '/login?sso_error=denied&next=%2Fforms%2F5');
    await open();

    expect(screen.getByRole('alert')).toHaveTextContent('Sign-in was cancelled.');
    expect(window.location.search).toBe('?next=%2Fforms%2F5');
    await act(async () => {
      jest.advanceTimersByTime(60_000);
    });
    const problem = screen.getByTestId('login-sso-problem');
    expect(problem).toBeInTheDocument();
    expect(problem.nextElementSibling).toBe(screen.getByTestId('sso-login-buttons'));
  });

  test('a page opened without one says nothing', async () => {
    window.history.replaceState(null, '', '/login');
    await open();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  test('goes once the person types', async () => {
    page = { ...page, password_sign_in: true };
    window.history.replaceState(null, '', '/login?sso_error=expired');
    await open();
    expect(screen.getByTestId('login-sso-problem')).toBeInTheDocument();
    fireEvent.change(screen.getByPlaceholderText('Enter your email'), { target: { value: 's' } });
    expect(screen.queryByTestId('login-sso-problem')).not.toBeInTheDocument();
  });

  test('with two services that make a workspace, the note speaks of each button', async () => {
    page = { ...page, data: [ORBIT, GOOGLE].map((p) => ({ ...p, creates_workspace: true })) };
    await open();
    expect(screen.getByTestId('provider-only-note')).toHaveTextContent('Each of these buttons creates your account and your workspace.');
  });

  test('with one service that makes none, no note', async () => {
    page = { ...page, data: [ORBIT, { ...GOOGLE, creates_workspace: true }] };
    await open();
    expect(screen.queryByTestId('provider-only-note')).not.toBeInTheDocument();
  });
});

test.each([true, false])('the sign-up page promises a workspace only where one is made: %s', async (makes) => {
  page = { ...page, data: [{ ...ORBIT, creates_workspace: makes }, { ...GOOGLE, creates_workspace: makes }] };
  await act(async () => {
    render(
      <AuthProvider>
        <ToastProvider>
          <RegisterPage />
        </ToastProvider>
      </AuthProvider>
    );
  });
  expect((await buttons()).map(([, look]) => look)).toEqual(['default', 'outline']);
  expect(screen.queryAllByTestId('register-provider-only-note')).toHaveLength(makes ? 1 : 0);
});

describe('the operator’s settings', () => {
  const addToast = jest.fn();
  const providers = [
    { ...GOOGLE, enabled: true },
    { ...ORBIT, enabled: true },
    { ...GOOGLE, provider_key: 'microsoft', display_name: 'Northwind', enabled: false },
  ];
  const order = () => within(screen.getByRole('list')).getAllByRole('listitem').map((li) => li.getAttribute('data-testid'));

  test('moves with the keyboard, keeps the focus on the service, and saves only what changed', async () => {
    patch.mockImplementation(async (_path: string, { body }: { body: { settings: Record<string, string> } }) => {
      Object.assign(global_, body.settings);
      return { data: {}, response: { ok: true, status: 200 } };
    });
    render(<SignInServicesCard providers={providers} addToast={addToast} />);

    const save = await screen.findByRole('button', { name: 'Save' });
    expect(save).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Move up: Google' })).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Move up: Orbit' }));
    expect(order()).toEqual(['sign-in-order-whity_id', 'sign-in-order-google', 'sign-in-order-microsoft']);
    expect(screen.getByRole('status')).toHaveTextContent('Orbit is now 1 of 3.');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move down: Orbit' })).toHaveFocus());

    fireEvent.change(screen.getByLabelText('Line under the buttons, in English'), { target: { value: ' Used Orbit before? ' } });
    fireEvent.click(save);
    await waitFor(() =>
      expect(patch).toHaveBeenCalledWith('/api/v1/settings/global', {
        body: { settings: { 'auth.sign_in_order': 'whity_id,google,microsoft', 'auth.sign_in_note_en': 'Used Orbit before?' } },
      })
    );
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled());
    expect(order()[0]).toBe('sign-in-order-whity_id');
  });

  test('a refused address is said on the card, and nothing typed is lost', async () => {
    patch.mockResolvedValue({
      error: { error: 'Invalid settings', details: { 'auth.sign_in_link_url': 'auth.sign_in_link_url must be a path on this site that starts with /, or an https:// address.' } },
      response: { ok: false, status: 422 },
    });
    render(<SignInServicesCard providers={providers} addToast={addToast} />);
    const address = await screen.findByLabelText('Link beside the line');
    fireEvent.change(address, { target: { value: 'javascript:alert(1)' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByTestId('sign-in-services-problem')).toBeInTheDocument();
    expect(address).toHaveValue('javascript:alert(1)');
  });

  test('one service has no order to set', async () => {
    render(<SignInServicesCard providers={providers.slice(0, 1)} addToast={addToast} />);
    expect(await screen.findByLabelText('Line under the buttons, in Arabic')).toHaveAttribute('dir', 'rtl');
    expect(screen.queryByRole('button', { name: /Move up/ })).not.toBeInTheDocument();
  });
});
