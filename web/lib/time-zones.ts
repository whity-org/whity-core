/** The named time zones a person can choose from. */
export function zoneNames(): string[] {
  const supported = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] }).supportedValuesOf;
  if (typeof supported === 'function') {
    try {
      return supported('timeZone');
    } catch {
      // The short list below.
    }
  }
  return ['UTC', 'Asia/Amman', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'Australia/Sydney'];
}
