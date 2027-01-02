/**
 * Why a setting could not be saved, in the reader's language (#3480).
 *
 * A refused save answers with one English sentence per setting, and under
 * `details.reasons` a fixed code for each (`SettingWhy` on the server). Other
 * refusals carry one `details.code`. English readers keep the server's words.
 */
import { useCallback } from 'react';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';
import { fieldDetails, fieldMeta, generalFieldLabels } from './settings-shared';

interface Reason {
  code?: unknown;
  min?: unknown;
  max?: unknown;
  name?: unknown;
}

const number = (value: unknown): number => (typeof value === 'number' ? value : 0);

/** The words for why one setting's value was refused. */
function reasonWords(t: TranslateFn, reason: Reason): Readonly<Record<string, string>> {
  const min = number(reason.min);
  const max = number(reason.max);
  const name = String(reason.name ?? '');
  return {
    hours_list: t('settings.refused.hoursList', 'Write hours from 1 to 168, with a comma between them.'),
    hour_twice: t('settings.refused.hourTwice', 'The same hour is there twice. Remove one.'),
    out_of_range: t('settings.refused.outOfRange', 'Write a whole number from {min} to {max}.', { min, max }),
    too_long: t('settings.refused.tooLong', 'This is too long. Write {n} characters or fewer.', { n: max }),
    percent_high: t('settings.refused.percentHigh', 'This can’t be more than {max}%.', { max }),
    percent_wrong: t('settings.refused.percentWrong', 'Write the percentage as a number, 0 or more.'),
    retry_days: t('settings.refused.retryDays', 'Write whole days from 1 to 365, with a comma between them and no day twice.'),
    too_low: t('settings.refused.tooLow', 'This can’t be less than {min}.', { min }),
    too_high: t('settings.refused.tooHigh', 'This can’t be more than {max}.', { max }),
    whole_number: t('settings.refused.wholeNumber', 'Write a whole number.'),
    choose_one: t('settings.refused.chooseOne', 'Choose one of the choices shown.'),
    email_wrong: t('settings.refused.email', 'This is not a full email address.'),
    colour_wrong: t('settings.refused.colour', 'Write the colour as # and six letters or digits, such as #2B6CD2.'),
    value_missing: t('settings.refused.missing', 'This can’t be empty.'),
    timezone_wrong: t('settings.refused.timezone', 'Choose a time zone from the list.'),
    language_wrong: t('settings.refused.language', 'Write a language code, such as ar or en-US.'),
    date_time_wrong: t('settings.refused.dateTime', 'Choose a full date and time.'),
    currency_wrong: t('settings.refused.currency', 'Write a currency code of three letters, such as JOD.'),
    sequence_missing: t('settings.refused.sequence', 'The format needs {tag}, or every invoice would have the same number.', { tag: '{SEQ}' }),
    path_or_address: t('settings.refused.pathOrAddress', 'Write a page of this site that starts with /, or an address that starts with https://.'),
    path_wrong: t('settings.refused.path', 'Write a page of this site that starts with /, such as /dashboard.'),
    address_wrong: t('settings.refused.address', 'Write a full address that starts with https://.'),
    handles_list: t('settings.refused.handles', 'Write one name on each line, with letters a to z, numbers and dashes only.'),
    dsn_wrong: t('settings.refused.dsn', 'This address can’t be used. Copy it again from Sentry.'),
    format_wrong: t('settings.refused.format', 'This is not written in the form this setting needs.'),
    provider_first: t('settings.refused.providerFirst', 'Turn on an identity provider for the whole server first. Without one, nobody could sign in.'),
    sso_first: t('settings.refused.ssoFirst', 'Turn on single sign-on first. While it is off, nobody could sign in with the identity provider.'),
    sign_in_once: t('settings.refused.signInOnce', 'Sign in once with the identity provider first, so you keep a way in.'),
    operators_unlinked: t(
      'settings.refused.operatorsUnlinked',
      'These people run this server and have no Whity ID linked, so they could not sign in: {names}. Each of them can link it in Settings › Security first.',
      { names: name }
    ),
    theme_changes: t('settings.refused.themeChanges', 'These changes to the theme can’t be used. Make them again in the theme’s settings.'),
    page_unknown: t('settings.refused.pageUnknown', '“{name}” is not the id of a page. Write ids such as calendar or settings.sso, with a comma between them.', { name }),
    name_wrong: t('settings.refused.nameWrong', '“{name}” can’t be used here. Check how it is written.', { name }),
    name_twice: t('settings.refused.nameTwice', 'The same name is there twice. Remove one.'),
    names_list: t('settings.refused.namesList', 'Write the names as they are on their own page, with a comma between them.'),
    weekdays_list: t('settings.refused.weekdays', 'Write the days in English with a comma between them, such as friday,saturday.'),
    role_missing: t('settings.refused.roleMissing', 'Choose at least one role.'),
    reminders_many: t('settings.refused.remindersMany', 'There can be at most three reminders. Remove one.'),
    too_many: t('settings.refused.tooMany', 'There are too many here. Keep {max} or fewer.', { max }),
    plan_key_wrong: t('settings.refused.planKey', 'This is not the key of a plan. Copy it from the plan’s page.'),
    workspace_wrong: t('settings.refused.workspace', 'Write the workspace’s short name, as it is in its address: small letters a to z, numbers and dashes.'),
    directory_wrong: t('settings.refused.directory', 'Write your directory ID from Microsoft, or common, organizations or consumers.'),
    domains_list: t('settings.refused.domains', 'Write each domain in small letters, such as example.com.'),
    text_long: t('settings.refused.textLong', 'This is too long. Make it shorter.'),
  };
}

