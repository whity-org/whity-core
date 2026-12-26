<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Print;

use Whity\Core\Inventory\Print\InventoryPrintFields;
use Whity\Core\Money\AmountInWords;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;

/**
 * A sales invoice or credit note as a record type for document templates
 * (WHIT-1542, design section 32 §9.3): `{{invoice.number}}`, who it is from
 * and for with both tax numbers, its dates, its lines and a row per tax code
 * (`invoice.lines.*.item`, `invoice.taxes.*.name`), the totals with what is
 * paid and still due in the invoice's own currency (CU.1-CU.4), and, once the
 * tax authority accepted it, the e-invoice reference and QR (JoFotara, §7.4).
 *
 * Supplier bills are the supplier's paper and are not printed here.
 *
 * Reading one needs `invoices:read`.
 *
 * @i18n-keys documents
 *   fields.invoice.record = Invoice
 *   fields.invoice.group = Invoice
 *   fields.invoice.lines = Invoice lines
 *   fields.invoice.taxes = Tax by rate
 *   fields.invoice.kind = What it is
 *   fields.invoice.kindAr = What it is (Arabic)
 *   fields.invoice.number = Invoice number
 *   fields.invoice.creditsNumber = Invoice it corrects
 *   fields.invoice.issuedOn = Invoice date
 *   fields.invoice.issuedOnAr = Invoice date (Arabic)
 *   fields.invoice.supplyDate = Date of supply
 *   fields.invoice.supplyDateAr = Date of supply (Arabic)
 *   fields.invoice.dueDate = Due date
 *   fields.invoice.dueDateAr = Due date (Arabic)
 *   fields.invoice.paymentType = Cash or on credit
 *   fields.invoice.paymentTypeAr = Cash or on credit (Arabic)
 *   fields.invoice.seller = Seller
 *   fields.invoice.sellerAr = Seller (Arabic)
 *   fields.invoice.sellerTaxNumber = Seller's tax number
 *   fields.invoice.customer = Customer
 *   fields.invoice.customerAddress = Customer's address
 *   fields.invoice.customerTaxNumber = Customer's tax number
 *   fields.invoice.customerPhone = Customer's phone
 *   fields.invoice.customerEmail = Customer's email
 *   fields.invoice.currency = Currency
 *   fields.invoice.subtotal = Before tax
 *   fields.invoice.discount = Discount
 *   fields.invoice.tax = Sales tax
 *   fields.invoice.total = Total
 *   fields.invoice.paid = Paid
 *   fields.invoice.credited = Credited
 *   fields.invoice.due = Still due
 *   fields.invoice.totalWordsEn = Total in words (English)
 *   fields.invoice.totalWordsAr = Total in words (Arabic)
 *   fields.invoice.notes = Notes
 *   fields.invoice.issuedBy = Issued by
 *   fields.invoice.einvoiceRef = E-invoice reference
 *   fields.invoice.einvoiceUuid = E-invoice id
 *   fields.invoice.einvoiceQr = Tax authority's QR
 *   fields.invoice.lineItem = Item (a row each)
 *   fields.invoice.lineItemAr = Item in Arabic (a row each)
 *   fields.invoice.lineQuantity = Quantity (a row each)
 *   fields.invoice.lineUnitPrice = Unit price (a row each)
 *   fields.invoice.lineDiscount = Discount (a row each)
 *   fields.invoice.lineTaxRate = Tax rate (a row each)
 *   fields.invoice.lineTax = Tax (a row each)
 *   fields.invoice.lineNet = Before tax (a row each)
 *   fields.invoice.lineTotal = With tax (a row each)
 *   fields.invoice.lineCount = Number of lines
 *   fields.invoice.taxName = Tax (a row each)
 *   fields.invoice.taxNameAr = Tax in Arabic (a row each)
 *   fields.invoice.taxNet = Taxed amount (a row each)
 *   fields.invoice.taxAmount = Tax amount (a row each)
 *   fields.invoice.taxCount = Number of tax rates
 */
final class InvoiceFieldProvider extends InventoryPrintFields
{
    public const RECORD_TYPE = 'accounting.invoice';

    /** The kinds that print here: a sales invoice and its credit note. */
    public const KINDS = ['sale', 'sale_credit'];

