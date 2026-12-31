'use client';

/**
 * The pictures people chose for themselves (WHIT-2301), for every `Avatar` of
 * the app. An Avatar says whose it is; the people of one screen are asked about
 * in one call, and again after a few minutes, so a colleague's new picture
 * shows up without a reload.
 */

import { createContext, useContext, useMemo, type ReactNode } from 'react';
import { PersonPictureProvider, type PersonPicture, type PersonPictureStore } from '@whity/ui/avatar';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';

/** The most the server answers about in one call. */
const AT_ONCE = 100;
const GATHER_MS = 30;
const FRESH_MS = 5 * 60_000;

/** What somebody chose, as the API says it: a pattern, the version of a photo, or neither. */
export interface ChosenPicture {
  seed: string | null;
  photo: string | null;
}

export class PeoplePictures implements PersonPictureStore {
  private readonly known = new Map<string, PersonPicture>();
  private readonly asked = new Map<string, number>();
  private readonly waiting = new Set<string>();
  private readonly watchers = new Set<() => void>();
  private timer: ReturnType<typeof setTimeout> | null = null;

  want = (personId: string) => {
    if (!/^\d{1,9}$/.test(personId) || Date.now() - (this.asked.get(personId) ?? -Infinity) < FRESH_MS) return;
    this.asked.set(personId, Date.now());
    this.waiting.add(personId);
    this.timer ??= setTimeout(() => void this.ask(), GATHER_MS);
  };

  get = (personId: string) => this.known.get(personId);

  subscribe = (changed: () => void) => {
    this.watchers.add(changed);
    return () => void this.watchers.delete(changed);
  };

  /** What the person just chose for themselves, or what the server says. */
  set(personId: string, chosen: ChosenPicture) {
    const src = chosen.photo === null ? null : `/api/v1/people/${personId}/picture?v=${encodeURIComponent(chosen.photo)}`;
    const before = this.known.get(personId);
    if ((before?.seed ?? null) === chosen.seed && (before?.src ?? null) === src) return;
    if (chosen.seed === null && src === null) this.known.delete(personId);
    else this.known.set(personId, { seed: chosen.seed, src });
    this.watchers.forEach((changed) => changed());
  }

  private async ask() {
    this.timer = null;
    const ids = [...this.waiting];
    this.waiting.clear();
    for (let i = 0; i < ids.length; i += AT_ONCE) {
      const some = ids.slice(i, i + AT_ONCE);
      try {
        const { data } = await api.GET('/api/v1/people/pictures', { params: { query: { ids: some.join(',') } } });
        if (!data) continue;
        const chose = new Map(data.data.map((one) => [String(one.id), one]));
        some.forEach((id) => this.set(id, chose.get(id) ?? { seed: null, photo: null }));
      } catch {
        // Everybody keeps the pattern of their id; the next screen asks again after a while.
      }
    }
  }
}

const Pictures = createContext<PeoplePictures | null>(null);

/** Inside the session's scope: another workspace or another person starts with an empty store. */
export function PeoplePicturesProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const me = user?.id ?? null;
  // Nobody is signed in on a public page, and a call would only be refused there.
  const store = useMemo(() => (me === null ? null : new PeoplePictures()), [me]);
  return (
    <Pictures.Provider value={store}>
      <PersonPictureProvider value={store}>{children}</PersonPictureProvider>
    </Pictures.Provider>
  );
}

export function usePeoplePictures(): PeoplePictures | null {
  return useContext(Pictures);
}
