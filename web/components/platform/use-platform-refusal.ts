'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { PlatformRequestError, percentText } from '@/lib/platform/api';
import { refusedText } from '@/lib/refused-text';

/** These read better than the server's sentence, so English readers get them too. */
const OURS = ['wrong_status', 'terms_changed', 'nothing_to_pay', 'already_paid', 'not_sold', 'text_empty', 'text_long'];

/** Why a platform, a vendor or an application refused something, in the reader's language (#3480). */
export function usePlatformErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (error: unknown) => {
      const failed = t('marketplace.error.failed', 'That didn’t work. Try again.');
      if (!(error instanceof PlatformRequestError)) return failed;
      // A server that broke says nothing useful; one that gives a code does.
      if (error.status >= 500 && error.code === null) return failed;

      const details = (error.body as { details?: Record<string, unknown> | null } | null | undefined)?.details ?? {};
      const number = (value: unknown) => (typeof value === 'number' ? value : 0);
      const max = number(details.max);
      // A percentage is kept in hundredths and an amount in the smallest unit, which nobody types.
      const limit = (value: unknown) => (details.unit === 'percent' ? `${percentText(number(value))}%` : String(number(value)));
      const amount = t('marketplace.error.amount', 'That amount can’t be used. Type another one.');
      const money = details.unit === 'money';

      const words: Record<string, string> = {
        not_allowed: t('marketplace.error.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        rate_limited: t('marketplace.error.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
        wrong_status: t('marketplace.error.changed', 'This has just changed. Reload the page to see how it is now.'),
        text_empty: t('marketplace.error.textEmpty', 'Write something here first.'),
        text_long: t('marketplace.error.textLong', 'This is too long. Use at most {max} characters.', { max }),

        // The same words whether a platform is closed, paused or was never there.
        platform_gone: t('marketplace.error.platformGone', 'There is no platform open here.'),
        invitation_gone: t('marketplace.error.invitationGone', 'This invitation isn’t here any more. Reload the page.'),
        vendor_gone: t('marketplace.error.vendorGone', 'This vendor isn’t here any more. Reload the page.'),
        plan_gone: t('marketplace.error.planGone', 'This plan isn’t on offer any more. Choose another one.'),
        category_gone: t('marketplace.error.categoryGone', 'This category isn’t here any more. Reload the page.'),
        report_gone: t('marketplace.error.reportGone', 'This report isn’t here any more. Choose another one.'),
        rule_gone: t('marketplace.error.ruleGone', 'This rule isn’t here any more. Reload the page.'),

        // Joining.
        terms_changed: t('marketplace.error.terms', 'The platform has changed what it offers. Read the invitation again.'),
        not_open: t('marketplace.error.notOpen', 'This platform isn’t taking new vendors now.'),
        invited: t('marketplace.error.invited', 'This platform has invited your workspace. Accept the invitation instead.'),
        already_vendor:
          details.here === true
            ? t('marketplace.error.alreadyHere', 'This workspace is already on the platform, or has applied to it.')
            : t('marketplace.whyNot.already', 'Your workspace is on a platform already, or has applied to one. It can be on one at a time.'),
        form_needed: t('marketplace.error.formNeeded', 'Fill in this platform’s form to apply.'),
        answers_long: t('marketplace.error.answersLong', 'Your answers are too long. Shorten them, then send again.'),
        answer_needed: t('marketplace.error.answerNeeded', 'Answer this one.'),
        number_wrong: t('marketplace.error.numberWrong', 'Type a number, using digits only.'),
        choice_wrong: t('marketplace.error.choiceWrong', 'Choose one of the choices shown.'),
        no_file: t('marketplace.error.noFile', 'This platform doesn’t ask for a file.'),
        upload_big: t('marketplace.error.uploadBig', 'That file is too large. Choose a smaller one.'),

        // Paying.
        nothing_to_pay: t('marketplace.error.nothingToPay', 'There is nothing to pay for now.'),
        already_paid: t('marketplace.error.alreadyPaid', 'This plan is paid for already.'),
        not_sold: t('marketplace.error.notSold', 'This platform can’t take payments yet. Ask the platform how to pay.'),
        payment_failed: t('marketplace.error.paymentFailed', 'The payment could not be started. Try again.'),
        payments_away: t('marketplace.error.paymentsAway', 'Payments can’t be reached right now. Try again in a few minutes.'),

        // Running a platform.
        exists: t('marketplace.error.exists', 'This workspace already has a platform.'),
        name_link: t('marketplace.error.nameLink', 'A name can’t have a web address in it.'),
        form_gone: t('marketplace.error.formGone', 'Choose one of this workspace’s published forms.'),
        currency_wrong: t('marketplace.error.currencyWrong', 'Write the currency’s three letters, such as USD or JOD.'),
        currency_fixed: t('marketplace.error.currencyFixed', 'The currency can’t change once the platform has plans, because their prices are in it.'),
        handle_needed: t('marketplace.invite.needHandle', 'Write the workspace’s @handle.'),
        handle_gone: t('marketplace.error.handleGone', 'No workspace has this @handle.'),
        reason_needed: t('marketplace.error.reasonNeeded', 'Say why in a few words. The vendor reads it.'),
        percent_wrong: t('marketplace.badPercent', 'A commission is a percentage from 0 to 100, such as 12.5.'),
        commission_denied: t('marketplace.error.commissionDenied', 'You can’t change a vendor’s commission here. Ask someone who may set the platform’s rules.'),
        in_use:
          details.by === 'categories'
            ? t('marketplace.error.inUseCategories', 'There are categories under this one. Move or delete them first.')
            : details.by === 'plan'
              ? t('marketplace.error.inUsePlan', 'Vendors are on this plan, so its price stays. Archive it and make a new one instead.')
              : t('marketplace.error.inUseVendors', 'Vendors are in this category. Move them to another one first.'),
        key_taken: t('marketplace.error.keyTaken', 'Another one already has this short name. Choose a different one.'),
        categories_many: t('marketplace.error.categoriesMany', 'A platform can have up to {max} categories.', { max }),
        categories_chosen: t('marketplace.error.categoriesChosen', 'Choose up to {max} categories.', { max }),
        plans_many: t('marketplace.error.plansMany', 'A platform can have up to {max} plans.', { max }),
        parent_inside: t('marketplace.error.parentInside', 'A category can’t be under itself.'),
        too_deep: t('marketplace.error.tooDeep', 'Categories can go {max} levels deep at most.', { max }),
        price_wrong: amount,
        limit_wrong: t('marketplace.plan.badLimit', 'A limit is a whole number, or empty for none.'),

        // Its rules and reports.
        value_low: money ? amount : t('marketplace.error.valueLow', 'This can’t be less than {min}.', { min: limit(details.min) }),
        value_high: money ? amount : t('marketplace.error.valueHigh', 'This can’t be more than {max}.', { max: limit(details.max) }),
        from_past: t('marketplace.error.fromPast', 'A rule can’t start in the past. What was sold then keeps its terms.'),
        from_far: t('marketplace.error.fromFar', 'A rule can start at most a year from now.'),
        day_wrong: t('marketplace.error.dayWrong', 'Choose a full date.'),
        period_wrong: t('marketplace.error.periodWrong', 'Choose up to two years. The first day can’t be after the last.'),
        report_failed: t('marketplace.error.reportFailed', 'This report could not be made. Try again.'),
      };
      if (error.code !== null && OURS.includes(error.code)) return words[error.code] ?? failed;
      return refusedText(error.body, language, words, failed, error.status);
    },
    [language, t]
  );
}
