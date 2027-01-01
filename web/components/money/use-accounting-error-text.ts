'use client';

import { useCallback } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { AccountingRequestError } from '@/lib/accounting/api';

/**
 * Why the books refused something, in the reader’s language (#3480).
 *
 * The server names the reason in `details.why`; its own sentence is for programs
 * and speaks of fields and minor units, so these words win in English too.
 */
export function useAccountingErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const { date } = useDateDisplay();

  return useCallback(
    (error) => {
      const fallback = t('money.refused.other', 'That didn’t work. Reload the page and try again.');
      if (!(error instanceof AccountingRequestError)) return language === 'en' && error instanceof Error ? error.message : fallback;
      const about = error.about;
      const name = (key: string) => (key === 'date' ? date(String(about.date ?? '')) : null) ?? String(about[key] ?? '');
      const words: Record<string, string> = {
        account_archived: t('money.refused.accountArchived', '{name} is archived. Choose another account.', { name: name('name') }),
        account_heading: t('money.refused.accountHeading', '{name} is a heading. Choose an account under it.', { name: name('name') }),
        account_kept: t('money.refused.accountKept', '{name} is filled in by its own documents, such as invoices and bills. Choose another account.', { name: name('name') }),
        account_not_cost: t('money.refused.accountNotCost', 'Choose an account for a cost, or for something you bought.'),
        account_not_income: t('money.refused.accountNotIncome', 'Choose an income account.'),
        account_not_money: t('money.refused.accountNotMoney', 'Choose a bank or cash account.'),
        account_unusable: t('money.refused.accountUnusable', 'This account can’t be used here. Choose another one.'),
        account_used: t('money.refused.accountUsed', 'The books use {name}, so it stays.', { name: name('name') }),
        allocate_range: t('money.refused.allocateRange', 'That is more than is owed, or more than is left of the payment.'),
        amount_missing: t('money.refused.amountMissing', 'Enter the amount.'),
        amount_negative: t('money.refused.amountNegative', 'Enter an amount that isn’t below zero.'),
        amount_number: t('money.refused.amountNumber', 'Enter the amount in {currency}, as a number.', { currency: name('currency') }),
        amount_zero: t('money.refused.amountZero', 'The amount must be more than 0.'),
        before_lock_date: t('money.refused.beforeLockDate', 'The books are locked up to {date}. Move the lock date first.', { date: name('date') }),
        bill_of_another: t('money.refused.billOfAnother', 'This bill is from another supplier.'),
        books_locked: t('money.refused.booksLocked', 'The books are locked up to {date}. Choose a later date.', { date: name('date') }),
        changed_meanwhile: t('money.refused.changedMeanwhile', 'Somebody changed this at the same moment. Reload the page and look again.'),
        cheque_not_waiting: t('money.refused.chequeNotWaiting', 'Only a cheque that is still waiting can be deposited or cleared.'),
        cheque_number_missing: t('money.refused.chequeNumberMissing', 'Enter the cheque number.'),
        cheque_undone: t('money.refused.chequeUndone', 'This cheque was already returned or undone.'),
        choose_bill: t('money.refused.chooseBill', 'Choose the bill this pays.'),
        choose_invoice: t('money.refused.chooseInvoice', 'Choose the invoice this pays.'),
        claim_settled: t('money.refused.claimSettled', 'Nothing is owed on this claim any more.'),
        claim_waiting: t('money.refused.claimWaiting', 'This claim is waiting for approval.'),
        code_stays: t('money.refused.codeStays', 'This account has entries, so its number stays {name}.', { name: name('name') }),
        code_taken: t('money.refused.codeTaken', 'Another account already has this number.'),
        contact_archived: t('money.refused.contactArchived', 'This contact was archived. Choose another one.'),
        credit_before_invoice: t('money.refused.creditBeforeInvoice', 'A credit note can’t be dated before its invoice ({date}).', { date: name('date') }),
        credit_not_issued: t('money.refused.creditNotIssued', 'Only an issued invoice or bill can be credited. Change or cancel the draft instead.'),
        credit_of_credit: t('money.refused.creditOfCredit', 'A credit note is made from an invoice or a bill, not from another credit note.'),
        credit_too_much: t('money.refused.creditTooMuch', 'Line {name}: that is more than is left to credit.', { name: name('name') }),
        credited_already: t('money.refused.creditedAlready', 'Everything on this invoice is already credited.'),
        date_missing: t('money.refused.dateMissing', 'Enter a date.'),
        date_range: t('money.refused.dateRange', 'That year is too far away. Check the date.'),
        dates_order: t('money.refused.datesOrder', 'The first day must be on or before the last day.'),
        debit_or_credit: t('money.refused.debitOrCredit', 'Enter a debit or a credit above 0, not both.'),
        discount_range: t('money.refused.discountRange', 'Enter a discount from 0 to 100%.'),
        due_before_issue: t('money.refused.dueBeforeIssue', 'The due date can’t be before the invoice date.'),
        email_invalid: t('money.refused.emailInvalid', 'Enter a valid email address.'),
        end_before_start: t('money.refused.endBeforeStart', 'The end date can’t be before the start date.'),
        entry_closed_year: t('money.refused.entryClosedYear', 'This entry closed a year, so it can’t be reversed here. Reopen the year instead.'),
        entry_done: t('money.refused.entryDone', 'This entry was already posted or cancelled.'),
        entry_is_reversal: t('money.refused.entryIsReversal', 'This entry reverses another one. Write a new entry instead.'),
        entry_lines: t('money.refused.entryLines', 'An entry needs from 2 to {limit} lines.', { limit: name('limit') }),
        entry_not_draft: t('money.refused.entryNotDraft', 'Only a draft can be changed.'),
        entry_reversed: t('money.refused.entryReversed', 'This entry was already reversed.'),
        entry_zero: t('money.refused.entryZero', 'An entry must move more than 0.'),
        export_long: t('money.refused.exportLong', 'That is more than {limit} lines. Choose a shorter period.', { limit: name('limit') }),
        fee_not_here: t('money.refused.feeNotHere', 'Only a card or Whity Pay payment has a provider’s fee. Record a bank’s fee as its own entry.'),
        fee_range: t('money.refused.feeRange', 'The fee must be less than the amount.'),
        has_balance: t('money.refused.hasBalance', 'This account still has a balance. Move it to another account first.'),
        has_children: t('money.refused.hasChildren', 'Archive or move the accounts under this heading first.'),
        invoice_cancelled: t('money.refused.invoiceCancelled', 'This invoice was cancelled.'),
        invoice_issued: t('money.refused.invoiceIssued', 'This invoice is already issued.'),
        invoice_never_cancelled: t('money.refused.invoiceNeverCancelled', 'An issued invoice can’t be cancelled. Make a credit note for it.'),
        invoice_not_draft: t('money.refused.invoiceNotDraft', 'Only a draft can be changed. Make a credit note for an issued invoice.'),
        invoice_of_another: t('money.refused.invoiceOfAnother', 'This invoice belongs to another customer.'),
        invoice_waiting: t('money.refused.invoiceWaiting', 'This invoice is waiting for approval.'),
        invoice_zero: t('money.refused.invoiceZero', 'The total must be more than 0 before you issue it.'),
        journal_not_general: t('money.refused.journalNotGeneral', 'Sales, purchases and stock fill their own journals. Use the general journal here.'),
        journal_unusable: t('money.refused.journalUnusable', 'This journal isn’t in use. Choose another one.'),
        later_year_closed: t('money.refused.laterYearClosed', 'A later year is closed. Reopen the later years first, newest first.'),
        line_needs_words: t('money.refused.lineNeedsWords', 'Choose an item or write a description.'),
        missing: t('money.refused.missing', 'Something is missing. Fill in the empty box.'),
        month_closed: t('money.refused.monthClosed', 'The month that starts on {date} is closed. Reopen it, or choose another date.', { date: name('date') }),
        month_locked: t('money.refused.monthLocked', 'This month is locked by a filed tax return or a closed year.'),
        month_not_open: t('money.refused.monthNotOpen', 'This month is already closed.'),
        month_open: t('money.refused.monthOpen', 'This month is already open.'),
        name_missing: t('money.refused.nameMissing', 'Enter a name.'),
        no_commission: t('money.refused.noCommission', 'There is no commission to book in this period.'),
        no_expense_account: t('money.refused.noExpenseAccount', 'There is no expense account yet. Add one under Accounts first.'),
        no_income_account: t('money.refused.noIncomeAccount', 'There is no income account yet. Add one under Accounts first.'),
        no_profit_account: t('money.refused.noProfitAccount', 'The account for profit kept from past years is missing. Add it under Accounts first.'),
        no_tax_code_fits: t('money.refused.noTaxCodeFits', 'No tax code fits this item. Choose one.'),
        no_tax_code_none: t('money.refused.noTaxCodeNone', 'Choose the tax code that the receipt shows.'),
        not_a_member: t('money.refused.notAMember', 'Only people in this workspace can claim expenses here.'),
        not_an_invoice: t('money.refused.notAnInvoice', 'Only a sales invoice can be sent from here. Print a credit note and send it yourself.'),
        not_customer: t('money.refused.notCustomer', '{name} isn’t marked as a customer. Change that on their contact page first.', { name: name('name') }),
        not_issued: t('money.refused.notIssued', 'Issue the invoice before you send it.'),
        not_sent: t('money.refused.notSent', 'The email couldn’t be sent. Check the address and try again.'),
        not_supplier: t('money.refused.notSupplier', '{name} isn’t marked as a supplier. Change that on their contact page first.', { name: name('name') }),
        nothing_owed: t('money.refused.nothingOwed', 'Nothing is left to pay on {name}.', { name: name('name') }),
        other_currency: t('money.refused.otherCurrency', 'The books are in {currency}, so this has to be in {currency} too.', { currency: name('currency') }),
        parent_archived: t('money.refused.parentArchived', 'That heading is archived. Choose another one.'),
        parent_itself: t('money.refused.parentItself', 'An account can’t go under itself.'),
        parent_not_heading: t('money.refused.parentNotHeading', 'Choose a heading, not an account.'),
        parent_type: t('money.refused.parentType', 'Choose a heading of the same type as the account.'),
        payment_undone: t('money.refused.paymentUndone', 'This payment was undone, so it can’t pay anything.'),
        price_missing: t('money.refused.priceMissing', 'Enter a price of 0 or more.'),
        quantity_number: t('money.refused.quantityNumber', 'Enter the quantity as a number with at most {limit} decimals.', { limit: name('limit') }),
        quantity_zero: t('money.refused.quantityZero', 'The quantity must be more than 0.'),
        rate_never_changes: t('money.refused.rateNeverChanges', 'A tax rate never changes. Add a new code from the day the new rate starts, and give this one an end date.'),
        rate_range: t('money.refused.rateRange', 'Enter a rate from 0 to 100%.'),
        reason_missing: t('money.refused.reasonMissing', 'Say why, in at most {limit} characters.', { limit: name('limit') }),
        report_months: t('money.refused.reportMonths', 'Choose fewer months. A report covers at most {n}.', { n: Number(about.limit ?? 0) }),
        route_gone: t('money.refused.routeGone', 'The approval route in the settings no longer exists. Choose another one there, or none.'),
        stock_off: t('money.refused.stockOff', 'Stock isn’t in the books yet. Turn it on first.'),
        stock_on: t('money.refused.stockOn', 'Stock is already in the books.'),
        supplier_number_long: t('money.refused.supplierNumberLong', 'The supplier’s number is too long. The most allowed is {limit} characters.', { limit: name('limit') }),
        item_tax_over: t('money.refused.itemTaxOver', 'Line {line}: the tax of {name} can’t be used on this date. Choose another sales tax for this line.', { line: name('line'), name: name('name') }),
        tax_rate_unknown: t('money.refused.taxRateUnknown', '{name} was accepted at {rate} tax, and this workspace has no sales tax code for that rate. Add one in the tax settings, then make the invoice again.', { name: name('name'), rate: name('rate') }),
        tax_code_dates: t('money.refused.taxCodeDates', 'The tax code {name} isn’t valid on {date}. Choose another one.', { name: name('name'), date: name('date') }),
        tax_code_fixed: t('money.refused.taxCodeFixed', 'This part of a tax code never changes. Add a new code instead.'),
        tax_code_for_buying: t('money.refused.taxCodeForBuying', 'This tax code is for purchases. Choose one for sales.'),
        tax_code_for_selling: t('money.refused.taxCodeForSelling', 'This tax code is for sales. Choose one for purchases.'),
        tax_code_letters: t('money.refused.taxCodeLetters', 'Use at most {limit} letters, digits, dots, dashes or underscores.', { limit: name('limit') }),
        tax_code_taken: t('money.refused.taxCodeTaken', 'There is already a tax code {name}.', { name: name('name') }),
        tax_code_unusable: t('money.refused.taxCodeUnusable', 'This tax code can’t be used here. Choose another one.'),
        terms_range: t('money.refused.termsRange', 'Enter from 0 to {limit} days.', { limit: name('limit') }),
        too_deep: t('money.refused.tooDeep', 'There can be at most {limit} levels of accounts.', { limit: name('limit') }),
        too_long: t('money.refused.tooLong', 'That text is too long. The most allowed is {limit} characters.', { limit: name('limit') }),
        transfer_same: t('money.refused.transferSame', 'Choose two different accounts.'),
        unbalanced: t('money.refused.unbalanced', 'Debits and credits must be equal.'),
        whity_pay_in_only: t('money.refused.whityPayInOnly', 'Whity Pay only takes money in. Choose another way to pay a supplier.'),
        year_closed: t('money.refused.yearClosed', 'This year is already closed.'),
        year_not_closed: t('money.refused.yearNotClosed', 'This year isn’t closed.'),
      };
      const why = about.why;
      if (typeof why === 'string' && Object.hasOwn(words, why)) {
        const line = typeof about.field === 'string' ? /^lines\[(\d+)\]/.exec(about.field) : null;
        return line ? t('money.refused.line', 'Line {n}: {why}', { n: String(Number(line[1]) + 1), why: words[why] }) : words[why];
      }
      const said = (error.status === 422 || error.status === 409) && error.serverMessage !== null ? error.serverMessage : null;
      return said ?? (language === 'en' ? error.message : fallback);
    },
    [date, language, t]
  );
}

/**
 * Why a page of the books couldn’t be read: the server’s reason when it names one,
 * such as too many months, and otherwise the page’s own words.
 */
export function useAccountingLoadProblem(): (failure: unknown, general: string) => string {
  const say = useAccountingErrorText();
  return (failure, general) => (failure instanceof AccountingRequestError && typeof failure.about.why === 'string' ? say(failure) : general);
}
