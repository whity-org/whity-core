'use client';

/**
 * How long a named job takes, for a comparison of two looks (WHIT-1819, SDK
 * 1.259). The server keeps the time and only totals; outside a comparison
 * nothing is sent. Measuring never gets in the way of the work.
 */
import { api } from '@/lib/api/client';

export interface Job {
  done: () => void;
}

const NOTHING: Job = { done: () => undefined };

export function startJob(compared: boolean, name: string): Job {
  if (!compared) return NOTHING;
  const token = send({ event: 'start', job: name });
  let ended = false;
  return {
    done: () => {
      if (ended) return;
      ended = true;
      void token.then((kept) => (kept ? send({ event: 'finish', token: kept }) : null));
    },
  };
}

type Event = { event: 'start'; job: string } | { event: 'finish'; token: string } | { event: 'error' };

export async function send(event: Event): Promise<string | null> {
  try {
    const { data } = await api.POST('/api/v1/me/look/events', { body: event, keepalive: true });
    return data?.data.token ?? null;
  } catch {
    return null;
  }
}
