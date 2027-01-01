'use client';

import { useMemo } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { importProblem, ImportRequestError, type ImportSummaryRow } from '@/lib/import/api';
import { useOwnFieldWords } from '@/components/contacts/use-own-field-words';

type Values = Record<string, unknown>;

/**
 * Why an import was refused, and why a row was left out, in the reader’s
 * language (#3480). `fieldName` names a field by its key, as the screen does.
 * What nobody has words for yet shows the server’s sentence.
 */
export function useImportWords(fieldName: (key: string) => string) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const ownFieldWords = useOwnFieldWords();

  return useMemo(() => {
    const own = (words: Readonly<Record<string, string>>, code: unknown): string | null =>
      language !== 'en' && typeof code === 'string' && Object.hasOwn(words, code) ? words[code] : null;
    const read = (values: Values) => ({
      text: (key: string) => (typeof values[key] === 'string' || typeof values[key] === 'number' ? String(values[key]) : ''),
      field: (key: string) => (typeof values[key] === 'string' ? fieldName(values[key]) : ''),
    });

    return {
      /** The words for a refusal worth showing, or null for the screen’s own. */
      problem: (error: unknown): string | null => {
        const said = importProblem(error);
        if (said === null || !(error instanceof ImportRequestError)) return said;
        const { text, field } = read(error.details);
        const words = {
          file_empty: t('import.refused.fileEmpty', 'The file is empty.'),
          file_large: t('import.refused.fileLarge', 'The file is too large. The limit is {max} MB.', { max: text('max') }),
          old_excel: t('import.refused.oldExcel', 'Older Excel files (.xls) can’t be read. Save it as .xlsx or CSV and try again.'),
          too_many_rows: t('import.refused.tooManyRows', 'The file has more than {max} rows. Import it in parts.', { max: text('max') }),
          no_rows: t('import.refused.noRows', 'The file has no rows under its headings.'),
          csv_utf8: t('import.refused.csvUtf8', 'Save the CSV file as UTF-8 and try again.'),
          excel_unreadable: t('import.refused.excelUnreadable', 'This Excel file can’t be opened. Save it again in Excel and try again.'),
          excel_large: t('import.refused.excelLarge', 'The Excel file is too large to read. Import it in parts.'),
          row_failed: t('import.refused.rowFailed', 'Row {row} couldn’t be brought in, so nothing was. Check that row, or take it out of the file, then try again.', { row: text('row') }),
          already_run: t('import.refused.alreadyRun', 'This import has already run.'),
          check_first: t('import.refused.checkFirst', 'Check the import before running it.'),
          not_run: t('import.refused.notRun', 'Only an import that ran can be undone.'),
          undo_late: t('import.refused.undoLate', 'An import can be undone for 24 hours after it runs. This one ran longer ago.'),
          in_the_books: t('import.refused.inTheBooks', 'A contact this import made is on an invoice or in the books now, so the import can’t be undone. Archive the contacts you don’t need instead.'),
          in_loyalty: t('import.refused.inLoyalty', 'A contact this import made collects stamps or points now, so the import can’t be undone. Archive the contacts you don’t need instead.'),
          stock_moved: t('import.refused.stockMoved', 'Some of this stock has moved since it was imported, so the import can’t be undone. Adjust the stock instead.'),
          purchases_hidden: t('import.refused.purchasesHidden', 'You can’t import purchase prices, because you can’t see purchases. Leave that column out.'),
          match_none: t('import.refused.matchNone', 'Match at least one column.'),
          match_column: t('import.refused.matchColumn', 'To find contacts by {field}, choose its column.', { field: field('to') }),
          column_gone: t('import.refused.columnGone', 'The columns don’t fit this file any more. Choose the file again.'),
          column_twice: t('import.refused.columnTwice', 'Two columns go to {field}. Choose one.', { field: field('to') }),
          column_needed: t('import.needColumn', 'Choose the column with the {target}.', { target: field('to') }),
          country_code_wrong: t('import.refused.countryCodeWrong', 'Write the country code like +962.'),
          place_gone: t('import.refused.placeGone', 'This place doesn’t hold stock here. Choose another one.'),
          place_needed: t('import.refused.placeNeeded', 'Choose the place the stock is in, or the column that names it.'),
          supplier_gone: t('import.refused.supplierGone', 'This supplier is no longer here. Choose another one.'),
          supplier_needed: t('import.refused.supplierNeeded', 'Choose the supplier, or the column that names them.'),
          not_a_supplier: t('import.why.notASupplier', '{name} isn’t marked as a supplier. Mark them as one on their contact page first.', { name: text('name') }),
          catalog_gone: t('import.refused.catalogGone', 'This catalog is no longer here. Choose another one.'),
          catalog_needed: t('import.refused.catalogNeeded', 'Choose the catalog, or the column that names it.'),
          published: t('import.refused.published', 'An option from this import was published after it, and a published version never changes. Change it with a new draft instead.'),
          option_heading: t('import.refused.optionHeading', 'Column {column} needs a heading of up to {max} characters. It names the option, such as size or colour.', { column: text('column'), max: text('max') }),
          option_twice: t('import.refused.optionTwice', 'Two option columns are called “{option}”. Rename one.', { option: text('option') }),
        };
        return own(words, error.details.code) ?? said;
      },

      /** Why a row was left out. */
      why: (row: ImportSummaryRow): string => {
        const { text, field } = read(row.why ?? {});
        const words = {
          ...ownFieldWords(row.why ?? {}),
          no_name: t('import.why.noName', 'No name'),
          up_to_date: t('import.why.upToDate', 'Already up to date'),
          too_long: t('import.why.tooLong', '{field} is longer than {max} characters', { field: field('field'), max: text('max') }),
          email_wrong: t('import.why.emailWrong', 'The email address doesn’t look right'),
          number_wrong: t('import.why.numberWrong', 'The number under {field} doesn’t look right', { field: field('field') }),
          role_unknown: t('import.why.roleUnknown', 'It doesn’t say customer or supplier in a way {product} understands'),
          same_contact: t('import.why.sameContact', 'Same contact as row {row}', { row: text('row') }),
          no_sku: t('import.why.noSku', 'No SKU'),
          sku_long: t('import.why.skuLong', 'The SKU is longer than {max} characters', { max: text('max') }),
          same_item: t('import.why.sameItem', 'Same item as row {row}', { row: text('row') }),
          same_item_supplier: t('import.why.sameItemSupplier', 'Same item and supplier as row {row}', { row: text('row') }),
          same_item_place: t('import.why.sameItemPlace', 'Same item and place as row {row}', { row: text('row') }),
          variant_no_item: t('import.why.variantNoItem', 'A variant needs its item’s name or group, to know which item it belongs to'),
          variant_no_option: t('import.why.variantNoOption', 'Nothing under {option}. Every variant needs it', { option: text('option') }),
          option_long: t('import.why.tooLong', '{field} is longer than {max} characters', { field: text('option'), max: text('max') }),
          same_options: t('import.why.sameOptions', 'Same as row {row} in: {options}', { row: text('row'), options: text('options') }),
          group_mixed: t('import.why.groupMixed', 'These rows have the same item name or group, but their SKUs belong to different items'),
          variants_many: t('import.why.variantsMany', 'An item can have at most {max} variants', { max: text('max') }),
          variants_plain: t('import.why.variantsPlain', 'The variants of {name} have no options yet. This file has: {options}', { name: text('name'), options: text('options') }),
          variants_other: t('import.why.variantsOther', 'The variants of {name} are by: {has}. This file has: {options}', { name: text('name'), has: text('has'), options: text('options') }),
          variant_first: t('import.why.variantFirst', '{name} has one variant ({sku}) without: {options}. Add a row for it too', { name: text('name'), sku: text('sku'), options: text('options') }),
          item_no_name: t('import.why.itemNoName', 'No name for a new item'),
          unit_unknown: t('import.why.unitUnknown', 'There is no unit “{unit}”. Add it under Units first', { unit: text('unit') }),
          barcode_taken: t('import.why.barcodeTaken', 'The barcode belongs to another item'),
          item_archived: t('import.why.itemArchived', 'The item with this SKU is archived'),
          amount_wrong: t('import.why.amountWrong', '{field} is not an amount in {currency}', { field: field('field'), currency: text('currency') }),
          amount_below_zero: t('import.why.amountBelowZero', '{field} can’t be below zero', { field: field('field') }),
          kind_unknown: t('import.why.kindUnknown', 'The kind isn’t one {product} understands: stocked, consumable or service'),
          tax_unknown: t('import.why.taxUnknown', 'No single sales tax here fits “{tax}”. Write the name of one, its rate, such as 16%, or No tax or Not set', { tax: text('tax') }),
          item_unknown: t('import.why.itemUnknown', 'No item has this SKU. Import the items first'),
          service_no_stock: t('import.why.serviceNoStock', 'A service has no stock'),
          place_unknown: t('import.why.placeUnknown', 'There is no place called “{place}”', { place: text('place') }),
          no_place: t('import.why.noPlace', 'No place'),
          quantity_wrong: t('import.why.quantityWrong', 'The quantity is not a number above zero'),
          needs_approval: t('import.why.needsApproval', 'This item already has stock history at this place, and the amount needs approval. Send an adjustment instead'),
          service_no_price: t('import.why.serviceNoPrice', 'A service has no supplier price'),
          currency_wrong: t('import.why.currencyWrong', 'The currency is a 3-letter code, like USD'),
          unit_mismatch: t('import.why.unitMismatch', 'The unit “{unit}” doesn’t convert to {base} for this item', { unit: text('unit'), base: text('base') }),
          min_wrong: t('import.why.minWrong', 'The least they take is not a quantity in {unit}', { unit: text('unit') }),
          lead_days_wrong: t('import.why.leadDaysWrong', 'Lead days is a whole number from 0 to 365'),
          preferred_wrong: t('import.why.preferredWrong', 'Preferred is yes or no'),
          supplier_unknown: t('import.why.supplierUnknown', 'There is no contact called “{name}”. Add the supplier first', { name: text('name') }),
          supplier_twice: t('import.why.supplierTwice', 'More than one contact is called “{name}”. Give them different names, or choose the supplier for the whole file', { name: text('name') }),
          not_a_supplier: t('import.why.notASupplier', '{name} isn’t marked as a supplier. Mark them as one on their contact page first.', { name: text('name') }),
          supplier_gone: t('import.why.supplierGone', 'This supplier is no longer here'),
          no_supplier: t('import.why.noSupplier', 'No supplier'),
          account_no_name: t('import.why.accountNoName', 'No account name'),
          account_no_type: t('import.why.accountNoType', 'No account type'),
          account_type_unknown: t('import.why.accountTypeUnknown', 'The type {type} isn’t one {product} knows', { type: text('type') }),
          account_number_wrong: t('import.why.accountNumberWrong', 'The account number {number} is more than {max} letters, digits, dots or dashes', { number: text('number'), max: text('max') }),
          deal_no_name: t('import.why.dealNoName', 'No deal name'),
          deal_won: t('import.why.dealWon', 'Won already. Only open deals come in'),
          deal_lost: t('import.why.dealLost', 'Lost already. Only open deals come in'),
          invoice_no_number: t('import.why.invoiceNoNumber', 'No invoice number'),
          not_an_invoice: t('import.why.notAnInvoice', 'Not an invoice ({type})', { type: text('type') }),
          bills_not_yours: t('import.why.billsNotYours', 'You can’t enter supplier bills'),
          invoice_not_open: t('import.why.invoiceNotOpen', 'It is {status} there. Only open invoices come in', { status: text('status') }),
          invoice_no_contact: t('import.why.invoiceNoContact', 'No customer or supplier'),
          no_amount: t('import.why.noAmount', 'No amount'),
          nothing_owed: t('import.why.nothingOwed', 'Nothing is owed on it'),
          customer_first: t('import.why.customerFirst', 'No contact named {name} in {product}. Bring in your customers first', { name: text('name') }),
          supplier_first: t('import.why.supplierFirst', 'No contact named {name} in {product}. Bring in your suppliers first', { name: text('name') }),
          not_a_customer: t('import.why.notACustomer', '{name} isn’t marked as a customer', { name: text('name') }),
          sales_no_tax: t('import.why.salesNoTax', 'The books have no standard tax code for sales. Add one, or choose the other way the amounts are written'),
          sales_no_zero_tax: t('import.why.salesNoZeroTax', 'The books have no zero tax code for sales. Add one, or choose the other way the amounts are written'),
          purchases_no_tax: t('import.why.purchasesNoTax', 'The books have no standard tax code for purchases. Add one, or choose the other way the amounts are written'),
          purchases_no_zero_tax: t('import.why.purchasesNoZeroTax', 'The books have no zero tax code for purchases. Add one, or choose the other way the amounts are written'),
          no_bundles: t('import.why.noBundles', 'Bundles don’t come in. Bring in what they hold'),
          sku_wrong: t('import.why.skuWrong', 'The SKU {sku} has characters an SKU can’t have', { sku: text('sku') }),
          date_unreadable: t('import.why.dateUnreadable', 'The date {date} isn’t one {product} can read', { date: text('date') }),
          date_not_real: t('import.why.dateNotReal', 'The date {date} isn’t a real date. Check how dates are written', { date: text('date') }),
          amount_unreadable: t('import.why.amountUnreadable', 'The amount {amount} isn’t a number {product} can read', { amount: text('amount') }),
          amount_decimals: t('import.why.amountDecimals', 'The amount {amount} has more decimals than {currency} has', { amount: text('amount'), currency: text('currency') }),
          no_id: t('import.why.noId', 'Nothing in it says which record it is'),
          same_row: t('import.why.sameRow', 'Same as row {row}', { row: text('row') }),
          brought_in: t('import.why.broughtIn', 'Brought in already'),
          same_record: t('import.why.sameRecord', 'Same record as row {row}', { row: text('row') }),
          no_catalog: t('import.why.noCatalog', 'No catalog'),
          catalog_unknown: t('import.why.catalogUnknown', 'There is no catalog “{catalog}”', { catalog: text('catalog') }),
          no_key: t('import.why.noKey', 'No key'),
          key_wrong: t('import.why.keyWrong', 'A key is up to {max} letters, digits, dots, dashes or underscores, with no spaces', { max: text('max') }),
          same_key: t('import.why.sameKey', 'Same key as row {row}', { row: text('row') }),
          option_archived: t('import.why.optionArchived', 'The option with this key is archived'),
          hours_or_price: t('import.why.hoursOrPrice', 'Give hours or a fixed price, not both'),
          hours_wrong: t('import.why.hoursWrong', '“{hours}” is not a number of hours, such as 30, 1.5 or 1:30', { hours: text('hours') }),
          fixed_price_wrong: t('import.why.fixedPriceWrong', 'The fixed price “{price}” is not an amount in {currency}', { price: text('price'), currency: text('currency') }),
          shared_key_wrong: t('import.why.sharedKeyWrong', 'Shared work is a short key, with no spaces'),
          always_wrong: t('import.why.alwaysWrong', 'Always included is yes or no'),
          option_itself: t('import.why.optionItself', 'An option can’t need or replace itself'),
          option_no_name: t('import.why.optionNoName', 'No name for a new option'),
          option_no_group: t('import.why.optionNoGroup', 'A new option needs its phase or heading'),
          needs_missing: t('import.why.needsMissing', 'It needs “{key}”, which is not in the catalog or in this file', { key: text('key') }),
          replaces_missing: t('import.why.replacesMissing', 'It replaces “{key}”, which is not in the catalog or in this file', { key: text('key') }),
        };
        return own(words, row.why?.code) ?? row.reason ?? '';
      },
    };
  }, [fieldName, language, ownFieldWords, t]);
}
