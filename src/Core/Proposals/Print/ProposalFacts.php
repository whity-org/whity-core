<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Print;

use Whity\Core\i18n\NumberForms;
use Whity\Core\Inventory\Print\InventoryPrintFields;
use Whity\Core\Money\Currency;
use Whity\Sdk\I18n\ArabicMonths;

/**
 * What a customer reads in a proposal, on its page and on paper, in English
 * and in Arabic (WHIT-1480, design section 44 §10): the terms every proposal
 * prints, each option's scope, the totals in their fixed order and the
 * running costs in words. One place, so the page, the PDF and the evidence
 * kept on acceptance say the same.
 *
 * Reads a proposal as {@see \Whity\Core\Proposals\Proposals::get()} answers it.
 */
final class ProposalFacts
{
    private function __construct()
    {
    }

    /**
     * The terms, in the order they print (§10.2): what always holds, then the
     * workspace's own.
     *
     * @param array<string, mixed> $p
     * @param ArabicMonths $months the month names of the workspace's country (WHIT-1837)
     * @return list<array{en: string, ar: string}>
     */
    public static function terms(array $p, ArabicMonths $months): array
    {
        $terms = [[
            'en' => 'This proposal can be accepted until ' . InventoryPrintFields::date($p['valid_until']) . '.',
            'ar' => 'يمكن قبول هذا العرض حتى ' . InventoryPrintFields::date($p['valid_until'], $months) . '.',
        ]];
        if ((int) $p['tax_bp'] > 0) {
            $percent = self::percent((int) $p['tax_bp']);
            $terms[] = ['en' => 'Sales tax of ' . $percent . ' is added to our price and is in the total.', 'ar' => 'تُضاف ضريبة المبيعات ' . $percent . ' إلى سعرنا، وهي ضمن الإجمالي.'];
        }
        $payment = self::both($p['payment_terms']);
        $terms[] = $payment['en'] !== '' ? $payment : self::payment((int) ($p['deposit_bp'] ?? 5000));
        if (count($p['contracts']) > 1) {
            $terms[] = [
                'en' => 'Each phase is its own contract with its own scope in Annex A. Accepting one phase does not commit either side to the next.',
                'ar' => 'كل مرحلة عقد مستقل له نطاقه في الملحق أ. قبول مرحلة لا يُلزم أيًّا من الطرفين بالمرحلة التالية.',
            ];
        }
        $terms[] = [
            'en' => 'Anything not written in Annex A is a change request, priced at the hourly rate in force and agreed in writing before work starts.',
            'ar' => 'كل ما لم يُكتب في الملحق أ هو طلب تغيير، يُسعَّر بسعر الساعة المعمول به ويُتفق عليه كتابةً قبل بدء العمل.',
        ];
        if ($p['running_costs'] !== []) {
            $terms[] = [
                'en' => 'Running costs and outside services are paid by the customer at the providers\' prices, and are not in our total.',
                'ar' => 'تكاليف التشغيل والخدمات الخارجية يدفعها العميل بأسعار مزوّديها، وليست ضمن إجمالي عرضنا.',
            ];
        }
        if ((int) ($p['totals']['credit_minor'] ?? 0) > 0) {
            $terms[] = ['en' => 'Credits count only for work in an earlier proposal that was accepted and paid.', 'ar' => 'تُحتسب الأرصدة فقط عن عمل في عرض سابق قُبل ودُفع.'];
        }
        if ((int) ($p['totals']['care_minor'] ?? 0) > 0) {
            $terms[] = [
                'en' => 'Care covers the first year from delivery. From year two it costs the same a year, if you want to continue.',
                'ar' => 'تغطي العناية السنة الأولى من التسليم. ومن السنة الثانية تكلفتها السنوية نفسها إن رغبتم في الاستمرار.',
            ];
        }
        $own = self::both($p['terms']);
        if ($own['en'] !== '') {
            $terms[] = $own;
        }

        return $terms;
    }