type Said = Readonly<Record<string, string>>;

/** Each refused setting with why, for a form that shows it beside the field. */
export function useSettingErrors(): (answer: unknown) => Said {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer) => {
      const details = (answer as { details?: unknown } | null | undefined)?.details;
      const sentences = fieldDetails(details) ?? {};
      if (language === 'en') return sentences;
      const reasons = (details as { reasons?: Record<string, Reason> } | null | undefined)?.reasons ?? {};
      return Object.fromEntries(
        Object.entries(sentences).map(([key, sentence]) => {
          const reason = Object.hasOwn(reasons, key) ? reasons[key] : undefined;
          const words = reason ? reasonWords(t, reason) : {};
          return [key, typeof reason?.code === 'string' && Object.hasOwn(words, reason.code) ? (words[reason.code] ?? sentence) : sentence];
        })
      );
    },
    [language, t]
  );
}

export function useSettingsRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const errorsOf = useSettingErrors();

  return useCallback(
    (answer, fallback, status) => {
      const body = (answer ?? {}) as { details?: { code?: unknown; reason?: unknown; required?: unknown } | null };
      const errors = Object.entries(errorsOf(answer));
      const sentences = fieldDetails(body.details) ?? {};
      // One reason for the whole answer, not a list of refused settings.
      const one = [body.details?.code, body.details?.reason, body.details?.required].some((why) => typeof why === 'string');
      if (errors.length > 0 && !one) {
        if (language === 'en') return errors.map(([, sentence]) => sentence).join(' ');
        // The English sentences name their setting, so our own words do too.
        const names: Record<string, { label: string } | undefined> = fieldMeta(t);
        const general: Record<string, string | undefined> = generalFieldLabels(t);
        return errors
          .map(([key, sentence]) => {
            const name = general[key] ?? names[key]?.label;
            return name === undefined || sentence === sentences[key]
              ? sentence
              : t('settings.refused.named', '{setting}: {reason}', { setting: name, reason: sentence });
          })
          .join(' ');
      }

      const max = number((body.details as { max?: unknown } | null | undefined)?.max);
      const words = {
        ...reasonWords(t, { max }),
        not_allowed: t('settings.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        operator_only: t('settings.refused.operatorOnly', 'Only whoever runs this Whity installation can change this.'),

        // The customer area.
        not_customer_grade: t('settings.refused.notCustomerGrade', 'This page is only for people who work here, so customers can’t have it.'),
        screen_gone: t('settings.refused.screenGone', 'This page isn’t here any more. Load the page again.'),

        // Two-step sign-in rules.
        grace_days: t('settings.refused.graceDays', 'Write the days as a whole number, 0 or more.'),
        policy_exists: t('settings.refused.policyExists', 'There is already a rule for this choice. Change that one instead.'),
        policy_gone: t('settings.refused.policyGone', 'This rule isn’t here any more. Load the page again.'),
        unit_gone: t('settings.refused.unitGone', 'This unit isn’t in this workspace. Choose another one.'),
        person_gone: t('settings.refused.personGone', 'This person isn’t an active member of this workspace. Choose someone else.'),
        not_covered: t('settings.refused.notCovered', 'No rule here asks this person for two-step sign-in.'),
        set_up_already: t('settings.refused.setUpAlready', 'This person has already set up two-step sign-in.'),
        reminded_today: t('settings.security.remind.already', 'They were already reminded today.'),

        // Sending email.
        mail_not_set_up: t('settings.refused.mailNotSetUp', 'Email isn’t set up yet. Choose how to send it and fill in the mail server first.'),
        mail_password_missing: t('settings.refused.mailPasswordMissing', 'The test email wasn’t sent. Enter the password again, or remove the username if the server needs none.'),
        mail_unreachable: t('settings.refused.mailUnreachable', 'The test email wasn’t sent. The mail server can’t be reached. Check its address and port.'),
        mail_encryption: t('settings.refused.mailEncryption', 'The test email wasn’t sent. The secure connection failed. Use SSL with port 465, or TLS with port 587.'),
        mail_sign_in: t('settings.refused.mailSignIn', 'The test email wasn’t sent. The mail server refused the username or password.'),
        mail_address: t('settings.refused.mailAddress', 'The test email wasn’t sent. The mail server refused the sender’s or the recipient’s address.'),
        mail_address_characters: t('settings.refused.mailAddressCharacters', 'The test email wasn’t sent. The sender’s or the recipient’s address has a character that isn’t allowed.'),
        mail_connection_lost: t('settings.refused.mailConnectionLost', 'The test email wasn’t sent. The connection to the mail server was lost. Check its address, port and encryption.'),
        mail_rejected: t('settings.refused.mailRejected', 'The test email wasn’t sent. The mail server refused it.'),
        mail_oauth: t('settings.refused.mailOauth', 'The test email wasn’t sent. The connection to the mail account needs your attention: check it above.'),

        // Identity providers.
        provider_details_missing: t('settings.refused.providerDetails', 'Fill in the name, the client ID and the issuer.'),
        provider_address: t('settings.refused.providerAddress', 'The issuer and the discovery address must start with https://.'),
        provider_brand: t('settings.refused.providerBrand', 'Check the provider’s names and icon. A name must be short, and the icon’s address must start with https:// or /.'),
        provider_exists: t('settings.refused.providerExists', 'This provider is already set up here. Change that one instead.'),
        provider_gone: t('settings.refused.providerGone', 'This provider isn’t here any more. Load the page again.'),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [errorsOf, language, t]
  );
}