    private const HEAD = [
        'kind' => ['fields.invoice.kind', 'What it is', 'Tax invoice'],
        'kind_ar' => ['fields.invoice.kindAr', 'What it is (Arabic)', 'فاتورة ضريبية'],
        'number' => ['fields.invoice.number', 'Invoice number', 'INV-2026-0042'],
        'credits_number' => ['fields.invoice.creditsNumber', 'Invoice it corrects', 'INV-2026-0040'],
        'issued_on' => ['fields.invoice.issuedOn', 'Invoice date', '6 December 2026'],
        'issued_on_ar' => ['fields.invoice.issuedOnAr', 'Invoice date (Arabic)', '2026-12-06'],
        'supply_date' => ['fields.invoice.supplyDate', 'Date of supply', '5 December 2026'],
        'supply_date_ar' => ['fields.invoice.supplyDateAr', 'Date of supply (Arabic)', '2026-12-05'],
        'due_date' => ['fields.invoice.dueDate', 'Due date', '5 January 2027'],
        'due_date_ar' => ['fields.invoice.dueDateAr', 'Due date (Arabic)', '2027-01-05'],
        'payment_type' => ['fields.invoice.paymentType', 'Cash or on credit', 'On credit'],
        'payment_type_ar' => ['fields.invoice.paymentTypeAr', 'Cash or on credit (Arabic)', 'ذمم'],
        'seller' => ['fields.invoice.seller', 'Seller', 'Example Bakery'],
        'seller_ar' => ['fields.invoice.sellerAr', 'Seller (Arabic)', 'مخبز المثال'],
        'seller_tax_number' => ['fields.invoice.sellerTaxNumber', "Seller's tax number", '12345678'],
        'customer' => ['fields.invoice.customer', 'Customer', 'Example Café'],
        'customer_address' => ['fields.invoice.customerAddress', "Customer's address", 'Rainbow Street 21, Amman'],
        'customer_tax_number' => ['fields.invoice.customerTaxNumber', "Customer's tax number", '87654321'],
        'customer_phone' => ['fields.invoice.customerPhone', "Customer's phone", '+96265550101'],
        'customer_email' => ['fields.invoice.customerEmail', "Customer's email", 'orders@example.com'],
        'currency' => ['fields.invoice.currency', 'Currency', 'JOD'],
        'subtotal' => ['fields.invoice.subtotal', 'Before tax', 'JOD 100.000'],
        'discount' => ['fields.invoice.discount', 'Discount', 'JOD 5.000'],
        'tax' => ['fields.invoice.tax', 'Sales tax', 'JOD 16.000'],
        'total' => ['fields.invoice.total', 'Total', 'JOD 116.000'],
        'paid' => ['fields.invoice.paid', 'Paid', 'JOD 50.000'],
        'credited' => ['fields.invoice.credited', 'Credited', 'JOD 0.000'],
        'due' => ['fields.invoice.due', 'Still due', 'JOD 66.000'],
        'total_words_en' => ['fields.invoice.totalWordsEn', 'Total in words (English)', 'One hundred sixteen Jordanian dinars'],
        'total_words_ar' => ['fields.invoice.totalWordsAr', 'Total in words (Arabic)', 'مئة وستة عشر دينارًا أردنيًا'],
        'notes' => ['fields.invoice.notes', 'Notes', 'Thank you for your order.'],
        'issued_by' => ['fields.invoice.issuedBy', 'Issued by', 'Ahmad Khalil'],
        'einvoice_ref' => ['fields.invoice.einvoiceRef', 'E-invoice reference', 'JOF-2026-000042'],
        'einvoice_uuid' => ['fields.invoice.einvoiceUuid', 'E-invoice id', '6f1c…'],
        'einvoice_qr' => ['fields.invoice.einvoiceQr', "Tax authority's QR", 'AQ…'],
    ];

