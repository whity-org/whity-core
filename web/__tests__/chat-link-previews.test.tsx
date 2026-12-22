/**
 * Link previews in Chat (WHIT-1502).
 *
 * What would go wrong unnoticed: a reader who may not open a record seeing its
 * name or amount, an overdue invoice looking merely sent, a meeting moved by
 * the reader's time zone, someone offered to remove a preview that isn't
 * theirs, and the workspace's switch saving the wrong choice.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, render, screen, waitFor } from '@testing-library/react';

jest.mock('@whity/features/datetime', () => ({
  deviceTimeZone: () => 'Asia/Amman',
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));
const apiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ ...jest.requireActual('@/lib/api/client'), apiFetch: (...a: unknown[]) => apiFetch(...a) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

import { ChatChannelsCard } from '@/components/chat/chat-settings';
import { LinkPreview } from '@/components/chat/link-preview';
import { MessageItem, type MessageActions } from '@/components/chat/message-parts';
import type { ChatMessage, ChatPreview } from '@/lib/chat-wire';

const invoice: ChatPreview = {
  type: 'record',
  record: 'invoice',
  id: 7,
  href: '/money/invoices/7',
  can_remove: false,
  seen: true,
  title: 'Example Clinic',
  number: 'INV-7',
  who: null,
  status: 'issued',
  overdue: true,
  amount_minor: 312000,
  currency: 'JOD',
  at: '2026-01-31',
};

test('a web page shows its site and title and opens in its own tab', () => {
  render(<LinkPreview preview={{ type: 'link', url: 'https://bakery.example/', title: 'Sourdough', site: 'Example Bakery', picture: '/api/v1/chat/link-pictures/ab', can_remove: true }} />);
  // jsdom 27+ gives spans and bdi their real `display: inline` and no Tailwind loads in Jest,
  // so the accessible name joins the parts without the space a browser adds for grid and flex items.
  const link = screen.getByRole('link', { name: /^Example Bakery\s*Sourdough$/ });
  expect(link).toHaveAttribute('href', 'https://bakery.example/');
  expect(link).toHaveAttribute('rel', 'noopener noreferrer');
  expect(link.querySelector('img')).toHaveAttribute('src', '/api/v1/chat/link-pictures/ab');
});

test('a record shows its number, status and amount as its own page does', () => {
  render(<LinkPreview preview={invoice} />);
  const card = screen.getByRole('link');
  expect(card).toHaveAttribute('href', '/money/invoices/7');
  expect(card).toHaveTextContent('Invoice INV-7');
  expect(card).toHaveTextContent('Late');
  expect(card).toHaveTextContent('JOD 312.000');
  expect(card).toHaveTextContent('due 2026-01-31');
});

test('a record the reader may not see says only what kind it is', () => {
  render(<LinkPreview preview={{ type: 'record', record: 'invoice', id: 7, href: '/money/invoices/7', can_remove: false, seen: false }} />);
  expect(screen.getByText('Invoice')).toBeInTheDocument();
  expect(screen.getByText('You can’t see this one, or it is no longer here.')).toBeInTheDocument();
  expect(screen.queryByRole('link')).toBeNull();
});

test('a meeting keeps the time it was given', () => {
  render(<LinkPreview preview={{ ...invoice, record: 'meeting', status: 'scheduled', number: null, amount_minor: null, currency: null, overdue: false, at: '2026-12-10T08:00:00' } as ChatPreview} />);
  expect(screen.getByText('08:00')).toBeInTheDocument();
});

test('only whoever may remove a preview is offered to, and only once there is one', async () => {
  const onRemovePreview = jest.fn();
  const noop = () => undefined;
  const actions: MessageActions = { onReply: noop, onThread: noop, onReact: noop, onPin: noop, onCopy: noop, onEdit: noop, onDelete: noop, onQuote: noop, onRemovePreview };
  const message = (preview: ChatPreview): ChatMessage => ({
    id: 20, chat_id: 4, kind: 'message', body: 'https://bakery.example', author: { type: 'person', profile_id: 3, name: 'Amro Saleh' }, mentions: [], status: 'posted', waiting_for: null,
    can_decide: false, proposal: null, event: null, created_at: null, reply_to: null, thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null,
    preview, pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false,
  });
  const item = (preview: ChatPreview) => (
    <MessageItem t={(_k, fallback) => fallback} message={message(preview)} layout="bubbles" myId={3} readMarks={[]} actions={actions} />
  );
  const open = async () => userEvent.click(screen.getByRole('button', { name: 'More actions' }));

  const { rerender } = render(item({ type: 'waiting', can_remove: true }));
  expect(screen.getByRole('status', { name: 'Looking at the link' })).toBeInTheDocument();
  await open();
  expect(await screen.findByRole('menuitem', { name: 'Copy text' })).toBeInTheDocument();
  expect(screen.queryByRole('menuitem', { name: 'Remove the link preview' })).toBeNull();

  rerender(item({ ...invoice, can_remove: true }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Remove the link preview' }));
  expect(onRemovePreview).toHaveBeenCalled();
});

test('admins turn previews off for the workspace without touching who makes channels', async () => {
  apiFetch.mockImplementation(async (_path: string, init?: RequestInit) => ({
    ok: true,
    status: 200,
    json: async () => (init?.method === 'PUT' ? { data: {} } : { data: [], can_create: true, can_administer: true, admins_only: false, link_previews: true }),
  }));
  await act(async () => void render(<ChatChannelsCard />));
  const on = await screen.findByRole('switch', { name: /Show what web links are about/ });
  expect(on).toBeChecked();
  await userEvent.click(on);
  await waitFor(() => expect(apiFetch).toHaveBeenCalledWith('/api/v1/chat/channels/settings', expect.objectContaining({ method: 'PUT', body: JSON.stringify({ link_previews: false }) })));
  expect(on).not.toBeChecked();
});
