/**
 * Programs that post to a channel (design section 47 §6, WHIT-1501).
 *
 * What would go wrong unnoticed: the address never shown (it exists only in
 * that one answer), or deleting one without being asked first.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor } from '@testing-library/react';

jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string, values?: Record<string, string | number>) =>
    Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback);
  return { useTranslation: () => t, useLanguageCode: () => 'en', useLanguageDirection: () => 'ltr' };
});
jest.mock('@whity/features/datetime', () => ({ useDateDisplay: () => ({ dateTime: (v: string | null) => v }) }));

import { ChannelProgramsDialog } from '@/components/chat/channel-programs';
import type { ChatApi } from '@/components/chat/chat-api';

const SHOP = { id: 3, name: 'Online shop', prefix: 'wch_abcd', made_by: { id: 7, name: 'Awss Haddad' }, last_used_at: null, created_at: '2026-11-16T09:00:00Z' };
const ADDRESS = 'https://app.example/api/v1/public/chat-webhooks/wch_secret';

function open(list = [SHOP]) {
  const calls = {
    webhooks: jest.fn(() => Promise.resolve(list)),
    addWebhook: jest.fn(() => Promise.resolve({ id: 4, name: 'Forms', address: ADDRESS })),
    deleteWebhook: jest.fn(() => Promise.resolve({})),
  };
  render(<ChannelProgramsDialog chat={{ id: 4, title: 'orders' }} api={calls as unknown as ChatApi} onClose={jest.fn()} />);
  return calls;
}

it('shows a new address once, with how to try it', async () => {
  const calls = open([]);
  const user = userEvent.setup();
  const add = screen.getByRole('button', { name: 'Make an address' });
  expect(add).toBeDisabled();
  await user.type(screen.getByLabelText('Name of the program'), ' Forms ');
  await user.click(add);
  expect(calls.addWebhook).toHaveBeenCalledWith(4, 'Forms');
  expect(await screen.findByText(ADDRESS)).toBeInTheDocument();
  expect(screen.getByText(`curl -H "Content-Type: application/json" -d "{\\"text\\": \\"Hello\\"}" ${ADDRESS}`)).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Done' }));
  expect(screen.queryByText(ADDRESS)).not.toBeInTheDocument();
});

it('asks before an address stops working', async () => {
  const calls = open();
  const user = userEvent.setup();
  expect(await screen.findByText('Nothing posted yet · Added by Awss Haddad')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Delete Online shop' }));
  expect(calls.deleteWebhook).not.toHaveBeenCalled();
  expect(screen.getByText(/stops working now/)).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Delete' }));
  expect(calls.deleteWebhook).toHaveBeenCalledWith(4, 3);
  await waitFor(() => expect(screen.queryByText('Online shop')).not.toBeInTheDocument());
});
