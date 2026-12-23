'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { chatErrorText } from '@/components/chat/chat-api';
import { useLivePoll } from '@/lib/live-updates';
import type { PrivateChatApi, PrivateContacts, PrivateLists, PrivateRow } from './private-chat-api';

/** How often the list asks again while no live update says so. */
const LIST_MS = 30_000;
const LIST_LIVE_MS = 60_000;

const OURS: PrivateLists['labels'] = { section: null, people: null };
const NOBODY: PrivateContacts = { staff: [], lists: [] };

export interface PrivateChats {
  /** Groups and one to one chats, the last one written in first; null while loading. */
  rows: PrivateRow[] | null;
  /** The lists this person could make a group from. */
  lists: PrivateLists['lists'];
  contacts: PrivateContacts;
  /** A plugin's own headings, null for Whity's words. */
  labels: PrivateLists['labels'];
  error: string | null;
  /** Whether private chats have anything to do with this person. */
  any: boolean;
  unread: number;
  reload: () => Promise<void>;
  seen: (id: number) => void;
}

/** The private chats of whoever looks, kept up to date. */
export function usePrivateChats(api: PrivateChatApi): PrivateChats {
  const [rows, setRows] = useState<PrivateRow[] | null>(null);
  const [lists, setLists] = useState<PrivateLists['lists']>([]);
  const [labels, setLabels] = useState(OURS);
  const [contacts, setContacts] = useState(NOBODY);
  const [error, setError] = useState<string | null>(null);
  const alive = useRef(true);
  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
    };
  }, []);

  const reload = useCallback(async () => {
    try {
      const mine = await api.lists();
      // Off in this workspace: nothing more to ask.
      const directs = mine.on ? await api.directs() : [];
      if (!alive.current) return;
      setRows([...mine.groups, ...directs].sort((a, b) => b.last_message_at.localeCompare(a.last_message_at)));
      setLists(mine.lists ?? []);
      setLabels(mine.labels ?? OURS);
      setError(null);
    } catch (e) {
      if (alive.current) setError(chatErrorText(e, ''));
    }
  }, [api]);

  useEffect(() => {
    // The server's answer sets the state, once it is here.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void reload();
    api.contacts().then(
      (all) => alive.current && setContacts({ staff: all?.staff ?? [], lists: all?.lists ?? [] }),
      // The chats still open; only who else to write to is missing.
      () => undefined
    );
  }, [api, reload]);
  useLivePoll(() => void reload(), { every: LIST_MS, everyLive: LIST_LIVE_MS, gap: 2000, wants: (n) => n.kind === 'message' });

  const seen = useCallback((id: number) => setRows((all) => all?.map((r) => (r.id === id && r.unread > 0 ? { ...r, unread: 0 } : r)) ?? all), []);

  return {
    rows,
    lists,
    contacts,
    labels,
    error,
    any: (rows ?? []).length + lists.length + contacts.staff.length + contacts.lists.length > 0,
    unread: (rows ?? []).filter((r) => r.unread > 0).length,
    reload,
    seen,
  };
}