    private const LINES = [
        'lines.*.item' => ['fields.invoice.lineItem', 'Item (a row each)', 'Birthday cake, large'],
        'lines.*.item_ar' => ['fields.invoice.lineItemAr', 'Item in Arabic (a row each)', 'كعكة عيد ميلاد، كبيرة'],
        'lines.*.quantity' => ['fields.invoice.lineQuantity', 'Quantity (a row each)', '2 pc'],
        'lines.*.unit_price' => ['fields.invoice.lineUnitPrice', 'Unit price (a row each)', 'JOD 45.000'],
        'lines.*.discount' => ['fields.invoice.lineDiscount', 'Discount (a row each)', '10%'],
        'lines.*.tax_rate' => ['fields.invoice.lineTaxRate', 'Tax rate (a row each)', '16%'],
        'lines.*.tax' => ['fields.invoice.lineTax', 'Tax (a row each)', 'JOD 12.960'],
        'lines.*.net' => ['fields.invoice.lineNet', 'Before tax (a row each)', 'JOD 81.000'],
        'lines.*.total' => ['fields.invoice.lineTotal', 'With tax (a row each)', 'JOD 93.960'],
        'lines.count' => ['fields.invoice.lineCount', 'Number of lines', '3'],
        'taxes.*.name' => ['fields.invoice.taxName', 'Tax (a row each)', 'Sales tax 16%'],
        'taxes.*.name_ar' => ['fields.invoice.taxNameAr', 'Tax in Arabic (a row each)', 'ضريبة المبيعات 16%'],
        'taxes.*.net' => ['fields.invoice.taxNet', 'Taxed amount (a row each)', 'JOD 100.000'],
        'taxes.*.tax' => ['fields.invoice.taxAmount', 'Tax amount (a row each)', 'JOD 16.000'],
        'taxes.count' => ['fields.invoice.taxCount', 'Number of tax rates', '2'],
    ];

    public function recordType(): string
    {
        return self::RECORD_TYPE;
    }

    public function recordLabel(): string
    {
        return $this->labels->get('fields.invoice.record', 'Invoice');
    }

    public function groups(int $tenantId): array
    {
        return [
            ['group' => $this->labels->get('fields.invoice.group', 'Invoice'), 'items' => $this->items('invoice', self::HEAD, $tenantId)],
            ['group' => $this->labels->get('fields.invoice.lines', 'Invoice lines'), 'items' => $this->items('invoice', self::LINES, $tenantId)],
        ];
    }

