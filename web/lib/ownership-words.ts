'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why an ownership change was refused (WHIT-1170), in the reader's language (#3480). */
export function useOwnershipRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const words = {
        not_allowed: t('owners.error.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        not_owner: t('owners.error.notOwner', 'Only an owner can do this.'),
        not_member: t('owners.error.notMember', 'That person isn’t an active member of this workspace.'),
        already_owner: t('owners.error.alreadyOwner', 'That person already owns this workspace.'),
        self: t('owners.error.self', 'You already own this workspace.'),
        offer_pending: t('owners.error.pending', 'That person already has an offer waiting.'),
        not_found: t('owners.error.notFound', 'That isn’t here any more. Load the page again.'),
        not_open: t('owners.error.notOpen', 'That offer is no longer open.'),
        expired: t('owners.error.expired', 'That offer has expired.'),
        last_owner: t('owners.error.lastOwner', 'A workspace always keeps at least one owner.'),
        last_admin: t('owners.error.lastAdmin', 'You are its only administrator. Make someone else an administrator first.'),
        person_required: t('owners.offer.choose', 'Choose a person.'),
        invalid: t('owners.error.invalid', 'Choose whether to hand the workspace over or to add an owner.'),
        system_tenant: t('owners.error.systemTenant', 'This workspace runs the installation, so it has no owners.'),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}
