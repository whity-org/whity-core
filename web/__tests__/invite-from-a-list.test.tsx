/** WHIT-2019: several people at once, a line for each before and after sending. */

import React from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { InvitationsPanel } from '@/app/(protected)/admin/users/invitations-panel';

jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true }) }));
jest.mock('@/app/(protected)/admin/users/use-role-options', () => ({
  useRoleOptions: () => ({ roleOptions: [{ value: 'user', label: 'User' }, { value: 'cook', label: 'Cook', description: 'Bake the morning bread' }], isLoadingRoles: false }),
}));
const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...args: unknown[]) => mockGet(...args), POST: (...args: unknown[]) => mockPost(...args) },
}));

type Body = { email: string; role: string; name?: string; note?: string };
const sentTo = (): Body[] => mockPost.mock.calls.filter(([path]) => path === '/api/v1/invitations').map(([, options]) => options.body);
const no = (status: number, details: unknown = {}) => ({ error: { error: 'English only', details }, response: { ok: false, status } });
const yes = (delivery = 'sent', link?: string) => ({ data: { data: { id: 1, delivery, link } }, response: { ok: true, status: 201 } });

/** `known` is what the workspace says of each address; `answer` what each invitation gets. */
function server(known: Record<string, string>, answer: (email: string) => unknown = () => yes(), places: unknown = null) {
  mockPost.mockImplementation(async (path: string, options: { body: { emails: string[]; email: string } }) =>
    path.endsWith('/check')
      ? {
          data: { data: { people: options.body.emails.map((email) => ({ email, state: known[email] ?? 'new' })), places } },
          response: { ok: true, status: 200 },
        }
      : answer(options.body.email),
  );
}
const line = (email: string) => screen.getByText(email).closest('li') as HTMLElement;

async function open(list: string, props: Record<string, unknown> = {}) {
  const onInviteOpenChange = jest.fn();
  render(<InvitationsPanel inviteOpen onInviteOpenChange={onInviteOpenChange} inviteEmail={list} {...props} />);
  const user = userEvent.setup({ pointerEventsCheck: 0 });
  await screen.findByLabelText('Email addresses');
  await user.click(screen.getByRole('combobox', { name: 'Role for everyone in the list' }));
  await user.click(await screen.findByRole('option', { name: 'User' }));
  return { user, onInviteOpenChange };
}

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.scrollIntoView ??= () => undefined;
});
beforeEach(() => {
  jest.clearAllMocks();
  mockGet.mockResolvedValue({ data: { data: [], places: null } });
});

test('a list pasted into the one-person field opens as a list', async () => {
  render(<InvitationsPanel inviteOpen onInviteOpenChange={jest.fn()} />);
  const field = await screen.findByLabelText('Email');
  fireEvent.paste(field, { clipboardData: { getData: () => 'a@example.test\nb@example.test' } });
  expect(await screen.findByLabelText('Email addresses')).toHaveValue('a@example.test\nb@example.test');
});

test('nothing is sent before each person has a line; whoever is here or invited already gets nothing', async () => {
  server({ 'here@example.test': 'member', 'waits@example.test': 'invited' });
  const { user } = await open('Sara <sara@example.test>\nhere@example.test\nwaits@example.test\nnobody');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  expect(await screen.findByText('Ready')).toBeInTheDocument();
  expect(within(line('here@example.test')).getByText(/Here already/)).toBeInTheDocument();
  expect(within(line('waits@example.test')).getByText(/Invited already/)).toBeInTheDocument();
  expect(screen.getByText(/left out: nobody/)).toBeInTheDocument();
  expect(sentTo()).toEqual([]);

  await user.click(screen.getByRole('button', { name: 'Send the invitations (1)' }));
  expect(await screen.findByRole('button', { name: 'Done' })).toBeInTheDocument();
  expect(sentTo()).toEqual([{ email: 'sara@example.test', role: 'user', name: 'Sara', only_new: true }]);
  expect(within(line('sara@example.test')).getByText('Sent')).toBeInTheDocument();
  expect(mockGet).toHaveBeenCalledTimes(2);
});

