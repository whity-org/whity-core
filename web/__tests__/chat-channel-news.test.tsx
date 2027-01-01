/**
 * What Whity posts in a channel (design section 47 §6, WHIT-1504).
 *
 * What would go wrong unnoticed: saving a list that drops what was already on,
 * a list that didn't load being saved as "nothing", and a post shown in English
 * to somebody who reads Arabic.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor } from '@testing-library/react';

jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string) => fallback;
  return { useTranslation: () => t, useLanguageCode: () => 'en', useLanguageDirection: () => 'ltr' };
});

import { ChannelNewsDialog, messageWords } from '@/components/chat/channel-news';
import type { ChatApi } from '@/components/chat/chat-api';

const LIST = [
  { name: 'deal.won', group: 'sales', on: true },
  { name: 'deal.lost', group: 'sales', on: false },
  { name: 'invoice.paid', group: 'money', on: false },
];

it('saves what was on with what was added', async () => {
  const user = userEvent.setup();
  const onClose = jest.fn();
  const calls = { channelEvents: jest.fn(() => Promise.resolve(LIST)), setChannelEvents: jest.fn(() => Promise.resolve(LIST)) };
  render(<ChannelNewsDialog chat={{ id: 4, title: 'sales' }} api={calls as unknown as ChatApi} onClose={onClose} />);
  expect(await screen.findByRole('checkbox', { name: 'Deal won' })).toBeChecked();
  expect(screen.queryByText('Stock and buying')).not.toBeInTheDocument();
  await user.click(screen.getByRole('checkbox', { name: 'Invoice paid' }));
  await user.click(screen.getByRole('button', { name: 'Save' }));
  expect(calls.setChannelEvents).toHaveBeenCalledWith(4, ['deal.won', 'invoice.paid']);
  await waitFor(() => expect(onClose).toHaveBeenCalled());
});

it('offers nothing to save when the list did not load', async () => {
  const user = userEvent.setup();
  const channelEvents = jest.fn().mockRejectedValueOnce(new Error('down')).mockResolvedValue(LIST);
  render(<ChannelNewsDialog chat={{ id: 4, title: 'sales' }} api={{ channelEvents } as unknown as ChatApi} onClose={jest.fn()} />);
  expect(await screen.findByRole('alert')).toHaveTextContent('The list didn’t load.');
  expect(screen.queryByRole('button', { name: 'Save' })).not.toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByRole('checkbox', { name: 'Deal won' })).toBeInTheDocument();
});

it('says a post in the reader’s language, and an event it doesn’t know as it came', () => {
  const t = ((key: string) => `ar:${key}`) as unknown as Parameters<typeof messageWords>[1];
  expect(messageWords({ body: 'Deal won', posted: 'deal.won' }, t)).toBe('ar:news.dealWon');
  expect(messageWords({ body: 'Ship sailed', posted: 'ship.sailed' }, t)).toBe('Ship sailed');
  expect(messageWords({ body: 'Deal won' }, t)).toBe('Deal won');
});
