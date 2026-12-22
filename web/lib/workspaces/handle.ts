'use client';

import { useTranslation } from '@whity/features/i18n';

/**
 * The @handle's shape (design section 36, HD.1): a–z, 0–9 and single dashes,
 * 3 to 30 characters, starting with a letter. The server checks it again, with
 * the reserved words, availability and the 30-day rule.
 */
export const HANDLE_PATTERN = /^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){2,29}$/;

/** What a person typed, as a handle: trimmed, lower case, without a leading @. */
export function normalizeHandle(typed: string): string {
  return typed.trim().toLowerCase().replace(/^@+/, '');
}

/** The server's `handle_*` refusal codes in plain words (section 36, HD.2). */
export function useHandleProblem(): (code: string) => string | null {
  const t = useTranslation('admin');
  return (code) => {
    switch (code) {
      case 'handle_too_short':
        return t('tenants.record.handle.tooShort', 'A handle needs at least 3 characters.');
      case 'handle_too_long':
        return t('tenants.record.handle.tooLong', 'A handle can have at most 30 characters.');
      case 'handle_characters':
        return t('tenants.record.handle.characters', 'Use only Latin letters (a to z), numbers and dashes.');
      case 'handle_start':
        return t('tenants.record.handle.start', 'Start the handle with a letter.');
      case 'handle_end':
        return t('tenants.record.handle.end', 'End the handle with a letter or a number.');
      case 'handle_double_dash':
        return t('tenants.record.handle.doubleDash', 'Use one dash at a time.');
      case 'handle_generated':
        return t('tenants.record.handle.generated', 'Handles that start with "ws-" are made by {product}. Try another.');
      case 'handle_reserved':
        return t('tenants.record.handle.reserved', "That handle is kept for Whity's own pages. Try another.");
      case 'handle_taken':
        return t('tenants.record.handle.taken', 'Another workspace already uses that handle.');
      case 'handle_held':
        return t(
          'tenants.record.handle.held',
          'Another workspace used that handle until recently. It becomes free after 90 days.'
        );
      case 'handle_too_soon':
        return t('tenants.record.handle.tooSoon', 'You can change the handle once every 30 days.');
      case 'handle_owner_only':
        return t('tenants.record.handle.ownerOnly', "Only an owner can change the workspace's handle.");
      default:
        return null;
    }
  };
}
