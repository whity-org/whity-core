'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a change to your own email addresses or password was refused, in the reader’s language (#3480). */
export function useAccountRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('auth');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const details = (answer as { details?: { limit?: unknown } } | null | undefined)?.details ?? {};
      const words = {
        email_invalid: t('account.refused.emailInvalid', 'Enter a valid email address.'),
        email_taken: t('account.refused.emailTaken', 'This email address is already in use.'),
        email_yours: t('account.refused.emailYours', 'That address is already confirmed. Make it your main address under Email addresses.'),
        email_confirmed: t('account.refused.emailConfirmed', 'This address is already confirmed.'),
        email_unconfirmed: t('account.refused.emailUnconfirmed', 'Confirm this address first. Open the link we sent to it.'),
        email_only: t('account.refused.emailOnly', 'This is your only email address, so it can’t be removed.'),
        email_primary: t('account.refused.emailPrimary', 'This is your main address. Make another address the main one first.'),
        email_managed: t('account.refused.emailManaged', 'This address comes from your Whity ID. Remove it there.'),
        email_gone: t('account.refused.emailGone', 'This address is no longer on your account. Reload the page.'),
        too_many_emails: t('account.refused.tooManyEmails', 'You have {limit} email addresses, which is the most allowed. Remove one first.', { limit: String(details.limit ?? '') }),
        no_changes: t('account.refused.noChanges', 'Nothing was changed.'),
        sign_in_only: t('account.refused.signInOnly', 'This is your only way to sign in. Ask an administrator to set a password for you first.'),
        sign_in_last_link: t('account.refused.signInLastLink', 'This is your only way to sign in here. Link another account before you remove this one.'),
        sign_in_gone: t('account.refused.signInGone', 'This account isn’t linked any more. Reload the page.'),
        no_password_here: t('account.refused.noPasswordHere', 'You sign in through another service, so there is no password here to change. Change it with that service.'),
        password_wrong: t('account.refused.passwordWrong', 'That is not your current password.'),
        password_short: t('account.refused.passwordShort', 'Choose a longer password, with at least {limit} characters.', { limit: String(details.limit ?? '') }),
        password_long: t('account.refused.passwordLong', 'That password is too long. Choose a shorter one.'),
        password_known: t('account.refused.passwordKnown', 'Many people use this password, or it was found in a data leak. Choose another one.'),
        password_sign_in_off: t('account.refused.passwordSignInOff', 'Passwords are turned off here. Change your email address and password with the service you sign in with.'),
        workspace_sign_in: t('account.refused.workspaceSignIn', 'You signed in through this workspace’s own sign-in, so your account can’t be changed here. Sign in another way first.'),
        throttled: t('account.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
        rate_limited: t('account.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
