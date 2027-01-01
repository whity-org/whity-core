'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePaperWords } from '@/components/documents/use-paper-refusal';
import { inventoryErrorText, InventoryRequestError } from '@/lib/inventory/api';

/** What a stock refusal says, by its code; `null` for a code nobody has words for. Sales uses it too: an order moves stock. */
export function useStockWords(): (code: string | null, details: Record<string, unknown>) => string | null {
  const t = useTranslation('admin');

  return useCallback(
    (code, details) => {
      const value = (key: string): string => String(details[key] ?? '');
      const words: Record<string, string> = {
        branch_needed: t('inventory.refused.branchNeeded', 'Choose the branch this place belongs to.'),
        branch_gone: t('inventory.refused.branchGone', 'You don’t work with this branch, or it no longer exists. Choose another one.'),
        other_place: t('inventory.refused.otherPlace', 'This is for the people of the other place to do.'),
        name_invalid: t('inventory.refused.nameInvalid', 'This name isn’t valid. Try a shorter one.'),
        name_needed: t('inventory.refused.nameNeeded', 'Enter a name.'),
        text_too_long: t('inventory.refused.textTooLong', 'This text is too long. The most characters allowed is {limit}.', { limit: value('limit') }),
        unit_gone: t('inventory.refused.unitGone', 'There is no unit “{unit}” here. Choose another one.', { unit: value('unit') }),
        unit_in_use: t('inventory.refused.unitInUse', 'The unit can’t change once the item has stock history. Add the new unit under units instead.'),
        unit_other: t('inventory.refused.unitOther', 'Choose a unit of this workspace other than the item’s own.'),
        unit_twice: t('inventory.refused.unitTwice', 'The unit “{unit}” is there twice.', { unit: value('unit') }),
        too_many_units: t('inventory.refused.tooManyUnits', 'An item can have at most 10 other units.'),
        unit_mismatch: t('inventory.refused.unitMismatch', '“{unit}” can’t be turned into “{base}” for this item.', { unit: value('unit'), base: value('base') }),
        unit_code_invalid: t('inventory.refused.unitCodeInvalid', 'The unit’s code is up to 20 small English letters, digits and _, starting with a letter.'),
        unit_code_taken: t('inventory.refused.unitCodeTaken', 'There is already a unit “{unit}”.', { unit: value('unit') }),
        category_gone: t('inventory.refused.categoryGone', 'This category no longer exists. Choose another one.'),
        shelf_life_invalid: t('inventory.refused.shelfLifeInvalid', 'The shelf life is a whole number of days, 1 or more.'),
        currency_invalid: t('inventory.refused.currencyInvalid', 'Choose the currency again.'),
        variant_needed: t('inventory.refused.variantNeeded', 'An item needs at least one variant.'),
        too_many_variants: t('inventory.refused.tooManyVariants', 'An item has too many variants. The most allowed is {limit}.', { limit: value('limit') }),
        variant_gone: t('inventory.refused.variantGone', 'This variant is no longer part of the item. Reload the page.'),
        too_many_options: t('inventory.refused.tooManyOptions', 'A variant has too many options. The most allowed is {limit}.', { limit: value('limit') }),
        options_differ: t('inventory.refused.optionsDiffer', 'Every variant needs the same options, for example size and colour.'),
        options_needed: t('inventory.refused.optionsNeeded', 'With more than one variant, each needs its options, such as size or colour.'),
        sku_invalid: t('inventory.refused.skuInvalid', 'An SKU is up to 64 English letters, digits and . _ - /'),
        sku_twice: t('inventory.refused.skuTwice', 'The SKU {sku} is used twice.', { sku: value('sku') }),
        sku_taken: t('inventory.refused.skuTaken', 'The SKU {sku} is already used by another item.', { sku: value('sku') }),
        barcode_taken: t('inventory.refused.barcodeTaken', 'The barcode {barcode} is already used.', { barcode: value('barcode') }),
        barcode_invalid: t('inventory.refused.barcodeInvalid', 'A barcode is up to 64 letters and digits.'),
        too_many_barcodes: t('inventory.refused.tooManyBarcodes', 'There are too many barcodes. The most allowed is {limit}.', { limit: value('limit') }),
        serial_has_stock: t('inventory.refused.serialHasStock', '{name} has stock, so serial numbers can’t be turned on: each piece would need its own. Bring its stock to 0 first.', { name: value('name') }),
        has_stock: t('inventory.refused.hasStock', '{name} has stock, so this can’t change now. Bring its stock to 0 first.', { name: value('name') }),
        area_place: t('inventory.refused.areaPlace', 'An area is inside a place. Choose the place.'),
        place_fixed: t('inventory.refused.placeFixed', 'Whity keeps this place itself, so it can’t be changed.'),
        place_gone: t('inventory.refused.placeGone', 'This place no longer exists. Choose another one.'),
        place_closed: t('inventory.refused.placeClosed', 'This place is no longer in use. Choose another one.'),
        same_place: t('inventory.refused.samePlace', 'Choose two different places.'),
        no_batches: t('inventory.refused.noBatches', '{name} doesn’t keep batches. Turn batches on for it first.', { name: value('name') }),
        serial_one: t('inventory.refused.serialOne', '{name} has serial numbers. Enter each piece on its own line.', { name: value('name') }),
        serial_needed: t('inventory.refused.serialNeeded', '{name} has serial numbers. Give the serial number.', { name: value('name') }),
        batch_needed: t('inventory.refused.batchNeeded', '{name} keeps batches. Give the batch code.', { name: value('name') }),
        serial_in_stock: t('inventory.refused.serialInStock', 'The serial number {batch} is already in stock.', { batch: value('batch') }),
        batch_unknown: t('inventory.refused.batchUnknown', 'There is no batch {batch} of {name}.', { batch: value('batch'), name: value('name') }),
        batch_gone: t('inventory.refused.batchGone', 'This isn’t a batch of this item. Choose the batch again.'),
        batch_code_long: t('inventory.refused.batchCodeLong', 'The batch code is too long. The most characters allowed is {limit}.', { limit: value('limit') }),
        expiry_needed: t('inventory.refused.expiryNeeded', '{name} expires. Give the expiry date of batch {batch}.', { name: value('name'), batch: value('batch') }),
        expiry_differs: t('inventory.refused.expiryDiffers', 'Batch {batch} is already here with the expiry date {date}. Use that date, or another batch code.', { batch: value('batch'), date: value('date') }),
        no_lot: t('inventory.refused.noLot', 'There is no batch of {name} here to take from. Choose the batch.', { name: value('name') }),
        too_many_batches: t('inventory.refused.tooManyBatches', 'This takes from too many batches at once. Send it in parts.'),
        date_invalid: t('inventory.refused.dateInvalid', 'That date isn’t valid.'),
        date_future: t('inventory.refused.dateFuture', 'The date can’t be in the future.'),
        item_gone: t('inventory.refused.itemGone', 'This item is no longer here, or it has no stock. Choose another one.'),
        item_archived: t('inventory.refused.itemArchived', '{name} is archived.', { name: value('name') }),
        item_service: t('inventory.refused.itemService', '{name} is a service and has no stock.', { name: value('name') }),
        quantity_zero: t('inventory.refused.quantityZero', 'The quantity has to be more than 0.'),
        quantity_negative: t('inventory.refused.quantityNegative', 'Enter a quantity of 0 or more.'),
        quantity_decimals: t('inventory.refused.quantityDecimals', 'Enter the quantity as a number. The most decimals allowed here is {limit}.', { limit: value('limit') }),
        number_invalid: t('inventory.refused.numberInvalid', 'Enter a number of more than 0, such as 25 or 0.5.'),
        price_invalid: t('inventory.refused.priceInvalid', 'Enter a price of 0 or more.'),
        percent_invalid: t('inventory.refused.percentInvalid', 'The discount and the tax are between 0 and 100 percent.'),
        lines_count: t('inventory.refused.linesCount', 'Add at least one line. The most allowed is {limit}.', { limit: value('limit') }),
        line_gone: t('inventory.refused.lineGone', 'This line is no longer there. Reload the page.'),
        line_closed: t('inventory.refused.lineClosed', '{name} was closed as not coming.', { name: value('name') }),
        over_receipt: t('inventory.refused.overReceipt', 'That is more {name} than was ordered.', { name: value('name') }),
        over_sent: t('inventory.refused.overSent', 'The amount received is between 0 and what was sent.'),
        nothing_received: t('inventory.refused.nothingReceived', 'Receive at least one line.'),
        not_draft: t('inventory.refused.notDraft', 'This is no longer a draft. Reload the page.'),
        decided: t('inventory.refused.decided', 'This has already been decided. Reload the page.'),
        changed_meanwhile: t('inventory.refused.changedMeanwhile', 'Someone else changed this meanwhile. Open it again.'),
        not_approved: t('inventory.refused.notApproved', 'Only an approved order can be received or closed.'),
        partly_received: t('inventory.refused.partlyReceived', 'Part of it has arrived. Close the lines that won’t come instead.'),
        received: t('inventory.refused.received', 'Everything on this order has arrived.'),
        cancelled: t('inventory.refused.cancelled', 'This is already cancelled.'),
        done: t('inventory.refused.done', 'This is done. Undo it from the stock history instead.'),
        not_on_the_way: t('inventory.refused.notOnTheWay', 'Only a transfer on the way can be received.'),
        cancel_transfer: t('inventory.refused.cancelTransfer', 'Transfer {number} is on its way. Cancel the transfer instead.', { number: value('number') }),
        count_closed: t('inventory.refused.countClosed', 'This count is no longer open. Reload the page.'),
        count_empty: t('inventory.refused.countEmpty', 'Count at least one item before finishing.'),
        count_too_big: t('inventory.refused.countTooBig', 'That is too many items for one count. The most allowed is {limit}. Count one category at a time.', { limit: value('limit') }),
        needs_approval: t('inventory.refused.needsApproval', 'This is worth more than the approval value. Send an adjustment instead; it waits for approval.'),
        not_undoable: t('inventory.refused.notUndoable', 'Goods received or delivered can’t be undone here. Adjust the stock instead.'),
        too_old: t('inventory.refused.tooOld', 'A stock change can be undone for 24 hours. Adjust the stock instead.'),
        undo_of_undo: t('inventory.refused.undoOfUndo', 'This is already an undo. Enter the stock again instead.'),
        already_undone: t('inventory.refused.alreadyUndone', 'This stock change was already undone.'),
        reason_needed: t('inventory.refused.reasonNeeded', 'Choose a reason from the list.'),
        reason_code_taken: t('inventory.refused.reasonCodeTaken', 'There is already a reason with the code {reason}.', { reason: value('reason') }),
        reason_code_invalid: t('inventory.refused.reasonCodeInvalid', 'The reason’s code is up to 40 small English letters, digits and _, starting with a letter.'),
        reason_fixed: t('inventory.refused.reasonFixed', 'Whity needs this reason as it is. Add your own instead.'),
        order_up_to_low: t('inventory.refused.orderUpToLow', '“Order up to” has to be at least the reorder level.'),
        supplier_gone: t('inventory.refused.supplierGone', 'This supplier is no longer in your contacts. Choose another one.'),
        not_a_supplier: t('inventory.refused.notASupplier', '{name} isn’t marked as a supplier. Mark them as one on their contact page first.', { name: value('name') }),
        lead_days_invalid: t('inventory.refused.leadDaysInvalid', 'The delivery time is between 0 and 365 days.'),
        route_gone: t('inventory.refused.routeGone', 'The approval route chosen in the settings no longer exists. Choose another one, or none, and try again.'),
        nobody_at_step: t('inventory.refused.nobodyAtStep', 'Nobody can do “{step}” on the approval route now. Ask an administrator to give somebody that role.', { step: value('step') }),
        period_closed: t('inventory.refused.periodClosed', 'The books are closed for that month, so the stock can’t change then.'),
      };
      const own = code !== null && Object.hasOwn(words, code) ? words[code] : null;
      const name = value('name');

      return own === null || name === '' || own.includes(name) ? own : t('inventory.refused.named', '{name}: {problem}', { name, problem: own });
    },
    [t]
  );
}

/**
 * Why a stock change was refused, in the reader’s language (#3480). English
 * readers keep the server's sentence. One item among many is named.
 */
export function useInventoryRefusal(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const words = useStockWords();
  const paper = usePaperWords();

  return useCallback(
    (error) => {
      if (language === null || language === 'en') return inventoryErrorText(error);
      const other = t('inventory.refused.other', 'That didn’t work. Try again.');
      if (!(error instanceof InventoryRequestError)) return other;
      if (error.status === 404) return t('inventory.refused.gone', 'This is no longer here. Reload the page.');

      // Labels and orders print through the documents, whose refusals have their own words.
      const printed = paper(error.details);
      const own = error.code !== null && Object.hasOwn(printed, error.code) ? printed[error.code] : undefined;

      return words(error.code, error.details) ?? own ?? (error.serverMessage === null ? other : inventoryErrorText(error));
    },
    [language, paper, t, words]
  );
}
