/**
 * WHIT-1617 — a form that takes emailed codes asks for an email address, then
 * the code, then (once) a name, and nothing else; the sign-in page offers the
 * same beside the password.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en' }),
  LanguageSwitcher: () => null,
}));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Example Bakery', logoWideUrl: null, logoSquareUrl: null }),
}));
jest.mock('@/lib/open-page', () => ({ openPage: jest.fn() }));

import PublicFormPage from '@/app/f/[slug]/page';
import { openPage } from '@/lib/open-page';

const SLUG = 'ab12'.repeat(16);
const FORM = {
  data: {
    slug: SLUG, name: 'Research application', description: null, fields: [], sections: [], accepts_submissions: true,
    opens_at: null, closes_at: null, sign_in_required: true, form_id: 5, allowed_domains: ['uni.example'],
    join_slug: 'tenant-a', email_code: true,
  },
};

type Answer = { status: number; body: unknown };
let verifyAnswers: Answer[] = [];
let requestAnswer: Answer;
let returnedAnswer: Answer;
let earlier: unknown[] = [];
const bodies: Array<{ url: string; body: Record<string, unknown> }> = [];

beforeEach(() => {
  jest.clearAllMocks();
  bodies.length = 0;
  earlier = [];
  returnedAnswer = { status: 200, body: { data: { returned: null } } };
  requestAnswer = { status: 202, body: { data: { challenge: 'c1', expires_in: 600, message: '' } } };
  verifyAnswers = [{ status: 200, body: { user: { id: 1 } } }];
  global.fetch = jest.fn(async (input: unknown, init?: { body?: string }) => {
    const url = String(input);
    let answer: Answer = { status: 200, body: FORM };
    if (url.includes('/auth/email-code')) {
      bodies.push({ url, body: JSON.parse(String(init?.body ?? '{}')) });
      answer = url.includes('/verify') ? verifyAnswers.shift()! : url.includes('/returned') ? returnedAnswer : requestAnswer;
    } else if (url.includes('/me/form-submissions')) answer = { status: 200, body: { data: earlier } };
    return { ok: answer.status < 300, status: answer.status, json: async () => answer.body };
  }) as never;
  window.history.replaceState(null, '', `/f/${SLUG}`);
});

async function renderForm() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <PublicFormPage params={Promise.resolve({ slug: SLUG })} />
      </Suspense>
    );
  });
}

async function askFor(email: string) {
  fireEvent.change(await screen.findByLabelText('Your email address'), { target: { value: email } });
  fireEvent.click(screen.getByRole('button', { name: 'Email me a code' }));
}

async function typeCode(code: string) {
  const group = await screen.findByRole('group', { name: 'Code from the email' });
  fireEvent.paste(group.querySelector('input')!, { clipboardData: { getData: () => code } });
}

test('an email, a code and a name open the form', async () => {
  verifyAnswers = [
    { status: 422, body: { error: 'Enter your name', details: { name: 'required' } } },
    { status: 200, body: { user: { id: 1 } } },
  ];
  await renderForm();
  expect(screen.queryByTestId('form-create-account')).toBeNull();
  expect(screen.getByTestId('form-sign-in-domains')).toHaveTextContent('uni.example');

  await askFor('new@uni.example');
  await typeCode('123456');
  fireEvent.change(await screen.findByLabelText('Your full name'), { target: { value: 'Awss Haddad' } });
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

  await waitFor(() => expect(openPage).toHaveBeenCalledWith('/forms/5'));
  expect(bodies[0].body).toMatchObject({ email: 'new@uni.example', form: SLUG });
  expect(bodies[2].body).toEqual({ challenge: 'c1', code: '123456', name: 'Awss Haddad' });
});

// WHIT-2347: an account a service looks after gets no code, and the page can't say so.
test('everybody waiting for a code is told of the way they used before', async () => {
  await renderForm();
  await askFor('any@uni.example');

  expect(await screen.findByTestId('email-code-other-way')).toHaveTextContent('Sign in the way you did before.');
});

test('somebody who already sent it chooses where to go', async () => {
  earlier = [{ id: 7 }];
  await renderForm();
  await askFor('back@uni.example');
  await typeCode('123456');

  fireEvent.click(await screen.findByRole('button', { name: 'See where it stands' }));
  expect(openPage).toHaveBeenCalledWith('/admin/x/my-form-submissions');
});

test('somebody suspended hears that their access is paused, not that the code is wrong', async () => {
  verifyAnswers = [{ status: 401, body: { error: 'x', details: { reason: 'access_paused' } } }];
  await renderForm();
  await askFor('new@uni.example');
  await typeCode('111111');

  expect(await screen.findByText('Your access is paused. Ask your workspace’s administrator.')).toBeInTheDocument();
  expect(screen.queryByText(/That code is not right/)).toBeNull();
});

test('a wrong code clears the boxes and says what to do', async () => {
  verifyAnswers = [{ status: 401, body: { error: 'no' } }];
  await renderForm();
  await askFor('new@uni.example');
  await typeCode('111111');

  expect(await screen.findByText(/That code is not right, or has expired/)).toBeInTheDocument();
  expect(openPage).not.toHaveBeenCalled();
});

test('an address the form does not take is explained at once', async () => {
  requestAnswer = { status: 422, body: { error: 'no', details: { email: 'domain' } } };
  await renderForm();
  await askFor('x@other.example');

  expect(await screen.findByText(/does not accept that email address/)).toBeInTheDocument();
  expect(screen.queryByTestId('email-code-verify')).toBeNull();
});

test('two-step verification goes on at the sign-in page', async () => {
  verifyAnswers = [{ status: 202, body: { requires_2fa: true } }];
  await renderForm();
  await askFor('two@uni.example');
  await typeCode('123456');

  await waitFor(() => expect(openPage).toHaveBeenCalledWith(`/login?form=${SLUG}&next=%2Fforms%2F5&step=2fa`));
});

// WHIT-1686: after a right code nothing can send it again while the page moves on.
test('a right code keeps the form shut until the page leaves', async () => {
  await renderForm();
  await askFor('new@uni.example');
  await typeCode('123456');

  expect(await screen.findByTestId('email-code-done')).toHaveTextContent('Signing you in…');
  const verifies = () => bodies.filter((entry) => entry.url.includes('/verify')).length;
  const sent = verifies();
  const submit = screen.getByRole('button', { name: 'Checking…' });
  expect(submit).toBeDisabled();
  fireEvent.submit(screen.getByTestId('email-code-verify'));
  expect(verifies()).toBe(sent);
});

test('a near-miss address on the form is caught before sending', async () => {
  await renderForm();
  fireEvent.change(await screen.findByLabelText('Your email address'), { target: { value: 'sam@uni.exmple' } });

  expect(screen.getByTestId('email-code-suggestion')).toHaveTextContent('Did you mean sam@uni.example?');
});

describe('when no code comes (WHIT-2260)', () => {
  // The page loads on the real clock; the waiting is on the test's.
  async function open() {
    await renderForm();
    await screen.findByLabelText('Your email address');
    jest.useFakeTimers();
  }
  afterEach(() => jest.useRealTimers());
  const pass = (seconds: number) => act(async () => {
    await jest.advanceTimersByTimeAsync(seconds * 1000);
  });

  test('an address that does not exist is named, and asked for again', async () => {
    requestAnswer = { status: 202, body: { data: { challenge: 'c1', expires_in: 600, message: '', watch: true } } };
    await open();
    await askFor('2026@uni.example');
    await screen.findByTestId('email-code-verify');
    await pass(6);
    expect(screen.getByTestId('email-code-verify')).toBeInTheDocument();

    returnedAnswer = { status: 200, body: { data: { returned: 'no_address' } } };
    await pass(5);
    expect(screen.getByText('The email address 2026@uni.example does not exist. Check it and try again.')).toBeInTheDocument();
    expect(screen.getByLabelText('Your email address')).toHaveValue('2026@uni.example');
    const asked = bodies.filter((b) => b.url.includes('/returned'));
    expect(asked).toHaveLength(2);
    expect(asked[0].body).toEqual({ challenge: 'c1' });
    await pass(400);
    expect(bodies.filter((b) => b.url.includes('/returned'))).toHaveLength(2);
  });

  test('after a minute the page shows the address and a way to change it', async () => {
    await open();
    await askFor('2026@uni.example');
    await screen.findByTestId('email-code-verify');
    expect(screen.queryByTestId('email-code-check-address')).toBeNull();
    await pass(61);
    expect(screen.getByTestId('email-code-check-address')).toHaveTextContent('2026@uni.example');
    expect(bodies.some((b) => b.url.includes('/returned'))).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'Change the address' }));
    expect(screen.getByLabelText('Your email address')).toHaveValue('2026@uni.example');
  });
});
