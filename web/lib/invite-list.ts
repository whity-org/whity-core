import { z } from 'zod';

/** The most people one list may invite; the server refuses more. */
export const INVITE_LIST_MAX = 50;

export interface ListedPerson {
  /** In lower case, as the server keeps it. */
  email: string;
  /** What the list calls them, or ''. */
  name: string;
}

export interface InviteList {
  people: ListedPerson[];
  /** Written there, and not an address: shown, never dropped in silence. */
  notAddresses: string[];
  /** How many times an address came again. */
  repeated: number;
}

const isEmail = (text: string): boolean => z.string().email().max(255).safeParse(text).success;
const clean = (name: string): string => name.replace(/["“”]/g, '').replace(/\s+/g, ' ').replace(/^[\s,;،؛]+|[\s,;،؛]+$/g, '').slice(0, 100);

/**
 * The people in a pasted list. It reads one per line, commas and semicolons
 * (Arabic ones too), two columns of a sheet, and `Name <address>`.
 */
export function parseInviteList(text: string): InviteList {
  const people = new Map<string, ListedPerson>();
  const notAddresses: string[] = [];
  let repeated = 0;
  const add = (address: string, name: string) => {
    const email = address.trim().toLowerCase();
    if (!isEmail(email)) {
      notAddresses.push(address.trim());
    } else if (people.has(email)) {
      repeated += 1;
    } else {
      people.set(email, { email, name: clean(name) });
    }
  };

  for (const line of text.split(/[\r\n]+/)) {
    // `Name <address>` first: a name in it may hold a comma.
    const rest = line.replace(/("[^"]*"|[^<>,;،؛"]*)\s*<([^<>]*)>/g, (_, name: string, address: string) => {
      add(address, name);
      return ',';
    });
    for (const part of rest.split(/[,;،؛]+/)) {
      const words = part.trim().split(/\s+/).filter(Boolean);
      const addresses = words.filter((word) => word.includes('@'));
      if (addresses.length === 1) {
        add(addresses[0], words.filter((word) => word !== addresses[0]).join(' '));
      } else if (addresses.length > 1) {
        addresses.forEach((address) => add(address, ''));
        notAddresses.push(...words.filter((word) => !word.includes('@')));
      } else if (words.length > 0) {
        notAddresses.push(words.join(' '));
      }
    }
  }
  return { people: [...people.values()], notAddresses, repeated };
}

/** The addresses in a quick command, one per line, and the words that are none. */
export function addressesIn(text: string): { text: string; leftOut: string[] } {
  const words = text.split(/[\s,;،؛]+/).filter(Boolean);
  return {
    text: words.filter((word) => word.includes('@')).join('\n'),
    leftOut: words.filter((word) => !word.includes('@')),
  };
}