    public function values(int $tenantId, int $callerId, callable $hasPermission, ?string $recordId): ?array
    {
        $id = $recordId !== null ? self::digits($recordId) : null;
        if ($id === null || !$hasPermission(CorePermissions::INVOICES_READ)) {
            return null;
        }
        $i = $this->one(
            "SELECT i.kind, i.number, i.status, i.issue_date, i.supply_date, i.due_date, i.payment_terms_days, i.currency,
                    i.subtotal_minor, i.discount_minor, i.tax_minor, i.total_minor, i.paid_minor, i.credited_minor, i.notes,
                    i.einvoice_status, i.einvoice_uuid, i.einvoice_ref, i.einvoice_qr, i.issued_by_profile_id, i.created_by_profile_id,
                    o.number AS credits_number,
                    c.name AS customer, c.address, c.tax_number, c.phone, c.mobile, c.email
               FROM acc_invoices i
               JOIN contacts c ON c.tenant_id = i.tenant_id AND c.id = i.contact_id
               LEFT JOIN acc_invoices o ON o.tenant_id = i.tenant_id AND o.id = i.credits_invoice_id
              WHERE i.tenant_id = :tenant_id AND i.id = :id AND i.kind IN ('sale', 'sale_credit')",
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($i === null) {
            return null;
        }
        $currency = (string) $i['currency'];
        $total = (int) $i['total_minor'];
        $credit = $i['kind'] === 'sale_credit';
        $open = in_array($i['status'], ['issued', 'partly_paid'], true);
        $due = $open ? max(0, $total - (int) $i['paid_minor'] - (int) $i['credited_minor']) : 0;
        $seller = $this->seller($tenantId);
        $number = self::text($i['number']);
        // Jordan: a seller registered for sales tax issues a tax invoice (design section 32 §7.4).
        [$kind, $kindAr] = $credit ? ['Credit note', 'إشعار دائن'] : ($seller['tax_number'] !== null ? ['Tax invoice', 'فاتورة ضريبية'] : ['Invoice', 'فاتورة']);
        $cash = (int) $i['payment_terms_days'] === 0;
        $accepted = $i['einvoice_status'] === 'accepted';
        $discount = (int) $i['discount_minor'];

        $months = $this->arabicMonths($tenantId);
        $values = [
            'invoice.kind' => $kind,
            'invoice.kind_ar' => $kindAr,
            'invoice.number' => $number,
            'invoice.credits_number' => self::text($i['credits_number']),
            'invoice.issued_on' => self::date($i['issue_date']),
            'invoice.issued_on_ar' => self::date($i['issue_date'], $months),
            'invoice.supply_date' => self::date($i['supply_date']),
            'invoice.supply_date_ar' => self::date($i['supply_date'], $months),
            'invoice.due_date' => $credit ? null : self::date($i['due_date']),
            'invoice.due_date_ar' => $credit ? null : self::date($i['due_date'], $months),
            'invoice.payment_type' => $credit ? null : ($cash ? 'Cash' : 'On credit'),
            'invoice.payment_type_ar' => $credit ? null : ($cash ? 'نقدي' : 'ذمم'),
            'invoice.seller' => $seller['name'],
            'invoice.seller_ar' => $seller['name_ar'],
            'invoice.seller_tax_number' => $seller['tax_number'],
            'invoice.customer' => self::text($i['customer']),
            'invoice.customer_address' => self::text($i['address']),
            'invoice.customer_tax_number' => self::text($i['tax_number']),
            'invoice.customer_phone' => self::text($i['phone']) ?? self::text($i['mobile']),
            'invoice.customer_email' => self::text($i['email']),
            'invoice.currency' => $currency,
            'invoice.subtotal' => self::money((int) $i['subtotal_minor'], $currency),
            'invoice.discount' => $discount !== 0 ? self::money($discount, $currency) : null,
            'invoice.tax' => self::money((int) $i['tax_minor'], $currency),
            'invoice.total' => self::money($total, $currency),
            'invoice.paid' => $credit ? null : self::money((int) $i['paid_minor'], $currency),
            'invoice.credited' => !$credit && (int) $i['credited_minor'] !== 0 ? self::money((int) $i['credited_minor'], $currency) : null,
            'invoice.due' => $credit ? null : self::money($due, $currency),
            'invoice.total_words_en' => AmountInWords::write($total, $currency, 'en'),
            'invoice.total_words_ar' => AmountInWords::write($total, $currency, 'ar'),
            'invoice.notes' => self::text($i['notes']),
            'invoice.issued_by' => $this->personName($i['issued_by_profile_id'] ?? $i['created_by_profile_id']),
            'invoice.einvoice_ref' => $accepted ? self::text($i['einvoice_ref']) : null,
            'invoice.einvoice_uuid' => $accepted ? self::text($i['einvoice_uuid']) : null,
            'invoice.einvoice_qr' => $accepted ? self::text($i['einvoice_qr']) : null,
        ];

        $lines = $this->rows(
            'SELECT l.description, l.quantity, l.quantity_decimals, l.unit_price_minor, l.discount_bp, l.net_minor, l.tax_minor, l.total_minor,
                    t.rate_bp, i.name, i.names, u.code AS unit
               FROM acc_invoice_lines l
               JOIN acc_tax_codes t ON t.tenant_id = l.tenant_id AND t.id = l.tax_code_id
               LEFT JOIN inv_variants v ON v.tenant_id = l.tenant_id AND v.id = l.variant_id
               LEFT JOIN inv_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
               LEFT JOIN inv_units u ON u.tenant_id = l.tenant_id AND u.id = l.unit_id
              WHERE l.tenant_id = :tenant_id AND l.invoice_id = :invoice_id
              ORDER BY l.line_no, l.id',
            [':tenant_id' => $tenantId, ':invoice_id' => $id]
        );
        foreach ($lines as $n => $l) {
            $p = 'invoice.lines.' . ($n + 1) . '.';
            // A line's own words win; a line that only repeats the item's name prints it in each language.
            $own = self::text($l['description']);
            if ($l['name'] !== null) {
                [$en, $ar] = self::names($l['names'], (string) $l['name']);
                $named = $own === null || $own === $en || $own === $ar;
                $values[$p . 'item'] = $named ? self::text($en) : $own;
                $values[$p . 'item_ar'] = $named ? self::text($ar) : $own;
            } else {
                $values[$p . 'item'] = $own;
                $values[$p . 'item_ar'] = $own;
            }
            $values[$p . 'quantity'] = self::quantity((int) $l['quantity'], (int) $l['quantity_decimals'], (string) ($l['unit'] ?? ''));
            $values[$p . 'unit_price'] = self::money((int) $l['unit_price_minor'], $currency);
            $values[$p . 'discount'] = (int) $l['discount_bp'] > 0 ? self::percent((int) $l['discount_bp']) : null;
            $values[$p . 'tax_rate'] = self::percent((int) $l['rate_bp']);
            $values[$p . 'tax'] = self::money((int) $l['tax_minor'], $currency);
            $values[$p . 'net'] = self::money((int) $l['net_minor'], $currency);
            $values[$p . 'total'] = self::money((int) $l['total_minor'], $currency);
        }
        $values['invoice.lines.count'] = (string) count($lines);

        // One row per tax code: what was taxed at it and the tax (the return reads the same split).
        $taxes = $this->rows(
            'SELECT t.code, t.name, t.names, SUM(l.net_minor) AS net_minor, SUM(l.tax_minor) AS tax_minor
               FROM acc_invoice_lines l
               JOIN acc_tax_codes t ON t.tenant_id = l.tenant_id AND t.id = l.tax_code_id
              WHERE l.tenant_id = :tenant_id AND l.invoice_id = :invoice_id
              GROUP BY t.id, t.code, t.name, t.names
              ORDER BY MIN(l.line_no)',
            [':tenant_id' => $tenantId, ':invoice_id' => $id]
        );
        foreach ($taxes as $n => $t) {
            $p = 'invoice.taxes.' . ($n + 1) . '.';
            [$en, $ar] = self::names($t['names'], (string) $t['name']);
            $values[$p . 'name'] = $en;
            $values[$p . 'name_ar'] = $ar;
            $values[$p . 'net'] = self::money((int) $t['net_minor'], $currency);
            $values[$p . 'tax'] = self::money((int) $t['tax_minor'], $currency);
        }
        $values['invoice.taxes.count'] = (string) count($taxes);

        return ['label' => ($number ?? ($credit ? 'Draft credit note' : 'Draft invoice')) . ' · ' . (string) $i['customer'], 'values' => $values];
    }

    public function records(int $tenantId, int $callerId, callable $hasPermission, string $query, int $limit): array
    {
        if (!$hasPermission(CorePermissions::INVOICES_READ)) {
            return [];
        }
        $q = trim($query);
        $rows = $this->rows(
            "SELECT i.id, i.number, c.name FROM acc_invoices i JOIN contacts c ON c.tenant_id = i.tenant_id AND c.id = i.contact_id
              WHERE i.tenant_id = :tenant_id AND i.kind IN ('sale', 'sale_credit')
                AND (:q = '' OR LOWER(COALESCE(i.number, '')) LIKE :like_number OR LOWER(c.name) LIKE :like_name)
              ORDER BY i.id DESC LIMIT " . max(1, min($limit, 50)),
            [':tenant_id' => $tenantId, ':q' => $q, ':like_number' => '%' . mb_strtolower($q) . '%', ':like_name' => '%' . mb_strtolower($q) . '%']
        );

        return array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'label' => ($r['number'] ?? 'Draft') . ' · ' . $r['name'],
        ], $rows);
    }

    /**
     * Who the invoice is from: the workspace's company (rule 6.7), else its name.
     *
     * @return array{name: ?string, name_ar: ?string, tax_number: ?string}
     */
    private function seller(int $tenantId): array
    {
        $effective = [];
        try {
            $effective = $this->settings?->effective($tenantId) ?? [];
        } catch (\Throwable) {
        }
        $name = self::text($effective[SettingsRegistry::COMPANY_NAME] ?? null);
        if ($name === null) {
            $row = $this->one('SELECT name FROM tenants WHERE id = :id', [':id' => $tenantId]);
            $name = self::text($row['name'] ?? null);
        }

        return [
            'name' => $name,
            'name_ar' => self::text($effective[SettingsRegistry::COMPANY_NAME_AR] ?? null) ?? $name,
            'tax_number' => self::text($effective[SettingsRegistry::COMPANY_TAX_ID] ?? null),
        ];
    }

    /** "16%", "12.5%": basis points as a percentage, Western digits. */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') . '%';
    }
}