    /**
     * The totals in their fixed order (§5.3), leaving out what is nothing.
     *
     * @param array<string, int> $totals
     * @param bool $taxOver a draft whose tax can't be used any more, so its total is one without tax (WHIT-2334)
     * @return list<array{key: string, en: string, ar: string, minor: int}>
     */
    public static function totals(array $totals, int $taxBp, bool $taxOver = false): array
    {
        $rows = [];
        // Without it, care would be added to a price nobody sees.
        $less = $totals['reuse_minor'] > 0 || $totals['credit_minor'] > 0 || $totals['care_minor'] > 0;
        if ($less) {
            $rows[] = ['key' => 'built_alone', 'en' => 'Each option built on its own', 'ar' => 'كل بند لو بُني وحده', 'minor' => $totals['built_alone_minor']];
        }
        if ($totals['reuse_minor'] > 0) {
            $rows[] = ['key' => 'reuse', 'en' => 'Shared work, charged once', 'ar' => 'عمل مشترك يُحتسب مرة واحدة', 'minor' => -$totals['reuse_minor']];
        }
        if ($totals['credit_minor'] > 0) {
            $rows[] = ['key' => 'credit', 'en' => 'Credit for earlier work', 'ar' => 'رصيد عن عمل سابق', 'minor' => -$totals['credit_minor']];
        }
        if ($totals['care_minor'] > 0) {
            $rows[] = ['key' => 'care', 'en' => 'First year of care', 'ar' => 'السنة الأولى من العناية', 'minor' => $totals['care_minor']];
        }
        $rows[] = ['key' => 'net', 'en' => 'Price before tax', 'ar' => 'السعر قبل الضريبة', 'minor' => $totals['net_minor']];
        if ($taxBp > 0) {
            $rows[] = ['key' => 'tax', 'en' => 'Sales tax ' . self::percent($taxBp), 'ar' => 'ضريبة المبيعات ' . self::percent($taxBp), 'minor' => $totals['tax_minor']];
        }
        $rows[] = ['key' => 'total', 'minor' => $totals['total_minor']] + ($taxOver ? ['en' => 'Total without tax', 'ar' => 'الإجمالي بدون ضريبة'] : ['en' => 'Total with tax', 'ar' => 'الإجمالي مع الضريبة']);

        return $rows;
    }

    /**
     * What a draft's paper says where its tax is archived or not valid today.
     *
     * A workspace's own copy of the template may have "Total with tax" written
     * above an amount, so the amount itself says it has none: `amount` follows
     * it, and `tax` stands in place of it.
     *
     * @param string $language the proposal's: en, ar or both
     * @return array{note: array{en: string, ar: string}, amount: string, tax: string}
     */
    public static function withoutTax(string $language): array
    {
        $say = static fn (string $en, string $ar): string => match ($language) {
            'ar' => $ar,
            'both' => $en . " · \u{2067}" . $ar . "\u{2069}",
            default => $en,
        };

        return [
            'note' => ['en' => 'No tax is counted here. The tax this proposal had can\'t be used any more.', 'ar' => 'لا ضريبة محسوبة هنا. لم يعد ممكنًا استخدام ضريبة هذا العرض.'],
            'amount' => $say('without tax', 'بدون ضريبة'),
            'tax' => $say('Not counted', 'غير محسوبة'),
        ];
    }

    /**
     * A provider's price in words: "JOD 9.000 a month", "2 × USD 5.00 for 1,000", "Quoted by the provider".
     *
     * @param array<string, mixed> $cost
     * @return array{en: string, ar: string}
     */
    public static function runningCost(array $cost): array
    {
        if ($cost['price_minor'] === null || $cost['provider_quoted']) {
            return ['en' => 'Quoted by the provider', 'ar' => 'يحدده المزوّد'];
        }
        $price = Currency::display((int) $cost['price_minor'], (string) $cost['currency']);
        $times = $cost['quantity'] > 1 ? $cost['quantity'] . ' × ' : '';
        [$en, $ar] = match ($cost['unit']) {
            'year' => [' a year', ' في السنة'],
            'once' => [' once', ' مرة واحدة'],
            'per_1000' => [' for 1,000', ' لكل 1,000'],
            'per_unit' => [' each', ' للوحدة'],
            default => [' a month', ' في الشهر'],
        };
        $out = ['en' => $times . $price . $en, 'ar' => $times . $price . $ar];
        if ($cost['free_quantity'] !== null && $cost['free_quantity'] > 0) {
            $free = number_format((int) $cost['free_quantity']) . ($cost['free_unit'] !== '' ? ' ' . $cost['free_unit'] : '');
            $out['en'] .= ', first ' . $free . ' free';
            $out['ar'] .= '، أول ' . $free . ' مجانًا';
        }
        if ($cost['renewal_price_minor'] !== null && $cost['intro_months'] !== null) {
            $renewal = Currency::display((int) $cost['renewal_price_minor'], (string) $cost['currency']);
            $out['en'] .= ', then ' . $renewal . ' after ' . $cost['intro_months'] . ' months';
            $out['ar'] .= '، ثم ' . $renewal . NumberForms::fill(' بعد {months: one شهر واحد | two شهرين | few # أشهر | many # شهرًا | other # شهر}', ['months' => (int) $cost['intro_months']], 'ar');
        }

        return $out;
    }

