'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ProposalsRequestError } from '@/lib/proposals/api';
import { refusedText } from '@/lib/refused-text';

/** Why a proposal, or the catalog it is made from, could not be changed, in the reader’s language (#3480). */
export function useProposalsErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (error) => {
      const failed = t('proposals.refused.failed', 'This did not work. Try again.');
      if (!(error instanceof ProposalsRequestError)) return language === 'en' && error instanceof Error ? error.message : failed;
      const fallback = language === 'en' ? error.message : failed;
      if (![403, 409, 422, 503].includes(error.status)) return fallback;
      const value = (key: string): string => String(error.details[key] ?? '');
      const words = {
        changed: t('proposals.refused.changed', 'The numbers changed since you looked. Load the page again and look at them.'),
        not_worked_out: t('proposals.refused.notWorkedOut', 'The rate can’t be worked out yet. Look at what is missing.'),
        not_connected: t('proposals.refused.notConnected', 'Connect Taskaat first, on the Tasks page.'),
        needs_books: t('proposals.refused.needsBooks', 'To see how the rate is made you need access to the accounts.'),
        needs_tasks: t('proposals.refused.needsTasks', 'To make tasks you need access to tasks.'),
        has_draft: t('proposals.refused.hasDraft', 'This option has a draft with other changes. Publish or discard it first.'),
        nothing: t('proposals.refused.nothing', 'There is nothing to suggest for this option now.'),
        exists: t('proposals.refused.exists', 'This already exists. Load the page again, or choose another key.'),
        in_use: t('proposals.refused.inUse', 'Move or archive the options in this group first.'),
        never_published: t('proposals.refused.neverPublished', 'This option was never published. Archive it instead.'),
        no_draft: t('proposals.refused.noDraft', 'There is no draft to publish.'),
        needs_both_languages: t('proposals.refused.needsBothLanguages', 'Fill in every text in both English and Arabic before you publish. Either can be the customer’s contract.'),
        needs_unpublished: t('proposals.refused.needsUnpublished', 'It needs another option that isn’t published. Publish that one first.'),
        cycle: t('proposals.refused.cycle', 'These needs go round in a circle, so this option would end up needing itself. Take one out.'),
        questions_changed: t('proposals.refused.questionsChanged', 'The questions have changed. Open them again to answer them as they are now.'),
        not_accepted: t('proposals.refused.notAccepted', 'The customer has to accept the phase first.'),
        invoiced: t('proposals.refused.invoiced', 'The invoice for the delivery is no longer a draft. Credit it instead.'),
        invoice: t('proposals.refused.invoice', 'The invoice for the delivery could not be dated. Open the invoice to see why.'),
        no_storage: t('proposals.refused.noStorage', 'Files can’t be kept here right now. Try again later.'),
        accepted: t('proposals.refused.accepted', 'This was already accepted.'),
        declined: t('proposals.refused.declined', 'This was already declined.'),
        expired: t('proposals.refused.expired', 'This has expired.'),
        cancelled: t('proposals.refused.cancelled', 'This was already withdrawn.'),
        waiting_approval: t('proposals.refused.waitingApproval', 'This is still waiting for approval.'),
        always_included: t('proposals.refused.alwaysIncluded', 'An option here is part of every proposal, so it can’t be taken out.'),
        needed: t('proposals.refused.needed', 'Other options need this one, and they would go out with it.'),
        stale_prices: t('proposals.refused.stalePrices', 'Some provider prices were checked a long time ago. Check them again, or send as they are.'),
        not_waiting: t('proposals.refused.notWaiting', 'Only a proposal waiting for approval goes back to a draft. To change a sent one, start a new one from it.'),
        decided: t('proposals.refused.decided', 'This was already decided. Load the page again.'),
        not_sent: t('proposals.refused.notSent', 'Only a proposal that was sent has a link.'),
        sent_back: t('proposals.refused.sentBack', 'A phase was sent back by its approvers. Go back to the draft, change it and send it again.'),
        credit_used: t('proposals.refused.creditUsed', 'Another proposal just used one of these credits. Look at the prices again and send.'),
        not_draft: t('proposals.refused.notDraft', 'This can only change while it is a draft. Go back to the draft, or start a new one from it.'),
        answered: t('proposals.refused.answered', 'The customer has already answered.'),
        withdrawn: t('proposals.refused.withdrawn', 'These questions were withdrawn. Send them again instead.'),
        no_items: t('proposals.refused.noItems', 'Pick at least one option.'),
        no_rate: t('proposals.refused.noRate', 'Set the hourly rate in the catalog, then use it here.'),
        not_a_customer: t('proposals.refused.notACustomer', 'Mark this contact as a customer on their page first.'),
        valid_until: t('proposals.refused.validUntil', 'Its last day has passed. Choose a later one in Details.'),
        price_missing: t('proposals.refused.priceMissing', 'Fill in the missing prices under Running costs, or let the provider quote them.'),
        no_size: t('proposals.refused.noSize', 'No size in the price book is large enough. Add a larger one, or let the provider quote it.'),
        terms_language: t('proposals.refused.termsLanguage', 'Write the terms in the customer’s language too, in Details.'),
        currency_kept: t('proposals.refused.currencyKept', 'A catalog keeps its currency. Make a new catalog for another one.'),
        currency_used: t('proposals.refused.currencyUsed', 'Options use this price. Add a new price for another currency.'),
        text_empty: t('proposals.refused.textEmpty', 'Write something here first.'),
        text_long: t('proposals.refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
        needs_hours: t('proposals.refused.needsHours', 'An option priced by the hour needs its usual hours.'),
        needs_price: t('proposals.refused.needsPrice', 'An option with a fixed price needs the price.'),
        option_gone: t('proposals.refused.optionGone', 'One of these options is not in this catalog any more. Choose again.'),
        price_gone: t('proposals.refused.priceGone', 'One of these prices is not in the price book any more. Choose again.'),
        number_range: t('proposals.refused.numberRange', 'Type a whole number from {min} to {max}.', { min: value('min'), max: value('max') }),
        whole_number: t('proposals.refused.wholeNumber', 'Type a whole number, or leave it empty.'),
        amount_wrong: t('proposals.refused.amountWrong', 'Type an amount.'),
        choose_group: t('proposals.refused.chooseGroup', 'Choose a group of this catalog.'),
        key_wrong: t('proposals.refused.keyWrong', 'The key can have small English letters, digits, dots, dashes and underscores only.'),
        questions_many: t('proposals.refused.questionsMany', 'There can be at most {max} questions.', { max: value('max') }),
        answers_many: t('proposals.refused.answersMany', 'A question has from 1 to {max} answers.', { max: value('max') }),
        adds_and_removes: t('proposals.refused.addsAndRemoves', 'An answer can’t add an option and also take it out.'),
        one_answer: t('proposals.refused.oneAnswer', 'This question takes one answer.'),
        needs_answer: t('proposals.refused.needsAnswer', 'One of the questions still needs an answer.'),
        provider_name: t('proposals.refused.providerName', 'Type the provider’s name, up to {max} characters.', { max: value('max') }),
        web_address: t('proposals.refused.webAddress', 'That web address doesn’t look right.'),
        choose_day: t('proposals.refused.chooseDay', 'Choose a day.'),
        day_ahead: t('proposals.refused.dayAhead', 'A price can’t have been checked on a day that hasn’t come yet.'),
        signer_name: t('proposals.refused.signerName', 'Type the name of who signed.'),
        file_large: t('proposals.refused.fileLarge', 'The scan can be up to 20 MB.'),
        file_kind: t('proposals.refused.fileKind', 'Add the scan as a PDF, a JPG or a PNG.'),
        choose_template: t('proposals.refused.chooseTemplate', 'Choose a template.'),
        template_archived: t('proposals.refused.templateArchived', 'This template is archived. Choose another one.'),
        no_questions: t('proposals.refused.noQuestions', 'This template has no questions to send.'),
        choose_proposal: t('proposals.refused.chooseProposal', 'Choose a proposal to start from.'),
        change_accepted: t('proposals.refused.changeAccepted', 'A change request is only for a proposal the customer accepted.'),
        choose_source: t('proposals.refused.chooseSource', 'Choose a template, an earlier proposal or a catalog to start from.'),
        catalog_archived: t('proposals.refused.catalogArchived', 'This catalog is archived. Choose another one.'),
        choose_tax: t('proposals.refused.chooseTax', 'Choose a tax category.'),
        tax_over: t('proposals.problem.taxOver', 'Its sales tax can’t be used any more. Choose another tax in Details.'),
        choose_option: t('proposals.refused.chooseOption', 'Choose a published option of this catalog.'),
        options_many: t('proposals.refused.optionsMany', 'A proposal has at most {max} options.', { max: value('max') }),
        fixed_price: t('proposals.refused.fixedPrice', 'This option has a fixed price, so its hours can’t change.'),
        needs_time: t('proposals.refused.needsTime', 'Type the time this takes, more than 0.'),
        why_hours: t('proposals.refused.whyHours', 'Say why the hours differ for this customer.'),
        why_credit: t('proposals.refused.whyCredit', 'Say why the credit is left out.'),
        choose_deal: t('proposals.refused.chooseDeal', 'Choose a deal of this workspace.'),
        choose_contact: t('proposals.refused.chooseContact', 'Choose who the proposal is for.'),
        other_customer: t('proposals.refused.otherCustomer', 'The deal is with another customer.'),
        proposal_title: t('proposals.refused.proposalTitle', 'Give the proposal a title, up to 200 characters.'),
        valid_range: t('proposals.refused.validRange', 'Choose a day from today to a year from now.'),
        percentage: t('proposals.refused.percentage', 'Type a share from 0 to 100%.'),
        cost_accounts: t('proposals.refused.costAccounts', 'Only the cost accounts of this workspace can be ticked.'),
        months_ended: t('proposals.refused.monthsEnded', 'Choose months that have ended, so their costs and hours are all in.'),
        months_order: t('proposals.refused.monthsOrder', 'The first month can’t be after the last one.'),
        months_many: t('proposals.refused.monthsMany', 'Choose at most {max} months.', { max: value('max') }),
        choose_month: t('proposals.refused.chooseMonth', 'Choose a month.'),
        estimate_missing: t('proposals.refused.estimateMissing', 'Fill in the people, the hours a week, the weeks and the share customers pay for.'),
        margin_range: t('proposals.refused.marginRange', 'The margin is from 0% to 95%.'),
        share_range: t('proposals.refused.shareRange', 'Type the share of the time customers pay for, up to 100%.'),
        rate_empty: t('proposals.refused.rateEmpty', 'Type the rate for an hour, more than 0.'),
        growth_range: t('proposals.refused.growthRange', 'Growth is from 0 to 30% a month.'),
        size_wrong: t('proposals.refused.sizeWrong', 'Type each size as a whole number of 1 or more, such as 500 users.'),
      };
      return refusedText({ error: error.serverMessage, details: error.details }, language, words, fallback);
    },
    [language, t]
  );
}
