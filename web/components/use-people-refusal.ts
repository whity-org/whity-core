'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { RefusedAnswer, refusedText } from '@/lib/refused-text';

type Say = (answer: unknown, fallback: string) => string;

/** Why a change to a person or a role was refused, in the reader’s language (#3480). */
export function usePeopleRefusal(): Say {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const details = (answer as { details?: { limit?: unknown } } | null | undefined)?.details ?? {};
      const words = {
        email_invalid: t('people.refused.emailInvalid', 'Enter a valid email address.'),
        email_taken: t('people.refused.emailTaken', 'This email address is already in use.'),
        email_own_only: t('people.refused.emailOwnOnly', 'Only this person can change the email address they joined with.'),
        email_unconfirmed_elsewhere: t('people.refused.emailUnconfirmedElsewhere', 'This email address is waiting to be confirmed on another account.'),
        already_here: t('people.refused.alreadyHere', 'This person is already in the workspace.'),
        already_staff: t('people.refused.alreadyStaff', 'This person is already staff here.'),
        password_short: t('people.refused.passwordShort', 'Choose a longer password, with at least {limit} characters.', { limit: String(details.limit ?? '') }),
        password_long: t('people.refused.passwordLong', 'That password is too long. Choose a shorter one.'),
        password_known: t('people.refused.passwordKnown', 'Many people use this password, or it was found in a data leak. Choose another one.'),
        other_sign_in: t('people.refused.otherSignIn', 'This person signs in through another service, so there is no password here to change.'),
        name_missing: t('people.refused.nameMissing', 'Enter a name.'),
        too_long: t('people.refused.tooLong', 'That text is too long. The most allowed is {limit} characters.', { limit: String(details.limit ?? '') }),
        person_gone: t('people.refused.personGone', 'This person is no longer in the workspace.'),
        role_gone: t('people.refused.roleGone', 'This role no longer exists. Choose another one.'),
        unit_gone: t('people.refused.unitGone', 'This unit isn’t in the workspace. Choose another one.'),
        workspace_gone: t('people.refused.workspaceGone', 'This workspace no longer exists. Choose another one.'),
        membership_gone: t('people.refused.membershipGone', 'This person no longer has that role here.'),
        membership_main: t('people.refused.membershipMain', 'This is the person’s main role. Change it on their page, or remove the person instead.'),
        role_name_taken: t('people.refused.roleNameTaken', 'There is already a role with this name. Choose another name.'),
        private_by_add_on: t('people.refused.privateByAddOn', 'The add-on that made this role keeps it private.'),
        private_by_person: t('people.refused.privateByPerson', 'Only a person can make a private role ordinary again.'),
        not_yours_to_change: t('people.refused.notYoursToChange', 'You don’t have permission to change this part of the role.'),
        exceeds_your_access: t('people.refused.exceedsYourAccess', 'This needs access you don’t have yourself. Ask somebody who has it.'),
        shared_profile: t('people.refused.sharedProfile', 'This person uses the same account elsewhere, so only they can change that.'),
        whole_account: t('people.refused.wholeAccount', 'Only whoever runs this Whity can turn off a whole account. Suspend this person here instead.'),
        switched_off_by_installation: t('people.refused.switchedOff', 'Whoever runs this Whity turned this account off, so only they can turn it on.'),
        add_on_refused: t('people.refused.addOnRefused', 'An add-on in this workspace doesn’t allow this.'),
        rate_limited: t('people.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
        is_owner: t('users.delete.isOwner', 'This person owns the workspace. Remove them as an owner in Settings › Owners first.'),
        seat_limit: t('users.makeStaff.seatLimit', 'All the staff places on your plan are taken. Move to a larger plan on Billing to add more.'),
        last_report_handler: t('users.lastReportHandler', 'This would leave nobody to handle reported messages, and private chats are on. First let somebody else handle them.'),
        last_people_manager: t('users.bulk.refused.lastManager', 'This would leave nobody able to manage people in the workspace.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}

/**
 * The same adapter, with its refusals in the reader’s language: the shared
 * screens show the message of the error they catch. It stays one object, so a
 * change of language does not load the page again.
 */
export function useAdapterInWords<T extends object>(adapter: T): T {
  const say = usePeopleRefusal();
  const latest = useRef<Say>(say);
  useEffect(() => {
    latest.current = say;
  }, [say]);

  const [worded] = useState<T>(
    () =>
      new Proxy(adapter, {
        get(target, key) {
          const own: unknown = Reflect.get(target, key);
          if (typeof own !== 'function') return own;
          return async (...args: unknown[]): Promise<unknown> => {
            try {
              return await own.apply(target, args);
            } catch (error) {
              if (error instanceof RefusedAnswer) throw new Error(latest.current(error.answer, error.message));
              throw error;
            }
          };
        },
      })
  );

  return worded;
}
