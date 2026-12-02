<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Print;

/**
 * The template a proposal prints from (WHIT-1480, design section 44 §10.1,
 * PQ.18, Q7), in English, in Arabic, or with both languages side by side:
 * who it is from and for, the options under their phase, the totals, what
 * each phase costs, running costs, terms, a place to sign each phase, and
 * Annex A with the full scope. The QR opens the same scope online.
 *
 * Drawn through the document theme until the brand team sends
 * `TplDocProposal` (§14). The workspace can change it in the editor.
 */
final class ProposalStarter
{
    public const KEY = 'proposals.proposal';

    private string $lang = 'en';

    private int $ids = 0;

    /** The starter key in a language: `proposals.proposal.ar`. */
    public static function key(string $lang): string
    {
        return $lang === 'en' ? self::KEY : self::KEY . '.' . $lang;
    }

    /**
     * @param string $lang en, ar or both
     * @return array{kind: string, title: string, lang: string, record_type: string, page: array<string, mixed>,
     *               own_fields: list<array<string, string>>, blocks: list<array<string, mixed>>}
     */
    public function build(string $lang): array
    {
        $this->lang = in_array($lang, ['ar', 'both'], true) ? $lang : 'en';
        $this->ids = 0;
        $end = 'end';
        $start = 'start';
        $hours = [$this->f('rows.*.hours', 'Hours', 'الساعات')];
        $amount = fn (string $column, string $en, string $ar): array => [$this->f('rows.*.' . $column, $en, $ar)];

        $blocks = [
            $this->heading(['title'], null),
            $this->table(
                [['Proposal no.', 'رقم العرض'], ['Prepared for', 'مقدَّم إلى'], ['Date', 'التاريخ'], ['Valid until', 'صالح حتى']],
                [[
                    [$this->f('number', 'Proposal number', 'رقم العرض')],
                    [$this->f('customer', 'Customer', 'العميل')],
                    [$this->f($this->dated('issued_on'), 'Proposal date', 'تاريخ العرض')],
                    [$this->f($this->dated('valid_until'), 'Valid until', 'صالح حتى')],
                ]],
                [$start, $start, $start, $start],
            ),
            $this->heading(null, ['Options and prices', 'البنود والأسعار']),
            $this->para($this->txt($this->t('Amounts in ', 'المبالغ بعملة ', 'Amounts in · المبالغ بعملة ')), $this->f('currency', 'Currency', 'العملة')),
            $this->table(
                [['#', '#'], ['Option', 'البند'], ['Hours', 'الساعات'], ['Price', 'السعر'], ['Shared work', 'عمل مشترك'], ['Credit', 'الرصيد'], ['Net', 'الصافي']],
                [[
                    [$this->f('rows.*.no', 'Number', 'الرقم')], $this->pair('rows.*.option', 'Option', 'البند'), $hours,
                    $amount('price', 'Price', 'السعر'), $amount('shared', 'Shared work', 'عمل مشترك'), $amount('credit', 'Credit', 'الرصيد'), $amount('net', 'Net', 'الصافي'),
                ]],
                [$start, $start, $end, $end, $end, $end, $end],
            ),
            $this->table(
                [['Total', 'الإجمالي'], ['Amount', 'المبلغ']],
                [[$this->pair('totals.*.label', 'Total line', 'سطر الإجمالي'), [$this->f('totals.*.amount', 'Amount', 'المبلغ')]]],
                [$start, $end],
            ),
            $this->para(...$this->words()),
            $this->heading(null, ['Each phase', 'كل مرحلة']),
            $this->table(
                [['Phase', 'المرحلة'], ['Before tax', 'قبل الضريبة'], ['Sales tax', 'ضريبة المبيعات'], ['Total with tax', 'الإجمالي مع الضريبة']],
                [[
                    $this->pair('phases.*.name', 'Phase', 'المرحلة'), [$this->f('phases.*.net', 'Before tax', 'قبل الضريبة')],
                    [$this->f('phases.*.tax', 'Sales tax', 'ضريبة المبيعات')], [$this->f('phases.*.total', 'Total with tax', 'الإجمالي مع الضريبة')],
                ]],
                [$start, $end, $end, $end],
            ),
            $this->heading(null, ['Running costs, paid to the providers', 'تكاليف التشغيل، تُدفع للمزوّدين']),
            $this->table(
                [['Provider', 'المزوّد'], ['Service', 'الخدمة'], ['Price', 'السعر'], ['Checked on', 'تاريخ التحقق']],
                [[
                    [$this->f('costs.*.provider', 'Provider', 'المزوّد')], $this->pair('costs.*.item', 'Service', 'الخدمة'),
                    $this->pair('costs.*.price', 'Price', 'السعر'), [$this->f('costs.*.checked', 'Checked on', 'تاريخ التحقق')],
                ]],
                [$start, $start, $start, $start],
            ),
            $this->heading(null, ['Terms', 'الشروط']),
            $this->sideBySide('terms', ['#', '#'], [$this->f('terms.*.no', 'Number', 'الرقم')], ['Term', 'الشرط'], 'text'),
            $this->heading(null, ['Accepting a phase', 'قبول مرحلة']),
            $this->para($this->txt($this->t(
                'Signing beside a phase accepts that phase and its scope in Annex A. You can also accept online.',
                'التوقيع بجانب مرحلة يعني قبول تلك المرحلة ونطاقها في الملحق أ. ويمكنكم القبول عبر الإنترنت أيضًا.',
                'Signing beside a phase accepts that phase and its scope in Annex A. · التوقيع بجانب مرحلة يعني قبول تلك المرحلة ونطاقها في الملحق أ.',
            ))),
            $this->table(
                [['Phase', 'المرحلة'], ['Total with tax', 'الإجمالي مع الضريبة'], ['Name', 'الاسم'], ['Signature', 'التوقيع'], ['Date', 'التاريخ']],
                [[
                    $this->pair('phases.*.name', 'Phase', 'المرحلة'), [$this->f('phases.*.total', 'Total with tax', 'الإجمالي مع الضريبة')],
                    [$this->txt('____________')], [$this->txt('__________________')], [$this->txt('__________')],
                ]],
                [$start, $end, $start, $start, $start],
            ),
            [
                'id' => $this->id(),
                'type' => 'signature',
                'signers' => [
                    ['name' => [$this->f('customer', 'Customer', 'العميل')], 'role' => [$this->txt($this->label(['For the customer', 'عن العميل']))]],
                    ['name' => [$this->f('prepared_by', 'Prepared by', 'أعدّه')], 'role' => [$this->txt($this->label(['Prepared by', 'أعدّه']))]],
                ],
                'date' => [],
                'stamp' => false,
            ],
            ['id' => $this->id(), 'type' => 'pageBreak'],
            $this->heading(null, ['Annex A: Scope', 'الملحق أ: النطاق']),
            $this->sideBySide('scope', ['Part', 'الجزء'], $this->pair('scope.*.part', 'Part', 'الجزء'), ['What you get', 'ما تحصلون عليه'], 'text'),
            [
                'id' => $this->id(),
                'type' => 'qr',
                'value' => [$this->f('link', 'Link to the full scope', 'رابط النطاق الكامل')],
                'caption' => [$this->txt($this->t('Scan to read the scope online', 'امسح الرمز لقراءة النطاق عبر الإنترنت', 'Scan to read the scope online · امسح الرمز لقراءة النطاق'))],
            ],
        ];

        return [
            'kind' => 'template',
            'title' => $this->t('Proposal', 'عرض مشروع', 'Proposal · عرض مشروع'),
            'lang' => $this->lang === 'ar' ? 'ar' : 'en',
            'record_type' => ProposalFieldProvider::RECORD_TYPE,
            'page' => ['size' => 'A4', 'marginMm' => 16, 'letterhead' => true],
            'own_fields' => [],
            'blocks' => $blocks,
        ];
    }

