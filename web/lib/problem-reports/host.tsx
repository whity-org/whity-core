'use client';

/**
 * The address of this installation, as a person knows it (WHIT-2180). "The
 * people who run {host}" says who reads a report that is passed on, on
 * Whity's own site and on a customer's alike.
 */

import { useSyncExternalStore, type ReactNode } from 'react';

const never = () => () => {};

export function useHost(): string {
  return useSyncExternalStore(never, () => window.location.host, () => '');
}

/** Around the host in a sentence: left to right, and never broken from its words. */
export function Host({ children }: { children?: ReactNode }) {
  return <bdi dir="ltr">{children}</bdi>;
}