test('a full plan is seen before sending, and only those with a place go', async () => {
  server({}, () => yes(), { limit: 5, used: 4, blocks: true });
  const { user } = await open('a@example.test\nb@example.test');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  await screen.findByText('Ready');
  expect(within(line('b@example.test')).getByText('No place left on the plan')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Send the invitations (1)' }));
  await screen.findByRole('button', { name: 'Done' });
  expect(sentTo().map((body) => body.email)).toEqual(['a@example.test']);
  expect(screen.getAllByRole('listitem')[0]).toHaveTextContent('b@example.test');
});

test('too many just now stops there, and only the rest is tried again', async () => {
  let busy = true;
  server({}, (email) => (email === 'b@example.test' && busy ? no(429) : yes()));
  const { user } = await open('a@example.test\nb@example.test\nc@example.test');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  await user.click(await screen.findByRole('button', { name: 'Send the invitations (3)' }));
  expect(await screen.findByText(/Too many invitations were sent just now/)).toBeInTheDocument();
  expect(sentTo().map((body) => body.email)).toEqual(['a@example.test', 'b@example.test']);

  busy = false;
  await user.click(await screen.findByRole('button', { name: 'Try the rest again (2)' }));
  await waitFor(() => expect(screen.getAllByText('Sent')).toHaveLength(3));
  expect(sentTo().map((body) => body.email)).toEqual(['a@example.test', 'b@example.test', 'b@example.test', 'c@example.test']);
});

test('one refusal does not stop the others, and is said in our words; without email the link is there', async () => {
  server({}, (email) => (email === 'a@example.test' ? no(409, { code: 'already_member' }) : yes('off', 'https://app.test/x?token=1')));
  const { user } = await open('a@example.test\nb@example.test');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  await user.click(await screen.findByRole('button', { name: 'Send the invitations (2)' }));
  expect(await screen.findByText('https://app.test/x?token=1')).toBeInTheDocument();
  expect(within(line('a@example.test')).getByText(/Here already/)).toBeInTheDocument();
});

test('two presses send one email, and somebody invited in the meantime is said to be', async () => {
  server({}, (email) => (email === 'b@example.test' ? no(409, { code: 'already_invited' }) : yes()));
  const { user } = await open('a@example.test\nb@example.test');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  await user.dblClick(await screen.findByRole('button', { name: 'Send the invitations (2)' }));
  await screen.findByRole('button', { name: 'Done' });
  expect(sentTo().map((body) => body.email)).toEqual(['a@example.test', 'b@example.test']);
  expect(within(line('b@example.test')).getByText(/Invited already/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Try the rest again/ })).toBeNull();
});

test('one note goes with everyone, starting from the role’s own description', async () => {
  server({});
  const { user } = await open('a@example.test\nb@example.test');
  const note = screen.getByLabelText(/What will you ask of them all/);
  expect(note).toHaveValue('');
  await user.click(screen.getByRole('combobox', { name: 'Role for everyone in the list' }));
  await user.click(await screen.findByRole('option', { name: 'Cook' }));
  expect(note).toHaveValue('Bake the morning bread');
  await user.type(note, ', see example.com');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  expect(await screen.findByText(/with no web or email address/)).toBeInTheDocument();
  expect(mockPost).not.toHaveBeenCalled();
  await user.clear(note);
  await user.type(note, 'Read three exams');
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  await user.click(await screen.findByRole('button', { name: 'Send the invitations (2)' }));
  await screen.findByRole('button', { name: 'Done' });
  expect(sentTo().map((body) => body.note)).toEqual(['Read three exams', 'Read three exams']);
});

test('more than fifty is refused before anything is asked', async () => {
  const { user } = await open(Array.from({ length: 51 }, (_, n) => `p${n}@example.test`).join('\n'));
  await user.click(screen.getByRole('button', { name: 'Check the list' }));
  expect(await screen.findByText(/51 addresses. Invite at most 50/)).toBeInTheDocument();
  expect(mockPost).not.toHaveBeenCalled();
});

test('the quick command says what it left out', async () => {
  render(<InvitationsPanel inviteOpen onInviteOpenChange={jest.fn()} inviteEmail="a@example.test" leftOut={['to', 'sales']} />);
  expect(await screen.findByText(/left out: to · sales/)).toBeInTheDocument();
});