    /**
     * A table whose text stands in one language, or in English beside Arabic.
     *
     * @param array{0: string, 1: string} $firstLabel
     * @param list<array<string, mixed>> $first
     * @param array{0: string, 1: string} $label
     * @return array<string, mixed>
     */
    private function sideBySide(string $list, array $firstLabel, array $first, array $label, string $column): array
    {
        $path = $list . '.*.' . $column;
        if ($this->lang === 'both') {
            return $this->table(
                [$firstLabel, [$label[0], $label[0]], [$label[1], $label[1]]],
                [[$first, [$this->f($path, $label[0], $label[0])], [$this->f($path . '_ar', $label[1], $label[1])]]],
                ['start', 'start', 'start'],
            );
        }

        return $this->table([$firstLabel, $label], [[$first, [$this->f($this->lang === 'ar' ? $path . '_ar' : $path, $label[0], $label[1])]]], ['start', 'start']);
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

    private function dated(string $path): string
    {
        return $this->lang === 'ar' ? $path . '_ar' : $path;
    }

    /**
     * @param array{0: string}|null $field
     * @param array{0: string, 1: string}|null $label
     * @return array<string, mixed>
     */
    private function heading(?array $field, ?array $label): array
    {
        return [
            'id' => $this->id(), 'type' => 'heading', 'level' => $field === null ? 2 : 1,
            'content' => [$field === null ? $this->txt($this->label($label ?? ['', ''])) : $this->f($field[0], 'What it is for', 'موضوع العرض')],
        ];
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
     * @param array<string, mixed> ...$content
     * @return array<string, mixed>
     */
    private function para(array ...$content): array
    {
        return ['id' => $this->id(), 'type' => 'paragraph', 'content' => array_values($content)];
    }

    /** @return array<string, mixed> */
    private function txt(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /** @return array<string, mixed> */
    private function f(string $path, string $en, string $ar): array
    {
        return ['type' => 'field', 'path' => 'proposal.' . $path, 'label' => $this->lang === 'ar' ? $ar : $en];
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
        return 'prp' . (++$this->ids);
    }
}
