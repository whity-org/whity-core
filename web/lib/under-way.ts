/** Started and not finished: the only time a phone's card shows how far something is. */
export function underWay(percent: number | null | undefined): boolean {
  const value = Math.round(percent ?? 0);
  return value > 0 && value < 100;
}
