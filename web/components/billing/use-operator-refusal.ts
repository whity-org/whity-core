'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/**
 * Why plans, prices, promotions, affiliates, payouts or cash payments refused,
 * in the reader’s language (#3480).
 *
 * Their `details` hold the field and its English sentence first, which is what an
 * English reader sees. The fixed code is `reason`, because a promotion and an
 * affiliate have a field called `code`; a cash payment’s closer code is `code`.
 */
export function useOperatorRefusal(): (answer: unknown, fallback: string, feature?: string) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, feature = '') => {
      const body = (answer ?? {}) as { error?: unknown; details?: Record<string, unknown> | null };
      const details = body.details ?? {};
      const value = (key: string): string => String(details[key] ?? '');
      const words: Record<string, string> = {
        name_missing: t('people.refused.nameMissing', 'Enter a name.'),
        plan_gone: t('operator.refused.planGone', 'This plan is no longer here. Load the page again.'),
        key_missing: t('operator.refused.keyMissing', 'Give the plan a key. Set it under technical details.'),
        key_taken: t('operator.refused.keyTaken', 'There is already a plan with this key. Choose another name, or set another key under technical details.'),
        key_long: t('operator.refused.keyLong', 'The plan’s key is too long. Use at most {max} characters.', { max: value('max') }),
        key_wrong: t('operator.refused.keyWrong', 'A plan’s key is small Latin letters, digits, dashes, underscores and dots, starting with a letter or digit.'),
        workspace_gone: t('operator.refused.workspaceGone', 'One of the workspaces you chose is no longer here. Load the page again.'),
        tier_in_use: t('operator.refused.tierInUse', 'Workspaces on this tier: {workspaces}. Move them to another tier first, or retire this one.', { workspaces: value('workspaces') }),
        tier_was_billed: t('operator.refused.tierWasBilled', 'Invoices were made for this tier ({invoices}), so it can’t be deleted. Retire it instead.', { invoices: value('invoices') }),
        tier_in_use_and_billed: t('operator.refused.tierInUseAndBilled', 'Invoices were made for this tier ({invoices}), so it can’t be deleted. Move its workspaces ({workspaces}) to another tier, then retire it.', { invoices: value('invoices'), workspaces: value('workspaces') }),
        same_tier: t('operator.refused.sameTier', 'Choose a different tier to move these workspaces to.'),
        no_audit_log: t('operator.refused.noAuditLog', 'The activity log isn’t working here, so nothing was moved.'),
        billed_elsewhere: t('operator.refused.billedElsewhere', 'Some of these workspaces ({workspaces}) pay through an outside payment service. Change their plan there first, so nobody pays the wrong price.', { workspaces: value('workspaces') }),
        reduces_access: t('operator.refused.reducesAccess', 'Workspaces on this tier now ({workspaces}) get less of this at once: {feature}.', { workspaces: value('workspaces'), feature }),
        price_wrong: t('operator.refused.priceWrong', 'Type the price as zero or more.'),
        price_exists: t('operator.refused.priceExists', 'This plan already has a price in this currency for this period. Retire that one first.'),
        price_gone: t('operator.refused.priceGone', 'This price is no longer here. Load the page again.'),
        currency_wrong: t('loyalty.refused.currencyWrong', 'Give the currency’s three letters, such as USD.'),

        percent_wrong: t('operator.refused.percentWrong', 'Type a whole percentage from 1 to 100.'),
        amount_wrong: details.currency === undefined || details.max === undefined
          ? t('operator.refused.amountWrong', 'Type an amount above zero.')
          : t('operator.refused.amountDecimals', 'Type the amount as a number. {currency} has up to {max} decimal places.', { currency: value('currency'), max: value('max') }),
        no_discount: t('operator.refused.noDiscount', 'Choose one discount: a percentage or an amount.'),
        uses_wrong: t('operator.refused.usesWrong', 'Type how many times it can be used, 1 or more, or leave it empty for no limit.'),
        promo_code_taken: t('operator.refused.promoCodeTaken', 'Another promotion already uses this code. Choose another code.'),
        promotion_gone: t('operator.refused.promotionGone', 'This promotion is no longer here. Load the page again.'),

        code_missing: t('operator.refused.codeMissing', 'Type a code. It goes in the affiliate’s link.'),
        code_long: t('operator.refused.codeLong', 'The code is too long. Use at most {max} characters.', { max: value('max') }),
        code_wrong: t('operator.refused.codeWrong', 'A code can only have Latin letters, digits, dots, dashes and underscores.'),
        code_taken: t('operator.refused.codeTaken', 'Another affiliate already uses this code. Capital and small letters count as the same.'),
        rate_wrong: t('operator.refused.rateWrong', 'Type the commission as a whole number from 1 to {max}. 2000 means 20%.', { max: value('max') }),
        window_wrong: t('operator.refused.windowWrong', 'Type how long they earn, from 1 to {max} months.', { max: value('max') }),
        affiliate_gone: t('operator.refused.affiliateGone', 'This affiliate is no longer here. Load the page again.'),
        no_payouts: t('operator.refused.noPayouts', 'Payouts aren’t available here.'),
        payout_race: t('operator.refused.payoutRace', 'What is owed changed while the payout was being made, so nothing was made. Look again and try once more.'),
        nothing_payable: t('operator.refused.nothingPayable', 'Nothing is owed in this currency for now. Refunds are taken off what they earn next.'),
        reference_missing: t('operator.refused.referenceMissing', 'Type the payment’s reference, so you can answer them if they ask about it.'),
        payout_gone: t('operator.refused.payoutGone', 'This payout is no longer here. Load the page again.'),
        already_paid: t('operator.refused.alreadyPaid', 'This payout is already recorded as paid.'),
        paid_stays: t('operator.refused.paidStays', 'This payout was paid, so it can’t be discarded.'),

        choose_workspace: t('operator.refused.chooseWorkspace', 'Choose the workspace that paid.'),
        choose_plan: t('operator.refused.choosePlan', 'Choose a paid plugin’s plan.'),
        no_period_price: t('operator.refused.noPeriodPrice', 'This plan has no monthly, 6-month or yearly price. Add one first.'),
        quantity_range: t('operator.refused.quantityRange', 'Type a quantity from 1 to {max}.', { max: value('max') }),
        amount_negative: t('operator.refused.amountNegative', 'The amount can’t be below zero.'),
        receipt_wrong: t('operator.refused.receiptWrong', 'Type the receipt number, up to {max} characters.', { max: value('max') }),
        receipt_taken: t('operator.refused.receiptTaken', 'This receipt number is already recorded for this workspace.'),
        date_wrong: t('operator.refused.dateWrong', 'Choose the day it was paid.'),
        say_why: t('operator.refused.sayWhy', 'Say why you are voiding it.'),
        payment_gone: t('operator.refused.paymentGone', 'This payment is no longer here. Load the page again.'),
        already_voided: t('operator.refused.alreadyVoided', 'This payment was voided already.'),
      };
      const code = [details.code, details.reason].find((one) => typeof one === 'string' && Object.hasOwn(words, one));
      // A field’s sentence says more than “Validation failed”. A code has no spaces.
      const sentence = Object.values(details).find((one) => typeof one === 'string' && /\s/.test(one));

      return refusedText({ error: sentence ?? body.error, details: { code } }, language, words, fallback);
    },
    [language, t]
  );
}
