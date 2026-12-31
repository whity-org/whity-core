export interface LaterChoice {
  key: 'evening' | 'tomorrow' | 'week';
  until: Date;
}

/** When a question put off comes back, in the person's own time: 19:00 today, 08:00 tomorrow or a week on. */
export function laterChoices(now: Date): LaterChoice[] {
  const at = (days: number, hour: number) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + days, hour);
  return [
    // Less than an hour away is not later.
    ...(now.getHours() < 18 ? [{ key: 'evening' as const, until: at(0, 19) }] : []),
    { key: 'tomorrow', until: at(1, 8) },
    { key: 'week', until: at(7, 8) },
  ];
}
