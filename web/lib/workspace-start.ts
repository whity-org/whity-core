import { deviceTimeZone } from '@whity/features/datetime';

/**
 * What a new workspace starts from: the clock and the money of where the
 * person setting it up is. Without this it kept UTC and US dollars, so a salon
 * in Amman that opens at 10:00 offered its first booking at 13:00, in dollars.
 */
const CURRENCY_BY_ZONE: Readonly<Record<string, string>> = {
  'Asia/Amman': 'JOD',
  'Asia/Riyadh': 'SAR',
  'Asia/Dubai': 'AED',
  'Asia/Kuwait': 'KWD',
  'Asia/Qatar': 'QAR',
  'Asia/Bahrain': 'BHD',
  'Asia/Muscat': 'OMR',
  'Africa/Cairo': 'EGP',
  'Europe/Istanbul': 'TRY',
  'Europe/London': 'GBP',
  'Europe/Berlin': 'EUR',
  'Europe/Paris': 'EUR',
  'Europe/Madrid': 'EUR',
  'Europe/Rome': 'EUR',
  'Europe/Amsterdam': 'EUR',
  'Europe/Brussels': 'EUR',
  'Europe/Vienna': 'EUR',
};

/** This device's IANA time zone, or null when it can't say or says UTC, as an unset one does. */
export function startTimeZone(): string | null {
  const zone = deviceTimeZone();
  return zone !== null && zone.includes('/') && !zone.startsWith('Etc/') ? zone : null;
}

/** The currencies to choose from, the likeliest first: the place's own, then the workspace's. */
export function startCurrencies(zone: string | null, current: string): string[] {
  return [...new Set([(zone && CURRENCY_BY_ZONE[zone]) || current, current, 'USD'])];
}
