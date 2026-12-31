'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useStockWords } from '@/components/inventory/use-inventory-refusal';
import { CatalogueRequestError } from '@/lib/catalogue/api';

/** Why the menu, a coupon or the opening hours could not be changed, in the reader’s language (#3480). */
export function useCatalogueErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const stockWords = useStockWords();

  return useCallback(
    (error) => {
      if (language === null || language === 'en') return error instanceof Error ? error.message : String(error);
      const failed = t('catalogue.refused.failed', 'This did not work. Try again.');
      if (!(error instanceof CatalogueRequestError)) return failed;
      if (error.status === 404) return t('catalogue.refused.gone', 'This is not here any more. Load the page again.');
      const value = (key: string): string => String(error.details[key] ?? '');
      const words: Record<string, string> = {
        no_such_step: t('catalogue.refused.noSuchStep', 'It can’t go there from where it is now. Load the page again.'),
        forbidden: t('catalogue.refused.forbidden', 'You can’t do this here.'),
        needs_reason: t('catalogue.refused.needsReason', 'Say why in a few words, up to 500 characters.'),
        guarded: t('catalogue.refused.guarded', 'Its item is archived in Inventory. Bring it back there first.'),
        conflict: t('catalogue.refused.conflict', 'It changed while you were looking at it. Look again and try once more.'),
        text_empty: t('catalogue.refused.textEmpty', 'Write something here first.'),
        text_long: t('catalogue.refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
        addons_many: t('catalogue.refused.addonsMany', 'Choose at most {max} different groups of add-ons.', { max: value('max') }),
        addons_gone: t('catalogue.refused.addonsGone', 'One of these add-ons is not here any more. Choose again.'),
        addons_currency: t('catalogue.refused.addonsCurrency', 'These add-ons are priced in {theirs}, and this is sold in {ours}.', { theirs: value('theirs'), ours: value('ours') }),
        choices_many: t('catalogue.refused.choicesMany', 'A group has from 1 to {max} choices.', { max: value('max') }),
        choice_gone: t('catalogue.refused.choiceGone', 'One of these choices is not in the group any more. Load the page again.'),
        price_wrong: t('catalogue.refused.priceWrong', 'Type a price of 0 or more.'),
        stock_item_gone: t('catalogue.refused.stockItemGone', 'The item to take from stock is not here any more. Choose another one.'),
        fewest_choices: t('catalogue.refused.fewestChoices', 'The fewest choices is from 0 to {max}.', { max: value('max') }),
        most_choices: t('catalogue.refused.mostChoices', 'The most choices is at least 1, and not less than the fewest. Leave it empty for no limit.'),
        photos_many: t('catalogue.refused.photosMany', 'The most photos allowed is {max}. Remove one first.', { max: value('max') }),
        photo_large: t('catalogue.refused.photoLarge', 'A photo can be up to 10 MB.'),
        photo_kind: t('catalogue.refused.photoKind', 'Choose a JPEG, PNG or WebP photo, at most {max} pixels on a side.', { max: value('max') }),
        photo_not_sent: t('catalogue.refused.photoNotSent', 'The photo didn’t arrive. Try again, or choose a smaller one.'),
        no_storage: t('catalogue.refused.noStorage', 'Photos can’t be kept here right now. Try again later.'),
        photo_not_kept: t('catalogue.refused.photoNotKept', 'The photo could not be kept. Try again.'),
        price_needed: t('catalogue.refused.priceNeeded', 'Type what it costs.'),
        currency_kept: t('catalogue.refused.currencyKept', 'Its currency can’t change. Make a new one to sell in another currency.'),
        needs_items: t('catalogue.refused.needsItems', 'You can sell items that are already there, but not add new ones. Ask someone who keeps the items.'),
        item_gone: t('catalogue.refused.itemGone', 'This item is not here any more. Choose another one.'),
        variant_gone: t('catalogue.refused.variantGone', 'The item no longer has this variant. Choose another one.'),
        pricing_gone: t('catalogue.refused.pricingGone', 'This way of pricing is not here any more. Choose another one.'),
        section_gone: t('catalogue.refused.sectionGone', 'This section is not here any more. Choose another one.'),
        sold_whole_unit: t('catalogue.refused.soldWholeUnit', 'The item is counted in {unit}, which can’t be sold in parts.', { unit: value('unit') }),
        sold_whole: t('catalogue.refused.soldWhole', 'This is sold whole, so use a whole number.'),
        most_under_least: t('catalogue.refused.mostUnderLeast', 'The most someone can buy can’t be less than the least.'),
        kind_needed: t('catalogue.refused.kindNeeded', 'Choose a code, an automatic offer or free delivery.'),
        code_needed: t('catalogue.refused.codeNeeded', 'Type the code people will use.'),
        code_not_allowed: t('catalogue.refused.codeNotAllowed', 'An automatic offer has no code.'),
        code_wrong: t('catalogue.refused.codeWrong', 'A code is 3 to 32 English letters and digits, such as WELCOME10.'),
        code_taken: t('catalogue.refused.codeTaken', 'Another coupon has this code. Choose a different one.'),
        free_delivery_amount: t('catalogue.refused.freeDeliveryAmount', 'Free delivery has no amount.'),
        off_needed: t('catalogue.refused.offNeeded', 'Say how much comes off: a percentage or an amount.'),
        percent_range: t('catalogue.refused.percentRange', 'The percentage is from 0.01% to 100%.'),
        amount_wrong: t('catalogue.refused.amountWrong', 'Type an amount of more than 0.'),
        minimum_wrong: t('catalogue.refused.minimumWrong', 'Type a minimum of more than 0, or leave it empty.'),
        limit_wrong: t('catalogue.refused.limitWrong', 'A limit is a whole number of 1 or more. Leave it empty for no limit.'),
        ends_first: t('catalogue.refused.endsFirst', 'It ends before it starts. Check the days.'),
        time_wrong: t('catalogue.refused.timeWrong', 'Choose the day again.'),
        targets_many: t('catalogue.refused.targetsMany', 'You chose too many. The most allowed is {max}.', { max: value('max') }),
        target_gone: t('catalogue.refused.targetGone', 'One of the sections or items you chose is not on the menu any more. Choose again.'),
        condition_gone: t('catalogue.refused.conditionGone', 'One of these conditions is not here any more. Load the page again.'),
        hours_wrong: t('catalogue.refused.hoursWrong', 'Check the hours. A time is missing or wrong, two times overlap, or a day is there twice.'),
        hours_many: t('catalogue.refused.hoursMany', 'There are too many times. The most allowed is {max}.', { max: value('max') }),
      };
      // A new item for the menu is made in the stock, which refuses with codes of its own.
      const said = error.code === null ? null : (words[error.code] ?? stockWords(error.code, error.details));

      return said ?? (error.said ? error.message : failed);
    },
    [language, stockWords, t]
  );
}
