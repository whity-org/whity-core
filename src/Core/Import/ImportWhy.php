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
        'tax_unknown' => 'There is no sales tax "{tax}" here; write one of the workspace\'s rates, such as 16%, or No tax or Not set',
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
        'supplier_gone' => 'contact_id is not a contact here',
        'no_supplier' => 'No supplier',
        'account_no_name' => 'No account name',
        'account_no_type' => 'No account type',
        'account_type_unknown' => 'The type {type} isn’t one Whity knows',
        'account_number_wrong' => 'The account number {number} is more than {max} letters, digits, dots or dashes',
        'deal_no_name' => 'No deal name',
        'deal_won' => 'Won already; only open deals come in',
        'deal_lost' => 'Lost already; only open deals come in',
        'invoice_no_number' => 'No invoice number',
        'not_an_invoice' => 'Not an invoice ({type})',
        'bills_not_yours' => 'You can’t enter supplier bills',
        'invoice_not_open' => 'It is {status} there; only open invoices come in',
        'invoice_no_contact' => 'No customer or supplier',
        'no_amount' => 'No amount',
        'nothing_owed' => 'Nothing is owed on it',
        'customer_first' => 'No contact named {name} in Whity; bring in your customers first',
        'supplier_first' => 'No contact named {name} in Whity; bring in your suppliers first',
        'not_a_customer' => '{name} is not marked as a customer',
        'sales_no_tax' => 'The books have no standard tax code for sales; add one, or choose the other way the amounts are written',
        'sales_no_zero_tax' => 'The books have no zero tax code for sales; add one, or choose the other way the amounts are written',
        'purchases_no_tax' => 'The books have no standard tax code for purchases; add one, or choose the other way the amounts are written',
        'purchases_no_zero_tax' => 'The books have no zero tax code for purchases; add one, or choose the other way the amounts are written',
        'no_bundles' => 'Bundles don’t come in; bring in what they hold',
        'sku_wrong' => 'The SKU {sku} has characters an SKU can’t have',
        'date_unreadable' => 'The date {date} isn’t one Whity can read',
        'date_not_real' => 'The date {date} isn’t a real date; check how dates are written',
        'amount_unreadable' => 'The amount {amount} isn’t a number Whity can read',
        'amount_decimals' => 'The amount {amount} has more decimals than {currency} has',
        'no_id' => 'Nothing in it says which {label} it is',
        'same_row' => 'Same as row {row}',
        'brought_in' => 'Brought in already',
        'same_record' => 'Same {label} as row {row}',
        'no_catalog' => 'No catalog',
        'catalog_unknown' => 'There is no catalog "{catalog}"',
        'no_key' => 'No key',
        'key_wrong' => 'A key is up to {max} letters, digits, dots, dashes or underscores, with no spaces',
        'same_key' => 'Same key as row {row}',
        'option_archived' => 'The option with this key is archived',
        'hours_or_price' => 'Give hours or a fixed price, not both',
        'hours_wrong' => 'Hours "{hours}" is not a number of hours, such as 30, 1.5 or 1:30',
        'fixed_price_wrong' => 'Fixed price "{price}" is not an amount in {currency}',
        'shared_key_wrong' => 'Shared work is a short key, with no spaces',
        'always_wrong' => 'Always included is yes or no',
        'option_itself' => 'An option can\'t need or replace itself',
        'option_no_name' => 'No name for a new option',
        'option_no_group' => 'A new option needs its phase or heading',
        'needs_missing' => 'It needs "{key}", which is not in the catalog or coming in from this file',
        'replaces_missing' => 'It is instead of "{key}", which is not in the catalog or coming in from this file',
        // The workspace's own fields: `name` is the field's name, `name_ar` its Arabic one.
        'own_not_text' => '{name} must be text',
        'own_long' => '{name} is longer than {max} characters',
        'own_not_number' => '{name} must be a number',
        'own_not_date' => '{name} must be a date, such as 2026-11-12',
        'own_not_yes_no' => '{name} must be yes or no',
        'own_not_choice' => '{name} must be one of: {choices}',
        'own_not_list' => '{name} must be a list of choices',
        'own_choice_unknown' => '"{value}" is not one of the choices for {name}',
        'own_not_person' => '{name} must be someone in this workspace',
        'own_closed' => '{name} can\'t be filled in here',
        'own_gone' => 'That field is no longer there',
        'own_locked' => 'You do not have permission to edit this field',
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
