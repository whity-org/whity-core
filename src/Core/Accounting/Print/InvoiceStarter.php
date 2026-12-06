<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Print;

/**
 * The template a sales invoice or credit note prints from (WHIT-1542, design
 * section 32 §9.3), in English, in Arabic, or with both side by side: what it
 * is (a tax invoice when the workspace has a tax number), its number and
 * dates, who it is from and for with both tax numbers, the lines with each
 * line's tax, a row per tax rate, the totals with what is paid and still due,
 * the total in words, and the tax authority's reference and QR once the
 * e-invoice is accepted (JoFotara, §7.4). A copy with no e-invoice leaves the
 * QR out.
 *
 * Drawn through the workspace's document theme (its letterhead, logo and
 * colour) until the brand team sends `TplDocInvoice`. The workspace can change
 * it in the editor.
 */
final class InvoiceStarter
{
    public const KEY = 'accounting.invoice';

    public const CREDIT_KEY = 'accounting.credit_note';

    private string $lang = 'en';

    private int $ids = 0;

    /** The starter key for a kind (invoice, credit) in a language: `accounting.invoice.ar`. */
    public static function key(string $kind, string $lang): string
    {
        $key = $kind === 'credit' ? self::CREDIT_KEY : self::KEY;

        return $lang === 'en' ? $key : $key . '.' . $lang;
    }

