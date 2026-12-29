'use client';

/**
 * Holds this tab's line for live updates open, and says the person is here
 * (design section 47 §4, WHIT-1495). Mounted once, in the app shell; it draws
 * nothing. Only a visible tab holds a line, so ten open tabs are one line.
 */

import { useEffect } from 'react';
import { useAuth } from '@/lib/auth-context';
import { useNavigation } from '@/lib/navigation-context';
import { apiFetch } from '@/lib/api/client';
import { chatApi, ChatError } from '@/components/chat/chat-api';
import { grouped, onNudge, receiveNudge, setActivePeople, setLiveConnected, setStatuses } from '@/lib/live-updates';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';

/** "I have Whity open", each minute; ChatService::ACTIVE_SECONDS outlasts two. */
const HERE_MS = 60_000;
/** A quick look at another tab does not drop the line. */
const HIDDEN_GRACE_MS = 20_000;
/** Waits between tries while there is no line. */
const RETRY_MS = [2_000, 5_000, 15_000, 60_000];
/** The sidebar's counts follow new messages, at most this often. */
const COUNTS_MS = 5_000;

export function LiveUpdates() {
  const { user } = useAuth();
  const who = user ? `${user.id}@${user.tenant_id ?? ''}` : null;

  // The menu holds Chat only for people with team chat, so for anybody else nothing is asked (WHIT-2173).
  // Where the operator hid it, the menu can't tell, and the server says.
  const { items, isLoading, isHidden } = useNavigation();
  const chats = !isLoading && (items.some((item) => item.href === '/chat') || isHidden('/chat'));

  useEffect(() => {
    if (who === null || !chats || typeof EventSource === 'undefined') return undefined;
    const api = chatApi(apiFetch);
    let stopped = false;
    let source: EventSource | null = null;
    let opening = false;
    let tries = 0;
    let retry = 0;
    let grace = 0;
    const visible = () => document.visibilityState === 'visible';

    const close = () => {
      source?.close();
      source = null;
      setLiveConnected(false);
    };

    // Also how a session whose access token ran out is renewed before the line
    // asks for its own. False: this person has no team chat, so no line either.
    const here = async (): Promise<boolean> => {
      try {
        const { active, statuses } = await api.here();
        if (!stopped) {
          setActivePeople(active);
          setStatuses(statuses ?? []);
        }
        return true;
      } catch (e) {
        if (e instanceof ChatError && e.status === 403) stopped = true;
        return false;
      }
    };

    const again = () => {
      if (stopped || !visible()) return;
      window.clearTimeout(retry);
      const wait = RETRY_MS[Math.min(tries, RETRY_MS.length - 1)];
      tries += 1;
      // Spread out, so a restarted server is not met by everyone at once.
      retry = window.setTimeout(() => void open(), wait * (0.5 + Math.random()));
    };

    const open = async () => {
      if (stopped || opening || source !== null || !visible()) return;
      opening = true;
      const ok = await here();
      opening = false;
      if (stopped || source !== null || !visible()) return;
      if (!ok) {
        again();
        return;
      }
      const line = new EventSource('/api/live-updates');
      source = line;
      line.onopen = () => {
        tries = 0;
        setLiveConnected(true);
      };
      line.onmessage = (e) => receiveNudge(String(e.data));
      // The line also ends on purpose every few minutes, when its token does.
      line.onerror = () => {
        if (source !== line) return;
        close();
        again();
      };
    };

    const onVisible = () => {
      window.clearTimeout(grace);
      if (visible()) {
        if (source === null) {
          tries = 0;
          window.clearTimeout(retry);
          void open();
        }
      } else {
        window.clearTimeout(retry);
        grace = window.setTimeout(close, HIDDEN_GRACE_MS);
      }
    };

    void open();
    const beat = window.setInterval(() => {
      if (visible() && source !== null && !stopped) void here();
    }, HERE_MS);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('online', onVisible);

    const counts = grouped(() => window.dispatchEvent(new Event(WAITING_CHANGED_EVENT)), COUNTS_MS);
    const offNudge = onNudge((n) => {
      if (n !== null && n.kind !== 'typing') counts.run();
    });

    return () => {
      stopped = true;
      window.clearTimeout(retry);
      window.clearTimeout(grace);
      window.clearInterval(beat);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('online', onVisible);
      offNudge();
      counts.cancel();
      close();
      setActivePeople([]);
      setStatuses([]);
    };
  }, [who, chats]);

  return null;
}
