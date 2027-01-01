/**
 * A customer conversation inside Chat (design 3.5, UC.3, WHIT-1093; it was the
 * Messages page, ADR 0016, WHIT-939).
 *
 * What would go wrong unnoticed: a reply posted as a note (or the reverse), a
 * held agent reply shown as if it had gone, a note shown like a customer
 * message, and someone without the reply permission given a box to write in.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, within } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }),
}));

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'en',
  useTranslation:
    () =>
    (_key: string, fallback: string, values?: Record<string, string | number>) =>
      Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback),
}));

jest.mock('@whity/features/datetime', () => ({
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));

import { CustomerChat } from '@/components/chat/customer-chat';

let canReply = true;
let canManage = true;
const onRead = jest.fn();

function Chat({ unread = 0, details = false, at = null }: { unread?: number; details?: boolean; at?: number | null }) {
  return (
    <CustomerChat
      id={42}
      canReply={canReply}
      canManage={canManage}
      unreadAtOpen={unread}
      detailsOpen={details}
      pinned={false}
      onPin={() => undefined}
      onToggleDetails={() => undefined}
      onBack={() => undefined}
      onChanged={() => undefined}
      onRead={onRead}
      toMessage={at}
    />
  );
}

function json(status: number, body: unknown) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) });
}

const conversation = {
  id: 42,
  channel: 'email',
  subject: 'Cake order',
  status: 'open',
  contact: { name: 'Sara', address: 'sara@example.test' },
  customer: null,
  assignee: null,
  last_message_at: '2026-11-11 08:00:00',
  last_inbound_at: '2026-11-11 08:00:00',
  preview: 'Two cakes please',
  created_at: '2026-11-11 08:00:00',
  closed_at: null,
};

function message(over: Record<string, unknown>) {
  return {
    conversation_id: 42,
    has_html: false,
    author: null,
    by_agent: false,
    source: null,
    status_detail: null,
    attachments_not_shown: 0,
    send_after: null,
    sent_at: null,
    created_at: '2026-11-11 08:00:00',
    ...over,
  };
}

function routes(url: string, init?: RequestInit) {
  if (url.startsWith('/api/v1/messages/conversations?')) {
    return json(200, { data: [conversation], next_cursor: null, total: 1, counts: { open: 1, pending: 0, closed: 3 } });
  }
  if (url === '/api/v1/messages/conversations/42' && !init?.method) {
    return json(200, {
      data: {
        ...conversation,
        messages: [
          message({ id: 1, kind: 'inbound', body: 'Two cakes please', status: 'received' }),
          message({ id: 2, kind: 'note', body: 'Check the oven', status: 'noted', author: { id: 7, name: 'Lina' } }),
          message({
            id: 3,
            kind: 'outbound',
            body: 'Sure, Thursday?',
            status: 'queued',
            by_agent: true,
            author: { id: 7, name: 'Lina' },
            send_after: '2026-11-11 08:05:00',
          }),
        ],
      },
    });
  }
  if (url.endsWith('/replies') || url.endsWith('/notes') || url.endsWith('/cancel')) {
    return json(201, { data: {} });
  }
  return json(404, {});
}

beforeEach(() => {
  canReply = true;
  canManage = true;
  onRead.mockReset();
  mockApiClient.mockReset();
  mockApiClient.mockImplementation(routes);
  addToast.mockReset();
});

it('opens at the message a search found, and goes to another one of the same conversation', async () => {
  const shown: string[] = [];
  const original = Element.prototype.scrollIntoView;
  Element.prototype.scrollIntoView = function (this: Element) {
    shown.push(this.id);
  };
  try {
    const { rerender } = render(<Chat at={1} />);
    await screen.findByText('Two cakes please');
    await waitFor(() => expect(shown).toEqual(['chat-msg-1']));
    rerender(<Chat at={3} />);
    expect(shown).toEqual(['chat-msg-1', 'chat-msg-3']);
  } finally {
    Element.prototype.scrollIntoView = original;
  }
});

test('an answer from somebody the thread was copied to shows their address', async () => {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
    url === '/api/v1/messages/conversations/42' && !init?.method
      ? json(200, {
          data: {
            ...conversation,
            messages: [
              message({ id: 1, kind: 'inbound', body: 'Two cakes please', status: 'received' }),
              message({ id: 2, kind: 'inbound', body: 'And candles', status: 'received', source: 'copied', copied_from: 'copied@example.test' }),
            ],
          },
        })
      : routes(url, init)
  );
  render(<Chat />);

  const copied = (await screen.findByText('And candles')).closest('li') as HTMLElement;
  expect(within(copied).getAllByText('copied@example.test')[0]).toBeInTheDocument();
  expect(within(copied).getByText('Copied on this conversation')).toBeInTheDocument();
  const own = screen.getByText('Two cakes please').closest('li') as HTMLElement;
  expect(within(own).queryByText('Copied on this conversation')).toBeNull();
});

test('shows the conversation, marks it read, and puts the "n new" line above the unread', async () => {
  render(<Chat unread={1} />);

  expect(await screen.findByText('Check the oven')).toBeInTheDocument();
  expect(screen.getByText('Only the team sees this')).toBeInTheDocument();
  expect(screen.getByRole('separator')).toHaveTextContent('1 new');
  await waitFor(() => expect(onRead).toHaveBeenCalledWith(3));
});

test('the details pane says how to reach the customer', async () => {
  render(<Chat details />);

  const pane = await screen.findByRole('complementary', { name: 'Sara' });
  expect(within(pane).getByText('sara@example.test')).toBeInTheDocument();
  expect(within(pane).getByText('Unassigned')).toBeInTheDocument();
});

test('a held agent reply says it has not gone, and can be cancelled', async () => {
  render(<Chat />);

  expect(await screen.findByText(/Not sent yet\. Sends at 2026-11-11 08:05:00/)).toBeInTheDocument();
  expect(screen.getByText(/Agent for Lina/)).toBeInTheDocument();

  await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  await waitFor(() => expect(mockApiClient).toHaveBeenCalledWith('/api/v1/messages/3/cancel', { method: 'POST' }));
});

test('a reply goes to replies and a note goes to notes', async () => {
  render(<Chat />);
  await screen.findByText('Two cakes please', { selector: 'p' });

  const box = screen.getByRole('textbox', { name: 'Your reply' });
  await userEvent.type(box, 'Thursday works');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith(
      '/api/v1/messages/conversations/42/replies',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ body: 'Thursday works' }) })
    )
  );

  await userEvent.click(screen.getByRole('radio', { name: 'Internal note' }));
  await userEvent.type(screen.getByRole('textbox', { name: 'Your note' }), 'Called her');
  await userEvent.click(screen.getByRole('button', { name: 'Add note' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith('/api/v1/messages/conversations/42/notes', expect.objectContaining({ method: 'POST' }))
  );
});

test('without the reply permission there is no composer', async () => {
  canReply = false;
  canManage = false;
  render(<Chat />);

  expect(await screen.findByText(/Replying needs the “Reply to customers” permission/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Send' })).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /^Assign/ })).not.toBeInTheDocument();
});

test('assigning to me sends my id', async () => {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
    init?.method === 'PATCH' ? json(200, { data: conversation }) : routes(url, init)
  );
  render(<Chat />);

  const header = await screen.findByRole('heading', { name: 'Sara', level: 2 });
  await userEvent.click(within(header.closest('header') as HTMLElement).getByRole('button', { name: 'Assign' }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Assign to me' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith(
      '/api/v1/messages/conversations/42',
      expect.objectContaining({ method: 'PATCH', body: JSON.stringify({ assigned_profile_id: 7 }) })
    )
  );
});

test('Edit stops a held reply and puts its words in the composer', async () => {
  render(<Chat />);

  await userEvent.click(await screen.findByRole('button', { name: 'Edit' }));
  await waitFor(() => expect(mockApiClient).toHaveBeenCalledWith('/api/v1/messages/3/cancel', { method: 'POST' }));
  expect(await screen.findByRole('textbox', { name: 'Your reply' })).toHaveValue('Sure, Thursday?');
});

test('an email that came back says why in the language of the reader', async () => {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
    url === '/api/v1/messages/conversations/42' && !init?.method
      ? json(200, {
          data: {
            ...conversation,
            messages: [
              message({ id: 9, kind: 'outbound', body: 'Confirmed', status: 'failed', status_detail: 'The text the server keeps.', status_reason: 'returned.no_address', author: { id: 7, name: 'Lina' } }),
            ],
          },
        })
      : routes(url, init)
  );
  render(<Chat />);

  // The key's own text, not the stored one, so a translation reaches the screen.
  expect(await screen.findByText(/Not sent: the email came back, this address does not exist\./)).toBeInTheDocument();
  expect(screen.queryByText(/The text the server keeps/)).not.toBeInTheDocument();
});

test('a failed reply says why and can be sent again', async () => {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
    url === '/api/v1/messages/conversations/42' && !init?.method
      ? json(200, {
          data: {
            ...conversation,
            messages: [
              message({ id: 9, kind: 'outbound', body: 'Confirmed', status: 'failed', status_detail: 'The address bounced.', author: { id: 7, name: 'Lina' } }),
            ],
          },
        })
      : routes(url, init)
  );
  render(<Chat />);

  expect(await screen.findByText(/Not sent: The address bounced\./)).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith(
      '/api/v1/messages/9/send-again',
      expect.objectContaining({ method: 'POST' })
    )
  );
});

test('a message nobody could confirm: everyone reads it, only somebody who may write can press it', async () => {
  let pressed = 0;
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (url === '/api/v1/messages/9/send-again') {
      pressed += 1;
      return json(409, { error: 'This message was already sent again, or it did not fail' });
    }
    return url === '/api/v1/messages/conversations/42' && !init?.method
      ? json(200, {
          data: {
            ...conversation,
            messages: [
              message({ id: 9, kind: 'outbound', body: 'Confirmed', status: 'failed', status_detail: pressed > 0 ? 'sent_again' : 'cut_off' }),
            ],
          },
        })
      : routes(url, init);
  });
  canReply = false;
  const { unmount } = render(<Chat />);
  expect(await screen.findByText(/It may have arrived\. Send it again\?/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Send again' })).toBeNull();
  unmount();

  // Somebody else pressed it a moment earlier: said plainly, and not offered again.
  canReply = true;
  render(<Chat />);
  await userEvent.click(await screen.findByRole('button', { name: 'Send again' }));
  await waitFor(() => expect(addToast).toHaveBeenCalledWith('It was already sent again.', 'info'));
  expect(await screen.findByText('Sent again as a new message')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Send again' })).toBeNull();
});

test('a customer on two channels: messages name their channel, and Send by picks where the reply goes (UC.3)', async () => {
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (url === '/api/v1/messages/conversations/42' && !init?.method) {
      return json(200, {
        data: {
          ...conversation,
          send_by: [
            { channel: 'whatsapp', address: '+962790001234' },
            { channel: 'email', address: 'sara@example.test' },
          ],
          messages: [
            message({ id: 1, kind: 'inbound', body: 'Two cakes please', status: 'received', channel: 'email' }),
            message({ id: 2, kind: 'inbound', body: 'Can they be chocolate?', status: 'received', channel: 'whatsapp' }),
          ],
        },
      });
    }
    return routes(url, init);
  });
  render(<Chat />);
  await screen.findByText('Can they be chocolate?', { selector: 'p' });

  // Each message says which channel it came on.
  expect(screen.getAllByText('WhatsApp').length).toBeGreaterThan(0);

  // By default the reply follows the customer to WhatsApp, where they last wrote.
  await userEvent.type(screen.getByRole('textbox', { name: 'Your reply' }), 'Yes, chocolate');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith(
      '/api/v1/messages/conversations/42/replies',
      expect.objectContaining({ body: JSON.stringify({ body: 'Yes, chocolate', channel: 'whatsapp' }) })
    )
  );

  // Send by › Email sends the next one by email.
  await userEvent.click(screen.getByRole('button', { name: /Send by/ }));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: /Email/ }));
  await userEvent.type(screen.getByRole('textbox', { name: 'Your reply' }), 'Receipt attached');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() =>
    expect(mockApiClient).toHaveBeenCalledWith(
      '/api/v1/messages/conversations/42/replies',
      expect.objectContaining({ body: JSON.stringify({ body: 'Receipt attached', channel: 'email' }) })
    )
  );
});

test('a customer on one channel gets no picker and no channel tags', async () => {
  render(<Chat />);
  await screen.findByText('Two cakes please', { selector: 'p' });

  expect(screen.queryByRole('button', { name: /Send by/ })).not.toBeInTheDocument();
  expect(screen.getByText('Send by Email')).toBeInTheDocument();
});

describe('a request from the website form (WHIT-2115)', () => {
  const from = (website_request: unknown) =>
    mockApiClient.mockImplementation((url: string, init?: RequestInit) =>
      url === '/api/v1/messages/conversations/42' && !init?.method
        ? json(200, {
            data: {
              ...conversation,
              channel: 'webchat',
              contact: { name: 'Sara', address: 'website:0123456789abcdef01234567' },
              send_by: [],
              website_request,
              messages: [message({ id: 1, kind: 'inbound', body: 'Please call me', status: 'received' })],
            },
          })
        : routes(url, init)
    );

  test('says an answer doesn’t reach them, gives the address to copy, and takes only a note', async () => {
    const user = userEvent.setup();
    from({ contact: 'sara@example.test', is_email: true, language: 'en' });
    render(<Chat />);

    const bar = await screen.findByRole('note');
    expect(bar).toHaveTextContent('An answer here doesn’t reach Sara.');
    expect(within(bar).getByRole('link', { name: 'Write an email' })).toHaveAttribute('href', 'mailto:sara@example.test');
    await user.click(within(bar).getByRole('button', { name: 'Copy' }));
    expect(await navigator.clipboard.readText()).toBe('sara@example.test');

    expect(screen.queryByRole('textbox', { name: 'Your reply' })).not.toBeInTheDocument();
    await user.type(screen.getByRole('textbox', { name: 'Your note' }), 'Wrote to her{enter}');
    await waitFor(() => expect(mockApiClient).toHaveBeenCalledWith('/api/v1/messages/conversations/42/notes', expect.objectContaining({ method: 'POST' })));
    expect(mockApiClient.mock.calls.some(([url]) => String(url).endsWith('/replies'))).toBe(false);
    expect(document.body).not.toHaveTextContent('website:');
  });

  test('a phone number is called, and an older request points at its message', async () => {
    from({ contact: '+962 7 9000 0000', is_email: false });
    const { unmount } = render(<Chat />);
    expect(await screen.findByRole('link', { name: 'Call' })).toHaveAttribute('href', 'tel:+962790000000');
    unmount();

    from({ contact: null, is_email: false });
    render(<Chat />);
    expect(await screen.findByRole('note')).toHaveTextContent('their address is in the message');
  });
});
