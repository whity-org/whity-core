<?php

declare(strict_types=1);

namespace Whity\Core\Import;

/**
 * Why an import leaves a row out: an English sentence, for the file of skipped rows
 * and for whoever calls the API, and a fixed code with its values, which the import
 * screen words in the reader's language (#3480).
 *
 * A row checked before the codes were kept has the sentence only.
 */
final class ImportWhy
{
    /** @var array<string, string> code => the sentence, with its values in braces */
    public const ROWS = [
        'no_name' => 'No name',
        'up_to_date' => 'Already up to date',
        'too_long' => '{label} is longer than {max} characters',
        'email_wrong' => 'The email address doesn\'t look right',
        'number_wrong' => 'The {label} number doesn\'t look right',
        'role_unknown' => 'Customer or supplier is not one Whity understands',
        'same_contact' => 'Same contact as row {row}',
        'no_sku' => 'No SKU',
        'sku_long' => 'The SKU is longer than {max} characters',
        'same_item' => 'Same item as row {row}',
        'same_item_supplier' => 'Same item and supplier as row {row}',
        'same_item_place' => 'Same item and place as row {row}',
        'variant_no_item' => 'A variant needs its item\'s name or group, to know which item it belongs to',
        'variant_no_option' => 'Every variant needs its {option}',
        'option_long' => '{option} is longer than {max} characters',
        'same_options' => 'Same {label} as row {row}',
        'group_mixed' => 'These rows have the same item name or group, but their SKUs belong to different items',
        'variants_many' => 'An item can have at most {max} variants',
        'variants_plain' => '{name}\'s variants are by nothing yet; this file has {label}',
        'variants_other' => '{name}\'s variants are by {has}; this file has {label}',
        'variant_first' => '{name} has one variant ({sku}) with no {label}; add a row for it too',
        'item_no_name' => 'No name for a new item',
        'unit_unknown' => 'There is no unit "{unit}"; add it under Units first',
        'barcode_taken' => 'The barcode belongs to another item',
        'item_archived' => 'The item with this SKU is archived',
        'amount_wrong' => '{label} is not an amount in {currency}',
        'amount_below_zero' => '{label} can\'t be below zero',
        'kind_unknown' => 'The kind is not one Whity understands (stocked, consumable or service)',
        'item_unknown' => 'No item has this SKU; import the items first',
        'service_no_stock' => 'A service has no stock',
        'place_unknown' => 'There is no place called "{place}"',
        'no_place' => 'No place',
        'quantity_wrong' => 'The quantity is not a number above zero',
        'needs_approval' => 'This item already has stock history at this place, and the amount needs approval; send an adjustment instead',
        'service_no_price' => 'A service has no supplier price',
        'currency_wrong' => 'The currency is a 3-letter code, like USD',
        'unit_mismatch' => 'The unit "{unit}" doesn\'t convert to {base} for this item',
        'min_wrong' => 'The least they take is not a quantity in {unit}',
        'lead_days_wrong' => 'Lead days is a whole number from 0 to 365',
        'preferred_wrong' => 'Preferred is yes or no',
        'supplier_unknown' => 'There is no contact called "{name}"; add the supplier first',
        'supplier_twice' => 'More than one contact is called "{name}"; give them different names, or choose the supplier for the whole file',
        'not_a_supplier' => '{name} is not marked as a supplier; mark them as one on their contact page first',
        'no_supplier' => 'No supplier',
    ];

    /**
     * A row left out, as a plan keeps it.
     *
     * `field` among the values is the key of the column's field: the screen has its
     * name, so only the English sentence needs `label`.
     *
     * @param array<string, int|string> $values
     * @return array{action: 'skip', reason: string, why: array<string, int|string>}
     */
    public static function skip(string $code, array $values = [], string $label = ''): array
    {
        $words = ['{label}' => $label];
        foreach ($values as $name => $value) {
            $words['{' . $name . '}'] = (string) $value;
        }

        return ['action' => 'skip', 'reason' => strtr(self::ROWS[$code], $words), 'why' => ['code' => $code] + $values];
    }
}
