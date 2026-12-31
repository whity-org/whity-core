/**
 * Saved messages, reminders, send later and drafts on every device (design
 * section 47 §6, WHIT-1500).
 *
 * What would go wrong unnoticed: a draft finished on the phone coming back on
 * the computer, words typed offline replaced by older ones, another
 * workspace's drafts removed, and a scheduled message at the wrong hour.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'en',
  useTranslation:
    () =>
    (_key: string, fallback: string, values?: Record<string, string | number>) =>
      Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback),
  useLanguageDirection: () => 'ltr',
}));
jest.mock('@whity/features/datetime', () => ({
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));

import { LaterView, laterTimes, SendLaterDialog } from '@/components/chat/later';
import type { ChatApi } from '@/components/chat/chat-api';
import { DRAFT_PAUSE_MS, chatDraftKey, forgetChatDrafts, mergeChatDrafts, onDraftFromElsewhere, readChatDraft, saveChatDraft, setDraftSend } from '@/lib/chat-drafts';
import type { ChatDraftKept, ChatLater } from '@/lib/chat-wire';

const kept = (chat: number, body: string, root: number | null = null): ChatDraftKept => ({ chat_id: chat, thread_root: root, body, mentions: [], updated_at: '2026-12-03T08:00:00Z' });
const HERE = new Set([4, 5]);
const KEY = chatDraftKey(7, 4);

describe('drafts on every device', () => {
  const send = jest.fn<Promise<unknown>, unknown[]>(() => Promise.resolve());
  const pause = () => jest.advanceTimersByTimeAsync(DRAFT_PAUSE_MS);

  beforeEach(() => {
    jest.useFakeTimers();
    send.mockClear();
    forgetChatDrafts();
    setDraftSend(send);
  });
  afterEach(() => {
    setDraftSend(null);
    jest.useRealTimers();
  });

  it('tells the server once the typing pauses, and again when it is emptied', async () => {
    saveChatDraft(KEY, { text: 'The fl', mentions: [] });
    saveChatDraft(KEY, { text: 'The flour', mentions: [] });
    await pause();
    expect(send.mock.calls).toEqual([[4, null, { text: 'The flour', mentions: [] }]]);
    saveChatDraft(KEY, { text: 'The flour', mentions: [] });
    await pause();
    expect(send).toHaveBeenCalledTimes(1);

    saveChatDraft(KEY, { text: '', mentions: [] });
    await pause();
    expect(send).toHaveBeenLastCalledWith(4, null, { text: '', mentions: [] });
    expect(window.localStorage.getItem(KEY)).toBeNull();
  });

  it('does not wait for the pause when Chat is left', () => {
    saveChatDraft(KEY, { text: 'half a th', mentions: [] });
    setDraftSend(null);
    expect(send).toHaveBeenCalledWith(4, null, { text: 'half a th', mentions: [] });
  });

  it('brings in what was written elsewhere, and clears what was finished there', async () => {
    const told: string[] = [];
    const stop = onDraftFromElsewhere((key) => told.push(key));
    mergeChatDrafts(7, [kept(4, 'from the phone'), kept(4, 'a reply', 30)], HERE, Date.now());
    expect(readChatDraft(KEY).text).toBe('from the phone');
    expect(readChatDraft(chatDraftKey(7, 4, 30)).text).toBe('a reply');

    await jest.advanceTimersByTimeAsync(1000);
    mergeChatDrafts(7, [], HERE, Date.now());
    expect(readChatDraft(KEY).text).toBe('');
    expect(told).toEqual([KEY, chatDraftKey(7, 4, 30), KEY, chatDraftKey(7, 4, 30)]);
    expect(send).not.toHaveBeenCalled();
    stop();
  });

  it('never replaces words the server has not got yet', async () => {
    send.mockRejectedValueOnce(new Error('offline'));
    saveChatDraft(KEY, { text: 'typed on the train', mentions: [] });
    await pause();
    mergeChatDrafts(7, [kept(4, 'older')], HERE, Date.now());
    expect(readChatDraft(KEY).text).toBe('typed on the train');
    await pause();
    expect(send).toHaveBeenCalledTimes(2);
  });

  it('ignores an answer that was asked for before the draft reached the server', async () => {
    const askedAt = Date.now();
    await jest.advanceTimersByTimeAsync(10);
    saveChatDraft(KEY, { text: 'new words', mentions: [] });
    await pause();
    mergeChatDrafts(7, [], HERE, askedAt);
    expect(readChatDraft(KEY).text).toBe('new words');
  });

  it('leaves the drafts of another workspace alone', async () => {
    const other = chatDraftKey(7, 900);
    saveChatDraft(other, { text: 'elsewhere', mentions: [] });
    await pause();
    send.mockClear();
    await jest.advanceTimersByTimeAsync(1000);
    mergeChatDrafts(7, [], HERE, Date.now());
    expect(readChatDraft(other).text).toBe('elsewhere');
  });
});

describe('choosing when', () => {
  it('offers an hour, three hours, tomorrow morning and a week', () => {
    const at = laterTimes(new Date(2026, 11, 31, 22, 15));
    expect(at.hour).toEqual(new Date(2026, 11, 31, 23, 15));
    expect(at.three).toEqual(new Date(2027, 0, 1, 1, 15));
    expect(at.tomorrow).toEqual(new Date(2027, 0, 1, 9, 0));
    expect(at.week).toEqual(new Date(2027, 0, 7, 9, 0));
  });

  it('takes a day and time of one’s own, refuses one that passed, and says why the server would not', async () => {
    const onPick = jest.fn<Promise<void>, [string]>(() => Promise.reject(new Error('Join this channel first.')));
    const onClose = jest.fn();
    render(<SendLaterDialog onPick={onPick} onClose={onClose} />);
    // The day is picked in a calendar, which reports through a hidden field.
    const day = document.querySelector('input[type="date"]') as HTMLInputElement;
    fireEvent.change(day, { target: { value: '2020-01-01' } });
    await userEvent.click(screen.getByRole('button', { name: 'Send it then' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Choose a later time.');
    expect(onPick).not.toHaveBeenCalled();

    const next = new Date().getFullYear() + 1;
    fireEvent.change(day, { target: { value: `${next}-03-02` } });
    act(() => screen.getByLabelText('Time').focus());
    await userEvent.keyboard('15:30');
    await userEvent.click(screen.getByRole('button', { name: 'Send it then' }));
    expect(onPick).toHaveBeenCalledWith(new Date(next, 2, 2, 15, 30).toISOString().replace('.000', ''));
    expect(await screen.findByRole('alert')).toHaveTextContent('Join this channel first.');
    expect(onClose).not.toHaveBeenCalled();
  });
});

describe('the Later view', () => {
  const place = { id: 4, type: 'group', title: 'Ovens' };
  const all: ChatLater = {
    reminders: [],
    saved: [],
    scheduled: [
      { id: 3, chat_id: 4, thread_root: null, body: 'Good morning', files: 0, send_at: '2027-01-01T06:00:00Z', not_sent: null, chat: place },
      { id: 2, chat_id: 4, thread_root: 30, body: 'The van is here', files: 1, send_at: '2026-12-01T06:00:00Z', not_sent: 'This channel is archived.', chat: place },
    ],
    drafts: [{ ...kept(4, 'I will '), chat: place }],
  };
  const api = {
    later: jest.fn(() => Promise.resolve(all)),
    cancelScheduled: jest.fn(() => Promise.resolve()),
    sendScheduled: jest.fn(() => Promise.reject(new Error('This channel is archived.'))),
    draft: jest.fn(() => Promise.resolve()),
  };
  const show = (part: 'scheduled' | 'drafts', onOpen = jest.fn(), onChanged = jest.fn()) => {
    render(<LaterView api={api as unknown as ChatApi} myId={7} part={part} onOpen={onOpen} onBack={jest.fn()} onChanged={onChanged} />);
    return { onOpen, onChanged };
  };

  it('says why one was not sent, and deletes only after asking', async () => {
    const { onChanged } = show('scheduled');
    const [waits, failed] = await screen.findAllByRole('listitem');
    expect(within(waits).getByText('Goes out 2027-01-01T06:00:00Z')).toBeInTheDocument();
    expect(within(failed).getByText('Not sent')).toBeInTheDocument();
    expect(within(failed).getByText('This channel is archived.')).toBeInTheDocument();

    await userEvent.click(within(failed).getByRole('button', { name: 'Send now' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('This channel is archived.');
    expect(onChanged).not.toHaveBeenCalled();

    await userEvent.click(within(waits).getByRole('button', { name: 'Delete' }));
    expect(api.cancelScheduled).not.toHaveBeenCalled();
    await userEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(api.cancelScheduled).toHaveBeenCalledWith(3);
  });

  it('opens a draft where it was written, and deletes it on this device too', async () => {
    window.localStorage.setItem(KEY, JSON.stringify({ text: 'I will ', mentions: [], synced: true }));
    const { onOpen } = show('drafts');
    await userEvent.click(await screen.findByRole('button', { name: 'Carry on writing' }));
    expect(onOpen).toHaveBeenCalledWith({ chatId: 4 });
    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));
    await userEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(window.localStorage.getItem(KEY)).toBeNull());
    expect(api.draft).toHaveBeenCalledWith(4, null, { text: '', mentions: [] });
  });
});
