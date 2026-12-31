/**
 * What somebody chose so far on a list an AI app asks for (WHIT-2294), kept on
 * this device so they can stop halfway. Numbers and check values only, never
 * what an item says. Each choice belongs to one person, one request and the item
 * as it was read: when the item changed since, the choice is dropped and said.
 */

const PREFIX = 'whity:list-review:';
/** Requests remembered for one person; the oldest go first. */
const MOST = 20;

export interface ItemChoice {
  /** Null while it was only opened. */
  keep: boolean | null;
  /** The person had all of it on their screen. */
  opened: boolean;
  /** The server's value for the item as it was read; empty when it could not say. */
  fingerprint: string;
}

/** By the item's number. */
export type ListChoices = Record<number, ItemChoice>;

type Saved = { id: number; choices: ListChoices }[];

function isChoice(value: unknown): value is ItemChoice {
  const one = value as Partial<ItemChoice> | null;
  return one !== null && typeof one === 'object' && (one.keep === null || typeof one.keep === 'boolean') && typeof one.opened === 'boolean' && typeof one.fingerprint === 'string';
}

function readAll(profileId: number): Saved {
  try {
    const saved: unknown = JSON.parse(window.localStorage.getItem(PREFIX + profileId) ?? '[]');
    return Array.isArray(saved) ? saved.filter((one) => typeof one?.id === 'number' && one.choices !== null && typeof one.choices === 'object') : [];
  } catch {
    // Storage off or unreadable: nothing was chosen yet.
    return [];
  }
}

export function readChoices(profileId: number, proposalId: number): ListChoices {
  const found = readAll(profileId).find((one) => one.id === proposalId)?.choices ?? {};
  return Object.fromEntries(Object.entries(found).filter(([, choice]) => isChoice(choice)));
}

/** An empty set of choices forgets the request. */
export function keepChoices(profileId: number, proposalId: number, choices: ListChoices): void {
  const others = readAll(profileId).filter((one) => one.id !== proposalId);
  const all = Object.keys(choices).length === 0 ? others : [...others, { id: proposalId, choices }].slice(-MOST);
  try {
    if (all.length === 0) window.localStorage.removeItem(PREFIX + profileId);
    else window.localStorage.setItem(PREFIX + profileId, JSON.stringify(all));
  } catch {
    // Storage off or full: the choices still work until the page closes.
  }
}

/** Signing out on a shared device leaves nothing behind. */
export function forgetListChoices(): void {
  try {
    for (const key of Object.keys(window.localStorage)) {
      if (key.startsWith(PREFIX)) window.localStorage.removeItem(key);
    }
  } catch {
    // Storage off: there is nothing to forget.
  }
}

/** The choices that still stand, and the items whose choice went because they changed. */
export function stillStanding(choices: ListChoices, now: ReadonlyMap<number, string | null>): { choices: ListChoices; changed: number[] } {
  const standing: ListChoices = {};
  const changed: number[] = [];
  for (const [key, choice] of Object.entries(choices)) {
    const item = Number(key);
    if ((now.get(item) ?? '') === choice.fingerprint) standing[item] = choice;
    else changed.push(item);
  }
  return { choices: standing, changed };
}
