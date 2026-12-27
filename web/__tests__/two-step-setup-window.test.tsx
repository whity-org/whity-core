/** Setting up two-step sign-in before the first sign-in (WHIT-1923): hard to lose, and it says what is wrong. */

import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { TwoFactorSetupWizard } from '@/components/TwoFactorSettings';

const SECRET = 'JBSWY3DPEHPK3PXP';
const started = { ok: true, status: 200, json: async () => ({ secret: SECRET, qrCodeUrl: `otpauth://totp/Whity:awss?secret=${SECRET}` }) };
const refusal = (status: number, message: string, wrongCode = false) => ({
  ok: false,
  status,
  headers: { get: (name: string) => (wrongCode && name === 'X-Auth-Refusal' ? 'credentials' : null) },
  json: async () => ({ message }),
});
const onComplete = jest.fn();
const onCancel = jest.fn();
let answers: unknown[];
let calls: string[];

beforeEach(() => {
  jest.clearAllMocks();
  answers = [started];
  calls = [];
  global.fetch = jest.fn(async (url: unknown) => {
    calls.push(String(url));

    return answers.shift();
  }) as never;
});

const open = () => render(<TwoFactorSetupWizard bearerToken="enroll.jwt.token" onComplete={onComplete} onCancel={onCancel} />);

test('a stray tap or Escape keeps the setup, and its secret is made once', async () => {
  open();
  await screen.findByText(SECRET);

  fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
  fireEvent.pointerDown(document.body);
  fireEvent.click(document.body);
  expect(onCancel).not.toHaveBeenCalled();
  expect(screen.getByText(SECRET)).toBeInTheDocument();
  expect(calls).toEqual(['/api/v1/auth/2fa/setup']);
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  expect(onCancel).toHaveBeenCalledTimes(1);
});

test('it explains the app, and a phone can open it without scanning', async () => {
  open();

  expect(await screen.findByRole('link', { name: 'Open my code app' })).toHaveAttribute('href', expect.stringContaining('otpauth://'));
  expect(screen.getByText(/You need a code app on your phone/)).toBeInTheDocument();
});

// WHIT-2089: jsdom has no screen width, so what a phone hides is read from the class.
test('on a phone it says why, to install an app first, and leads with opening it', async () => {
  const writeText = jest.fn(async () => undefined);
  Object.assign(navigator, { clipboard: { writeText } });
  open();
  const app = await screen.findByRole('link', { name: 'Open my code app' });
  const scan = () => screen.getByText('Scan with your authenticator app:').parentElement;

  expect(screen.getByText(/This workspace asks for a code as well as your password/)).toBeInTheDocument();
  expect(screen.getByText(/install it from your app store first/)).toBeInTheDocument();
  expect(scan()).toHaveClass('max-sm:hidden');
  expect(screen.getByRole('button', { name: 'Next' })).toHaveClass('max-sm:hidden');

  fireEvent.click(screen.getByRole('button', { name: 'Copy the key' }));
  expect(writeText).toHaveBeenCalledWith(SECRET);
  fireEvent.click(app);
  expect(screen.getByRole('button', { name: 'Next' })).not.toHaveClass('max-sm:hidden');
  expect(scan()).toHaveClass('max-sm:hidden');
  fireEvent.click(screen.getByRole('button', { name: 'My code app is on another phone' }));
  expect(scan()).not.toHaveClass('max-sm:hidden');
});

test('somebody who has added the key already can go on', async () => {
  open();
  fireEvent.click(await screen.findByRole('button', { name: 'I added it, go on' }));

  expect(screen.getByLabelText(/Enter the 6-digit code/)).toBeInTheDocument();
});

test('a setup that cannot start says so and can be tried again', async () => {
  answers = [{ ok: false, status: 503, json: async () => ({}) }, started];
  open();

  expect(await screen.findByRole('alert')).toHaveTextContent('The setup could not start. Try again.');
  expect(screen.queryByRole('button', { name: 'Next' })).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByText(SECRET)).toBeInTheDocument();
});

test('Enter sends the code, and a wrong one says what to do', async () => {
  answers = [started, refusal(401, 'Invalid authentication code', true), { ok: true, status: 200, json: async () => ({ backup_codes: ['AAAA'] }) }];
  open();
  await screen.findByText(SECRET);
  fireEvent.click(screen.getByRole('button', { name: 'Next' }));

  const code = screen.getByLabelText(/Enter the 6-digit code/);
  expect(code).toHaveAttribute('inputmode', 'numeric');
  fireEvent.change(code, { target: { value: '123456' } });
  fireEvent.submit(code.closest('form')!);
  expect(await screen.findByRole('alert')).toHaveTextContent(/That code did not match\..*lists this account twice, use the newest/);
  fireEvent.submit(code.closest('form')!);
  await waitFor(() => expect(onComplete).toHaveBeenCalledWith(['AAAA']));
});

test.each([
  [401, 'Unauthorized', 'Time ran out. Sign in again to start the setup'],
  [429, 'Too many attempts', 'Too many wrong codes.'],
  [409, '2FA is already enabled for this user', '2FA is already enabled for this user'],
])('a %s after the code says what happened', async (status, message, shown) => {
  answers = [started, refusal(status, message)];
  open();
  await screen.findByText(SECRET);
  fireEvent.click(screen.getByRole('button', { name: 'Next' }));
  const code = screen.getByLabelText(/Enter the 6-digit code/);
  fireEvent.change(code, { target: { value: '123456' } });
  fireEvent.submit(code.closest('form')!);
  expect(await screen.findByRole('alert')).toHaveTextContent(shown);
  expect(screen.queryAllByRole('button', { name: 'Sign in again' })).toHaveLength(status === 401 ? 1 : 0);
});

test('when the time ran out before the setup could start, it leads back to the sign-in', async () => {
  answers = [refusal(503, ''), refusal(401, 'Authentication required')];
  open();

  fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));
  await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Time ran out. Sign in again to start the setup.'));
  expect(screen.queryByRole('button', { name: 'Try again' })).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Sign in again' }));
  expect(onCancel).toHaveBeenCalledTimes(1);
});
