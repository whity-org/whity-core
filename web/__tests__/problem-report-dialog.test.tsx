/** WHIT-2180: the report dialog. Nothing goes before Send, and nothing goes that isn't shown. */
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { ReportAtFoot, ReportInBar, ReportOffer } from '@/components/problem-reports/report-problem';
import { setOwnWords } from '@/lib/problem-reports/own-words';
import { forgetSteps, noteFailed, noteOpened } from '@/lib/problem-reports/steps';

const send = jest.fn();
let pathname = '/admin/inbox';
let user: { id: number; tenant_id: number; email: string; display_name: string } | null = null;
let workspaceSite = false;
jest.mock('@/lib/api/client', () => ({ apiFetch: (...given: unknown[]) => send(...given), api: {} }));
jest.mock('next/navigation', () => ({ usePathname: () => pathname, useRouter: () => ({ push: jest.fn() }) }));
// Loaded at once instead of when it is pressed.
jest.mock('next/dynamic', () => () => jest.requireActual('@/components/problem-reports/report-dialog').ReportDialog);
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user, memberships: user === null ? [] : [{ tenant_id: 1, tenant_name: 'Example Bakery', role: 'member' }], isLoading: false }) }));
jest.mock('@/lib/branding-context', () => ({ useBranding: () => ({ siteName: 'Example Bakery', logoWideUrl: null, logoSquareUrl: null, workspaceSite }), useHomePath: () => '/dashboard' }));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/components/auth/turnstile-widget', () => ({ TurnstileWidget: ({ onToken }: { onToken: (token: string) => void }) => <button type="button" onClick={() => onToken('a-token')}>I am a person</button> }));

const answer = (status: number, body: unknown) => Promise.resolve({ status, json: () => Promise.resolve(body) });
const sentReport = () => JSON.parse((send.mock.calls.at(-1)![1].body as FormData).get('report') as string);
const open = async () => {
  fireEvent.click(screen.getByTestId('report-problem'));
  const dialog = await screen.findByTestId('report-dialog');
  // jsdom can't draw, as some browsers can't.
  await within(dialog).findByText(/could not take a picture/);
  return dialog;
};

beforeAll(() => {
  URL.createObjectURL = () => 'blob:picture';
  URL.revokeObjectURL = () => {};
});
beforeEach(async () => {
  send.mockReset();
  forgetSteps();
  pathname = '/admin/inbox';
  workspaceSite = false;
  user = { id: 7, tenant_id: 1, email: 'ibrahim@example-bakery.com', display_name: 'Ibrahim Mansour' };
  setOwnWords({ common: { 'problemReport.status.new': 'New' } }, 'Whity');
  await noteOpened('/f/SECRET');
  noteFailed('POST', 500, '7f3a-91c2');
});

it('sends what it shows, and nothing before Send', async () => {
  render(<ReportInBar />);
  const dialog = await open();
  expect(dialog).toHaveTextContent('Goes to the people who run Example Bakery. Nothing is sent until you press Send.');
  fireEvent.change(within(dialog).getByLabelText('What went wrong?'), { target: { value: 'The code never works.' } });
  fireEvent.click(within(dialog).getByRole('button', { name: 'See everything' }));
  const shown = within(dialog).getByTestId('report-everything');
  expect(send).not.toHaveBeenCalled();

  send.mockReturnValue(answer(201, { data: { number: 1042 } }));
  fireEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
  await screen.findByText('Your report was sent');
  expect(send.mock.calls[0]![0]).toBe('/api/v1/me/problem-reports');
  const went = sentReport();
  // Every fact that went is a fact that was shown.
  expect(Object.keys(went).sort()).toEqual(['browser', 'device', 'doing', 'language', 'page', 'screen', 'steps', 'version', 'words']);
  expect(went.words).toBe('The code never works.');
  expect(went.page).toBe('/admin/inbox');
  expect(shown).toHaveTextContent('Inbox');
  expect(shown).toHaveTextContent(`${went.screen.width} × ${went.screen.height}`);
  expect(went.steps.map(({ kind, label, status, reference }: Record<string, unknown>) => [kind, label, status, reference])).toEqual([
    ['opened', '/f/[slug]', null, null],
    ['failed', null, 500, '7f3a-91c2'],
  ]);
  expect(shown).toHaveTextContent('Opened: Public form');
  expect(shown).toHaveTextContent('error 500 · 7f3a-91c2');
  expect(screen.getByTestId('report-sent')).toHaveTextContent('P-1042');
  expect(screen.getByRole('link', { name: 'See my report' })).toHaveAttribute('href', '/problem-reports/1042');
});