    /**
     * @param string $kind invoice or credit
     * @param string $lang en, ar or both
     * @return array{kind: string, title: string, lang: string, record_type: string, page: array<string, mixed>,
     *               own_fields: list<array<string, string>>, blocks: list<array<string, mixed>>}
     */
    public function build(string $kind, string $lang): array
    {
        $this->lang = in_array($lang, ['ar', 'both'], true) ? $lang : 'en';
        $this->ids = 0;
        $credit = $kind === 'credit';

        $blocks = [
            ['id' => $this->id(), 'type' => 'heading', 'level' => 1, 'content' => $this->pair('kind', 'What it is', 'نوع المستند')],
            $credit
                ? $this->facts([
                    [['Credit note no.', 'رقم الإشعار'], [$this->f('number', 'Credit note number', 'رقم الإشعار')]],
                    [['Date', 'التاريخ'], $this->dated('issued_on', 'Date', 'التاريخ')],
                    [['For invoice', 'عن الفاتورة'], [$this->f('credits_number', 'Invoice it corrects', 'الفاتورة المعدَّلة')]],
                ])
                : $this->facts([
                    [['Invoice no.', 'رقم الفاتورة'], [$this->f('number', 'Invoice number', 'رقم الفاتورة')]],
                    [['Date', 'التاريخ'], $this->dated('issued_on', 'Invoice date', 'تاريخ الفاتورة')],
                    [['Date of supply', 'تاريخ التوريد'], $this->dated('supply_date', 'Date of supply', 'تاريخ التوريد')],
                    [['Due', 'تاريخ الاستحقاق'], $this->dated('due_date', 'Due date', 'تاريخ الاستحقاق')],
                    [['Payment', 'طريقة الدفع'], $this->pair('payment_type', 'Cash or on credit', 'نقدي أو ذمم')],
                ]),
            $this->facts([
                [['From', 'من'], $this->pair('seller', 'Seller', 'البائع')],
                [['Seller tax no.', 'الرقم الضريبي للبائع'], [$this->f('seller_tax_number', "Seller's tax number", 'الرقم الضريبي للبائع')]],
                [['Bill to', 'إلى'], [$this->f('customer', 'Customer', 'العميل')]],
                [['Customer tax no.', 'الرقم الضريبي للعميل'], [$this->f('customer_tax_number', "Customer's tax number", 'الرقم الضريبي للعميل')]],
            ]),
            $this->labelled(['Address', 'العنوان'], [$this->f('customer_address', "Customer's address", 'عنوان العميل')]),
            $this->para($this->txt($this->t('Amounts in ', 'المبالغ بعملة ', 'Amounts in · المبالغ بعملة ')), $this->f('currency', 'Currency', 'العملة')),
            $this->table(
                [['Description', 'الوصف'], ['Qty', 'الكمية'], ['Unit price', 'سعر الوحدة'], ['Discount', 'الخصم'], ['Before tax', 'قبل الضريبة'], ['Tax', 'الضريبة'], ['Amount', 'المبلغ']],
                [[
                    $this->pair('lines.*.item', 'Item', 'الصنف'),
                    [$this->f('lines.*.quantity', 'Quantity', 'الكمية')],
                    [$this->f('lines.*.unit_price', 'Unit price', 'سعر الوحدة')],
                    [$this->f('lines.*.discount', 'Discount', 'الخصم')],
                    [$this->f('lines.*.net', 'Before tax', 'قبل الضريبة')],
                    [$this->f('lines.*.tax_rate', 'Tax rate', 'نسبة الضريبة'), $this->txt(' '), $this->f('lines.*.tax', 'Tax', 'الضريبة')],
                    [$this->f('lines.*.total', 'With tax', 'مع الضريبة')],
                ]],
                ['start', 'end', 'end', 'end', 'end', 'end', 'end'],
            ),
            $this->table(
                [['Tax', 'الضريبة'], ['Taxed amount', 'المبلغ الخاضع'], ['Tax amount', 'قيمة الضريبة']],
                [[$this->pair('taxes.*.name', 'Tax', 'الضريبة'), [$this->f('taxes.*.net', 'Taxed amount', 'المبلغ الخاضع')], [$this->f('taxes.*.tax', 'Tax amount', 'قيمة الضريبة')]]],
                ['start', 'end', 'end'],
            ),
            $credit
                ? $this->table(
                    [['Before tax', 'قبل الضريبة'], ['Sales tax', 'ضريبة المبيعات'], ['Total credited', 'إجمالي الإشعار']],
                    [[[$this->f('subtotal', 'Before tax', 'قبل الضريبة')], [$this->f('tax', 'Sales tax', 'ضريبة المبيعات')], [$this->f('total', 'Total', 'الإجمالي', true)]]],
                    ['end', 'end', 'end'],
                )
                : $this->table(
                    [['Before tax', 'قبل الضريبة'], ['Discount', 'الخصم'], ['Sales tax', 'ضريبة المبيعات'], ['Total', 'الإجمالي'], ['Paid', 'المدفوع'], ['Still due', 'المتبقي']],
                    [[
                        [$this->f('subtotal', 'Before tax', 'قبل الضريبة')], [$this->f('discount', 'Discount', 'الخصم')], [$this->f('tax', 'Sales tax', 'ضريبة المبيعات')],
                        [$this->f('total', 'Total', 'الإجمالي', true)], [$this->f('paid', 'Paid', 'المدفوع')], [$this->f('due', 'Still due', 'المتبقي', true)],
                    ]],
                    ['end', 'end', 'end', 'end', 'end', 'end'],
                ),
            $this->para(...$this->words()),
            $this->labelled(['Notes', 'ملاحظات'], [$this->f('notes', 'Notes', 'ملاحظات')]),
            $this->labelled(['E-invoice reference', 'مرجع الفاتورة الإلكترونية'], [$this->f('einvoice_ref', 'E-invoice reference', 'مرجع الفاتورة الإلكترونية')]),
            [
                'id' => $this->id(),
                'type' => 'qr',
                'value' => [$this->f('einvoice_qr', "Tax authority's QR", 'رمز الجهة الضريبية')],
                'caption' => [$this->txt($this->t('Reported to the tax authority', 'مُبلَّغ عنها للجهة الضريبية', 'Reported to the tax authority · مُبلَّغ عنها للجهة الضريبية'))],
            ],
            $this->labelled(['Issued by', 'أصدرها'], [$this->f('issued_by', 'Issued by', 'أصدرها')]),
        ];

        return [
            'kind' => 'template',
            'title' => $credit ? $this->t('Credit note', 'إشعار دائن', 'Credit note · إشعار دائن') : $this->t('Invoice', 'فاتورة', 'Invoice · فاتورة'),
            'lang' => $this->lang,
            'record_type' => InvoiceFieldProvider::RECORD_TYPE,
            'page' => ['size' => 'A4', 'marginMm' => 16, 'letterhead' => true],
            'own_fields' => [],
            'blocks' => $blocks,
        ];
    }

