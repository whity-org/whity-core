'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useStockWords } from '@/components/inventory/use-inventory-refusal';
import { salesErrorText, SalesRequestError } from '@/lib/sales/api';

/**
 * Why a quote or an order was refused, in the reader’s language (#3480).
 * English readers keep the server's sentence. A refusal about one line says
 * which one: by its name when the server gives it, because a delivery sends only
 * some of the lines, or else by its number in the form.
 */
export function useSalesRefusal(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const stockWords = useStockWords();

  return useCallback(
    (error) => {
      if (language === null || language === 'en') return salesErrorText(error);
      const other = t('sales.refused.other', 'That didn’t work. Try again.');
      if (!(error instanceof SalesRequestError)) return other;

      const value = (key: string): string => String(error.details[key] ?? '');
      const words: Record<string, string> = {
        quote_gone: t('sales.refused.quoteGone', 'This quote no longer exists. Reload the page.'),
        sales_order_gone: t('sales.refused.orderGone', 'This order no longer exists. Reload the page.'),
        delivery_gone: t('sales.refused.deliveryGone', 'This delivery no longer exists. Reload the page.'),
        draft_only: t('sales.refused.draftOnly', 'Only a draft can be changed. To change a sent quote, make a new revision.'),
        draft_only_approval: t('sales.refused.draftOnlyApproval', 'Only a draft can be sent for approval.'),
        decided: t('sales.refused.decided', 'This quote has already been decided. Reload the page.'),
        already_sent: t('sales.refused.alreadySent', 'This quote has already gone out. Make a new revision to change it.'),
        waiting_approval: t('sales.refused.waitingApproval', 'This quote is still waiting for approval.'),
        valid_until_past: t('sales.refused.validUntilPast', 'The valid-until date has passed. Choose a later one before sending.'),
        no_link: t('sales.refused.noLink', 'Only a quote that has gone out has a link.'),
        proposal: t('sales.refused.proposal', 'This quote is part of a proposal. Change or send the proposal instead.'),
        not_accepted: t('sales.refused.notAccepted', 'The customer has to accept the quote first.'),
        name_needed: t('sales.refused.nameNeeded', 'Type the name of the person accepting, up to 200 characters.'),
        accepted:
          value('earlier') === 'true'
            ? t('sales.refused.acceptedEarlier', 'The customer has already accepted an earlier version of this quote. Make a new quote for anything else.')
            : t('sales.refused.accepted', 'The customer has accepted this quote, so it can no longer change.'),
        converted: t('sales.refused.accepted', 'The customer has accepted this quote, so it can no longer change.'),
        declined: t('sales.refused.declined', 'This quote has already been declined.'),
        expired: t('sales.refused.expired', 'This quote has expired.'),
        replaced: t('sales.refused.replaced', 'A newer version of this quote has been sent.'),
        cancelled: t('sales.refused.withdrawn', 'This quote was withdrawn.'),
        draft: t('sales.refused.notSentYet', 'This quote has not been sent yet.'),
        ready: t('sales.refused.notSentYet', 'This quote has not been sent yet.'),
        sent: t('sales.refused.alreadySent', 'This quote has already gone out. Make a new revision to change it.'),
        route_needed: t('sales.refused.routeNeeded', 'Quotes are approved before they go out here. Send it for approval first.'),
        route_missing: t('sales.refused.routeMissing', 'The approval route for quotes no longer exists. Ask your administrator to choose another one in the sales settings.'),
        nobody_at_step: t('sales.refused.nobodyAtStep', 'Nobody can do “{step}” on the approval route now. Ask an administrator to give somebody that role.', { step: value('step') }),
        customer_gone: t('sales.refused.customerGone', 'This customer is no longer in your contacts. Choose another one.'),
        not_a_customer: t('sales.refused.notACustomer', '{name} isn’t marked as a customer. Mark them as one on their contact page first.', { name: value('name') }),
        deal_gone: t('sales.refused.dealGone', 'This deal no longer exists. Choose another one.'),
        place_gone: t('sales.refused.placeGone', 'This place no longer exists. Choose where the order ships from.'),
        date_invalid: t('sales.refused.dateInvalid', 'That date isn’t valid.'),
        currency_invalid: t('sales.refused.currencyInvalid', 'Choose the currency again.'),
        lines_count: t('sales.refused.linesCount', 'Add at least one line. The most allowed is {limit}.', { limit: value('limit') }),
        line_empty: t('sales.refused.lineEmpty', 'Choose an item, or write a description.'),
        line_gone: t('sales.refused.lineGone', 'This is no longer on the order. Reload the page.'),
        item_gone: t('sales.refused.itemGone', 'This item is no longer in your catalogue. Choose another one.'),
        quantity_decimals: t('sales.refused.quantityDecimals', 'Enter the quantity as a number. The most decimals allowed here is {limit}.', { limit: value('limit') }),
        quantity_zero: t('sales.refused.quantityZero', 'The quantity has to be more than 0.'),
        quantity_negative: t('sales.refused.quantityNegative', 'The quantity can’t be less than 0.'),
        price_invalid: t('sales.refused.priceInvalid', 'Enter a price of 0 or more.'),
        percent_invalid: t('sales.refused.percentInvalid', 'The discount and the tax are between 0 and 100 percent.'),
        item_tax_over: t('sales.refused.itemTaxOver', 'The tax of {name} can’t be used any more. Type the tax for its line, or 0 for none.', { name: value('name') }),
        tax_rate_unknown: t('sales.refused.taxRateUnknown', '{name} was accepted at {rate} tax, and this workspace has no sales tax code for that rate. Add one in the tax settings, then make the invoice again.', { name: value('name'), rate: value('rate') }),
        needs_no_delivery: t('sales.refused.needsNoDelivery', '{name} needs no delivery.', { name: value('name') }),
        over_delivery: t('sales.refused.overDelivery', 'That is more {name} than is left to deliver.', { name: value('name') }),
        over_invoice: t('sales.refused.overInvoice', 'That is more {name} than is left to invoice.', { name: value('name') }),
        nothing_chosen: t('sales.refused.nothingChosen', 'Enter a quantity on at least one line.'),
        all_delivered: t('sales.refused.allDelivered', 'Everything on this order has been delivered.'),
        nothing_to_invoice:
          value('all') === 'true'
            ? t('sales.refused.allInvoiced', 'Everything on this order has been invoiced.')
            : t('sales.refused.nothingToInvoice', 'Nothing delivered is waiting to be invoiced. Deliver first, or choose the lines to invoice.'),
        order_cancelled: t('sales.refused.orderCancelled', 'This order was cancelled.'),
        started: t('sales.refused.started', 'Part of this order has been delivered or invoiced, so it can’t be changed or cancelled.'),
        no_invoicing: t('sales.refused.noInvoicing', 'Invoicing isn’t available in this workspace.'),
        currency: t('sales.refused.currency', 'This order is in {currency}, but the workspace’s books are in {books}.', { currency: value('currency'), books: value('books') }),
        forbidden: t('sales.refused.forbidden', 'You don’t have permission to create invoices.'),
        rate_limited: t('sales.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
      };
      const own = error.code !== null && Object.hasOwn(words, error.code) ? words[error.code] : undefined;
      if (own === undefined) return stockWords(error.code, error.details) ?? (error.serverMessage === null ? other : salesErrorText(error));

      const name = value('name');
      if (name !== '') return own.includes(name) ? own : t('sales.refused.named', '{name}: {problem}', { name, problem: own });
      const line = /^lines\[(\d+)\]/.exec(value('field'));
      return line === null ? own : t('sales.refused.line', 'Line {line}: {problem}', { line: String(Number(line[1]) + 1), problem: own });
    },
    [language, stockWords, t]
  );
}