    /**
     * How a phase is paid, when nobody wrote it in their own words.
     *
     * @return array{en: string, ar: string}
     */
    public static function payment(int $depositBp): array
    {
        if ($depositBp === 10000) {
            return ['en' => 'Payment: in full when a phase is accepted.', 'ar' => 'الدفع: كاملًا عند قبول المرحلة.'];
        }
        if ($depositBp === 0) {
            return ['en' => 'Payment: in full when a phase is delivered.', 'ar' => 'الدفع: كاملًا عند تسليم المرحلة.'];
        }
        $now = self::percent($depositBp);
        $then = self::percent(10000 - $depositBp);

        return ['en' => 'Payment: ' . $now . ' when a phase is accepted and ' . $then . ' when it is delivered.', 'ar' => 'الدفع: ' . $now . ' عند قبول المرحلة و' . $then . ' عند تسليمها.'];
    }

    /**
     * What the providers cost over time: "First year USD 108.00, second year
     * USD 168.00, then USD 168.00 a year". Takes a line of the running costs
     * or a total of them; null when it has no price yet.
     *
     * @param array<string, mixed> $cost `months`, `yearly_after_minor`, `currency`
     * @return array{en: string, ar: string}|null
     */
    public static function overTime(array $cost): ?array
    {
        if (!is_array($cost['months'] ?? null)) {
            return null;
        }
        $money = static fn (int $minor): string => Currency::display($minor, (string) $cost['currency']);
        $first = $money((int) array_sum(array_slice($cost['months'], 0, 12)));
        $second = $money((int) array_sum(array_slice($cost['months'], 12, 12)));
        $after = $money((int) $cost['yearly_after_minor']);

        return [
            'en' => 'First year ' . $first . ', second year ' . $second . ', then ' . $after . ' a year',
            'ar' => 'السنة الأولى ' . $first . '، السنة الثانية ' . $second . '، ثم ' . $after . ' في السنة',
        ];
    }

    /** "16", "1.5": hours, without needless zeros. */
    public static function hours(int $minutes): string
    {
        return rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.');
    }

    /** "16%": basis points as a percentage, Western digits. */
    public static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') . '%';
    }

    /**
     * Text in both languages, each falling back to the other.
     *
     * @param array<string, string> $text
     * @return array{en: string, ar: string}
     */
    public static function both(array $text): array
    {
        $en = trim($text['en'] ?? '');
        $ar = trim($text['ar'] ?? '');

        return ['en' => $en !== '' ? $en : $ar, 'ar' => $ar !== '' ? $ar : $en];
    }

    /**
     * What the customer agrees to in a phase, the same text for the same
     * phase every time: hashed into the evidence kept when it is accepted.
     *
     * The month names here never follow the workspace: evidence kept before
     * WHIT-1837 was hashed with these, and a time zone changed later must not
     * make an accepted proposal look altered.
     *
     * @param array<string, mixed> $p
     */
    public static function contentHash(array $p, int $phaseId): string
    {
        $contract = null;
        foreach ($p['contracts'] as $c) {
            $contract = $c['phase_id'] === $phaseId ? $c : $contract;
        }
        $items = [];
        foreach ($p['items'] as $i) {
            if ($i['contract'] !== $phaseId) {
                continue;
            }
            $v = $i['version'];
            $items[] = [
                'key' => $i['key'], 'version' => $v['version'], 'names' => self::both($v['names']), 'summary' => self::both($v['summary']), 'includes' => self::both($v['includes']),
                'excludes' => self::both($v['excludes']), 'limits' => self::both($v['limits']), 'minutes' => $i['minutes'], 'price_minor' => $i['price_minor'],
            ];
        }
        $totals = $contract['totals'] ?? [];
        ksort($totals);

        return hash('sha256', (string) json_encode([
            'number' => $p['number'], 'phase' => $phaseId, 'currency' => $p['currency'], 'totals' => $totals, 'items' => $items, 'terms' => self::terms($p, ArabicMonths::named(ArabicMonths::LEVANT)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
