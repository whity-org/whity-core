'use client';

/**
 * Why a small administrator's page was refused: reporting keys, company stamps,
 * email domains, document templates and connected products (#3480). In the
 * reader's language when the server names a code; else the server's sentence.
 */

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

export type AdminRefusal = (answer: unknown, fallback: string, status?: number) => string;

export function useAdminRefusal(): AdminRefusal {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const details = (answer as { details?: Record<string, unknown> | null } | null | undefined)?.details ?? {};
      const max = typeof details.max === 'number' ? details.max : 0;
      const text = (value: unknown) => (typeof value === 'string' ? value : '');
      const name = (language ?? '').startsWith('ar') ? text(details.name_ar) || text(details.name) : text(details.name);
      const gone = t('admin.refused.gone', 'This is no longer here. Reload the page.');

      const words = {
        not_allowed: t('admin.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        rate_limited: t('admin.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
        text_long: t('admin.refused.textLong', 'This is too long. Use at most {max} characters.', { max }),
        role_gone: t('admin.refused.roleGone', 'This role isn’t in this workspace. Choose another one.'),

        // Reporting keys.
        feed_owner_only: t('admin.refused.feedOwnerOnly', 'Only an owner or an administrator can turn this on or off.'),
        key_name: t('admin.refused.keyName', 'Give the key a name, up to 120 characters.'),
        key_forever: t('admin.refused.keyForever', 'Only an owner or an administrator can make a key that never expires. Choose 90 days or a year.'),
        datasets_wrong: t('admin.refused.datasetsWrong', 'Choose at least one dataset, from those you can read.'),
        keys_many: t('admin.refused.keysMany', 'You can have up to {max} working keys. Revoke one you no longer use first.', { max }),
        key_gone: gone,

        // Company stamps.
        stamp_gone: gone,
        stamp_name: t('admin.refused.stampName', 'Give the stamp a name, up to 200 characters.'),
        stamp_legal_name: t('admin.refused.stampLegalName', 'Give the legal name the stamp stands for, up to 300 characters.'),
        image_needed: t('admin.refused.imageNeeded', 'Add the stamp’s image, a PNG or JPEG file.'),
        image_type: t('admin.refused.imageType', 'The stamp’s image must be a PNG or JPEG file.'),
        image_unreadable: t('admin.refused.imageUnreadable', 'The stamp’s image could not be read. Choose the file again.'),
        image_big: t('admin.refused.imageBig', 'The stamp’s image is too large. Use a file under 512 KB.'),
        image_size: t('admin.refused.imageSize', 'The stamp’s image must be between 32 and 4000 pixels on each side.'),
        holders_many: t('admin.refused.holdersMany', 'A stamp can have at most {max} holders. Use a role instead.', { max }),
        holder_gone: t('admin.refused.holderGone', 'Choose holders who are in this workspace.'),

        // Email domains.
        domain_wrong: t('admin.refused.domainWrong', 'Write the domain alone, such as example.com.'),
        domain_exists: t('admin.refused.domainExists', 'This domain is already in the list.'),
        domain_gone: gone,
        domain_unproven: t('admin.refused.domainUnproven', 'We couldn’t find the record that shows the domain is yours. Add the TXT record below, then try again.'),
        role_needed: t('admin.refused.roleNeeded', 'Choose a role.'),
        exceeds_your_access: t('admin.refused.exceedsYourAccess', 'This role has permissions you don’t have yourself. Choose another one, or ask an owner.'),

        // Document templates.
        template_gone: gone,
        publish_needed: t('admin.refused.publishNeeded', 'You need permission to publish documents for this. Ask an administrator.'),
        unit_gone: t('admin.refused.unitGone', 'This unit isn’t in this workspace. Choose another one.'),
        not_published: t('admin.refused.notPublished', 'This template isn’t published yet.'),
        numbering_wrong: t(
          'admin.refused.numberingWrong',
          'This format can’t be used. Write one short line with {seq} once, and only {year}, {month} or {seq} between braces.',
          { seq: '{SEQ}', year: '{YYYY}', month: '{MM}' }
        ),

        // Connected products.
        product_off: t('admin.refused.productOff', 'This product can’t be connected in this workspace. Turn its add-on on first.'),
        product_sign_in: t('admin.refused.productSignIn', 'The product didn’t accept the sign-in. Check it, or sign in again.'),
        product_rate_limited: t('admin.refused.productBusy', 'The other product is busy. Try again in a minute.'),
        product_temporary: t('admin.refused.productAway', 'The other product didn’t answer as it should. Try again in a minute.'),
        access_denied: t('admin.refused.accessDenied', 'The product didn’t give Whity access. Nothing was connected.'),
        sign_in_old: t('admin.refused.signInOld', 'This sign-in has run out or was already used. Start it again from Settings › Connections.'),
        connection_gone: gone,
        connection_ended: t('admin.refused.connectionEnded', 'This connection was disconnected. Connect the product again.'),
        connection_name: t('admin.refused.connectionName', 'Give it a name, up to 120 characters.'),
        connections_many: t('admin.refused.connectionsMany', 'A workspace can have up to {max} connections. Disconnect one you no longer use first.', { max }),
        account_connected: t('admin.refused.accountConnected', 'This workspace is already connected to that account.'),
        account_other:
          name === ''
            ? t('admin.refused.accountOther', 'That is another account. Sign in to the same one, or connect the other one separately.')
            : t('admin.refused.accountOtherNamed', 'That is another account. Sign in to {name}, or connect the other one separately.', { name }),
        nothing_to_accept: t('admin.refused.nothingToAccept', 'No first sync is waiting for you to accept it. Reload the page.'),
        not_working: t('admin.refused.notWorking', 'This connection isn’t working now. Reload the page to see how it is.'),
        not_paused: t('admin.refused.notPaused', 'This connection isn’t paused. Reload the page to see how it is.'),
        disconnect_first: t('admin.refused.disconnectFirst', 'Disconnect it first.'),
        record_settled: t('admin.refused.recordSettled', 'This record isn’t waiting any more. Reload the page.'),
        record_gone: t('admin.refused.recordGone', 'The other product doesn’t have that record any more.'),
        field_needed: t('admin.refused.fieldNeeded', 'Fill in “{name}”.', { name }),
        field_address: t('admin.refused.fieldAddress', '“{name}” must be an address that starts with https://.', { name }),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}

/** The same, for a raw response whose answer hasn't been read yet. */
export function useAdminResponseRefusal(): (response: Response, fallback: string) => Promise<string> {
  const refused = useAdminRefusal();
  return useCallback(
    async (response, fallback) => {
      const answer = (await response.json().catch(() => null)) as { error?: unknown; message?: unknown } | null;
      return refused(typeof answer?.error !== 'string' && typeof answer?.message === 'string' ? { ...answer, error: answer.message } : answer, fallback, response.status);
    },
    [refused]
  );
}