    /**
     * Labels in a header row and their values in one row under them.
     *
     * @param list<array{0: array{0: string, 1: string}, 1: list<array<string, mixed>>}> $items
     * @return array<string, mixed>
     */
    private function facts(array $items): array
    {
        return $this->table(
            array_map(static fn (array $item): array => $item[0], $items),
            [array_map(static fn (array $item): array => $item[1], $items)],
            array_fill(0, count($items), 'start'),
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $header
     * @param list<list<list<array<string, mixed>>>> $rows
     * @param list<string> $align
     * @return array<string, mixed>
     */
    private function table(array $header, array $rows, array $align): array
    {
        return [
            'id' => $this->id(),
            'type' => 'table',
            'headerRow' => true,
            'columns' => array_map(static fn (string $a): array => ['align' => $a], $align),
            'rows' => [array_map(fn (array $label): array => [$this->txt($this->label($label))], $header), ...$rows],
        ];
    }

    /**
     * @param array{0: string, 1: string} $label
     * @param list<array<string, mixed>> $value
     * @return array<string, mixed>
     */
    private function labelled(array $label, array $value): array
    {
        return $this->para($this->txt($this->label($label), true), ['type' => 'break'], ...$value);
    }

    /**
     * A field in the document's language, or English then Arabic.
     *
     * @return list<array<string, mixed>>
     */
    private function pair(string $path, string $en, string $ar): array
    {
        return match ($this->lang) {
            'ar' => [$this->f($path . '_ar', $en, $ar)],
            'both' => [$this->f($path, $en, $ar), $this->txt(' · '), $this->f($path . '_ar', $en, $ar)],
            default => [$this->f($path, $en, $ar)],
        };
    }

    /**
     * A date as it is written in the document's language; both languages write it in Arabic second.
     *
     * @return list<array<string, mixed>>
     */
    private function dated(string $path, string $en, string $ar): array
    {
        return $this->pair($path, $en, $ar);
    }

    /** @return list<array<string, mixed>> */
    private function words(): array
    {
        $en = $this->f('total_words_en', 'Total in words', 'الإجمالي كتابةً');
        $ar = $this->f('total_words_ar', 'Total in words', 'الإجمالي كتابةً');

        return match ($this->lang) {
            'ar' => [$ar],
            'both' => [$en, ['type' => 'break'], $ar],
            default => [$en],
        };
    }

    /**
     * @param array<string, mixed> ...$content
     * @return array<string, mixed>
     */
    private function para(array ...$content): array
    {
        return ['id' => $this->id(), 'type' => 'paragraph', 'content' => array_values($content)];
    }

    /** @return array<string, mixed> */
    private function txt(string $text, bool $bold = false): array
    {
        return ['type' => 'text', 'text' => $text] + ($bold ? ['marks' => [['type' => 'bold']]] : []);
    }

    /** @return array<string, mixed> */
    private function f(string $path, string $en, string $ar, bool $bold = false): array
    {
        return ['type' => 'field', 'path' => 'invoice.' . $path, 'label' => $this->lang === 'ar' ? $ar : $en] + ($bold ? ['marks' => [['type' => 'bold']]] : []);
    }

    private function t(string $en, string $ar, string $both): string
    {
        return match ($this->lang) {
            'ar' => $ar,
            'both' => $both,
            default => $en,
        };
    }

    /** @param array{0: string, 1: string} $label */
    private function label(array $label): string
    {
        return $label[0] === $label[1] ? $label[0] : $this->t($label[0], $label[1], $label[0] . " · \u{2067}" . $label[1] . "\u{2069}");
    }

    private function id(): string
    {
        return 'inv' . (++$this->ids);
    }
}