it('keeps the words and the picture when it can’t be sent, and gives focus back', async () => {
  render(<ReportInBar />);
  const dialog = await open();
  fireEvent.change(within(dialog).getByLabelText('What went wrong?'), { target: { value: 'It broke.' } });
  fireEvent.change(screen.getByTestId('own-picture'), { target: { files: [new File(['x'], 'passport.png', { type: 'image/png' })] } });
  expect(dialog).toHaveTextContent('can’t cover names in it, so check it first');
  expect(within(dialog).queryByRole('button', { name: 'Hide more' })).toBeNull();

  send.mockReturnValueOnce(Promise.reject(new TypeError('offline')));
  fireEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
  expect(await within(dialog).findByRole('alert')).toHaveTextContent('there is no internet connection');
  expect(within(dialog).getByLabelText('What went wrong?')).toHaveValue('It broke.');
  expect(within(dialog).getByTestId('report-preview')).toBeInTheDocument();

  send.mockReturnValueOnce(answer(422, { error: 'Too large', details: { code: 'picture_too_large', max_mb: 5 } }));
  fireEvent.click(within(dialog).getByRole('button', { name: 'Try again' }));
  await waitFor(() => expect(within(dialog).getByRole('alert')).toHaveTextContent('up to 5 MB'));
  expect(((send.mock.calls[1]![1].body as FormData).get('picture') as File).name).toBe('picture.png');

  fireEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
  await waitFor(() => expect(screen.getByTestId('report-problem')).toHaveFocus());
});

it('refuses a file that is no picture before it is sent', async () => {
  render(<ReportInBar />);
  const dialog = await open();
  fireEvent.change(screen.getByTestId('own-picture'), { target: { files: [new File(['x'], 'a.pdf', { type: 'application/pdf' })] } });
  expect(within(dialog).getByRole('alert')).toHaveTextContent('must be a PNG or a JPG');
});

it('asks a visitor for an email they may leave empty, and for the check the server wants', async () => {
  user = null;
  pathname = '/f/abc123';
  render(<ReportAtFoot known />);
  const dialog = await open();
  const email = within(dialog).getByLabelText('Your email, for the answer');
  fireEvent.change(email, { target: { value: 'nope' } });
  send.mockReturnValueOnce(answer(422, { details: { code: 'email_invalid' } }));
  fireEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
  expect(await within(dialog).findByText('This email address does not look right.')).toBeInTheDocument();
  expect(email).toHaveFocus();

  fireEvent.change(email, { target: { value: '' } });
  send.mockReturnValueOnce(answer(422, { details: { code: 'bot_check_needed', provider: 'turnstile', site_key: 'key' } }));
  fireEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
  const person = await within(dialog).findByRole('button', { name: 'I am a person' });
  expect(within(dialog).getByRole('button', { name: 'Send' })).toBeDisabled();
  fireEvent.click(person);
  send.mockReturnValueOnce(answer(201, { data: { number: 1041, answer_by_email: false } }));
  await act(async () => void fireEvent.click(within(dialog).getByRole('button', { name: 'Send' })));
  expect(send.mock.calls[0]![0]).toBe('/api/v1/public/problem-reports/form/abc123');
  expect(sentReport()).toMatchObject({ email: '', bot_token: 'a-token', page: '/f/[slug]' });
  expect(await screen.findByText(/You left no email, so nobody can answer you/)).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'See my report' })).toBeNull();
});

it('is not on a page that belongs to no workspace, and is on a workspace’s own site', async () => {
  user = null;
  pathname = '/login';
  const { rerender } = render(<ReportAtFoot known={false} />);
  expect(screen.queryByTestId('report-problem')).toBeNull();
  workspaceSite = true;
  rerender(<ReportAtFoot known={false} />);
  await open();
  send.mockReturnValueOnce(answer(201, { data: { number: 1 } }));
  fireEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(send.mock.calls[0]?.[0]).toBe('/api/v1/public/problem-reports'));
});

it('is offered beside a message from the second refusal on', () => {
  const { rerender } = render(<ReportOffer message={null} />);
  rerender(<ReportOffer message="Wrong code." />);
  expect(screen.queryByTestId('report-offer')).toBeNull();
  rerender(<ReportOffer message={null} />);
  rerender(<ReportOffer message="Wrong code." />);
  expect(screen.getByTestId('report-offer')).toHaveTextContent('Still not working? Tell the people who can help.');
});
