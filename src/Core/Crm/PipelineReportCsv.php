<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Http\CsvCell;

/**
 * A pipeline report as a spreadsheet (WHIT-1459, design section 42 §9), in
 * English or Arabic. Amounts are in normal units with the currency's
 * decimals, one line per currency, never added across currencies (CU.1).
 * Rates are percentages with one decimal. Western digits in both languages.
 */
final class PipelineReportCsv
{
    /** @param array<string, mixed> $report */
    public static function write(array $report, string $language): string
    {
        $ar = str_starts_with($language, 'ar');
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }
        fwrite($stream, "\xEF\xBB\xBF");
        [$header, $lines] = self::table((string) ($report['key'] ?? ''), $report, $ar);
        CsvCell::writeRow($stream, $header);
        foreach ($lines as $line) {
            CsvCell::writeRow($stream, array_map('strval', $line));
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * @param array<string, mixed> $report
     * @return array{0: list<string>, 1: list<list<int|string>>}
     */
    private static function table(string $key, array $report, bool $ar): array
    {
        $rows = is_array($report['rows'] ?? null) ? $report['rows'] : [];
        $w = static fn (string $en, string $arabic): string => $ar ? $arabic : $en;
        $name = static fn (array $r): string => self::label($r['label'] ?? '', $ar);
        $out = [];

        switch ($key) {
            case 'by_stage':
                $header = [$w('Stage', 'المرحلة'), $w('Deals', 'الصفقات'), $w('Chance', 'الاحتمال'), $w('Currency', 'العملة'), $w('Value', 'القيمة'), $w('Weighted value', 'القيمة المرجّحة')];
                foreach ($rows as $r) {
                    foreach (self::lines($r['money'] ?? []) as $m) {
                        $out[] = [$name($r), (int) $m['count'], $r['probability'] . '%', $m['currency'], self::amount($m['value_minor'], $m['currency']), self::amount($m['weighted_minor'], $m['currency'])];
                    }
                    if (($r['money'] ?? []) === []) {
                        $out[] = [$name($r), 0, $r['probability'] . '%', '', '', ''];
                    }
                }
                break;
            case 'forecast':
                $header = [$w('Month', 'الشهر'), $w('Deals', 'الصفقات'), $w('Currency', 'العملة'), $w('Full value', 'القيمة كاملة'), $w('Weighted value', 'القيمة المرجّحة'), $w('Won', 'تمت')];
                foreach ($rows as $r) {
                    foreach (self::lines($r['money'] ?? []) as $m) {
                        $out[] = [(string) $r['key'], (int) $m['count'], $m['currency'], self::amount($m['value_minor'], $m['currency']), self::amount($m['weighted_minor'], $m['currency']), self::amount($m['won_minor'] ?? 0, $m['currency'])];
                    }
                }
                foreach (self::lines($report['overdue']['money'] ?? []) as $m) {
                    $out[] = [$w('Past their expected close', 'تجاوزت موعد الإغلاق المتوقع'), (int) $m['count'], $m['currency'], self::amount($m['value_minor'], $m['currency']), self::amount($m['weighted_minor'], $m['currency']), ''];
                }
                break;
            case 'win_rate':
                $header = [$w('Name', 'الاسم'), $w('Won', 'تمت'), $w('Lost', 'خسرت'), $w('Win rate', 'نسبة الفوز'), $w('Currency', 'العملة'), $w('Won value', 'قيمة ما تم'), $w('Lost value', 'قيمة ما خسر'), $w('Win rate by value', 'نسبة الفوز بالقيمة')];
                foreach ($rows as $r) {
                    $label = ($report['by'] ?? '') === 'source' ? self::source((string) $r['key'], $ar) : $name($r);
                    foreach (self::lines($r['money'] ?? []) ?: [['currency' => '', 'won_minor' => null, 'lost_minor' => null, 'rate' => null]] as $m) {
                        $out[] = [$label, (int) $r['won'], (int) $r['lost'], self::percent($r['rate']), $m['currency'], self::amount($m['won_minor'], $m['currency']), self::amount($m['lost_minor'], $m['currency']), self::percent($m['rate'])];
                    }
                }
                break;
            case 'lost_reasons':
                $header = [$w('Reason', 'السبب'), $w('Deals', 'الصفقات'), $w('Currency', 'العملة'), $w('Value', 'القيمة')];
                foreach ($rows as $r) {
                    foreach (self::lines($r['money'] ?? []) as $m) {
                        $out[] = [$name($r), (int) $m['count'], $m['currency'], self::amount($m['value_minor'], $m['currency'])];
                    }
                }
                break;
            case 'sales_cycle':
                $header = [$w('Stage', 'المرحلة'), $w('Deals', 'الصفقات'), $w('Average days', 'متوسط الأيام'), $w('Median days', 'وسيط الأيام')];
                $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];
                $out[] = [$w('From added to won', 'من الإضافة حتى الفوز'), (int) ($totals['count'] ?? 0), self::days($totals['average_days'] ?? null), self::days($totals['median_days'] ?? null)];
                foreach ($rows as $r) {
                    $out[] = [$name($r), (int) $r['count'], self::days($r['average_days']), self::days($r['median_days'])];
                }
                break;
            case 'stage_conversion':
                $header = [$w('Stage', 'المرحلة'), $w('Entered', 'دخلتها'), $w('Moved on', 'تقدّمت'), $w('Won', 'تمت'), $w('Moved on rate', 'نسبة التقدّم'), $w('Won rate', 'نسبة الفوز')];
                foreach ($rows as $r) {
                    $out[] = [$name($r), (int) $r['entered'], (int) $r['moved_on'], (int) $r['won'], self::percent($r['moved_on_rate']), self::percent($r['won_rate'])];
                }
                break;
            case 'activity':
                $header = [$w('Person', 'الشخص'), $w('Notes', 'ملاحظات'), $w('Calls', 'مكالمات'), $w('Emails', 'رسائل'), $w('Meetings', 'اجتماعات'), $w('Tasks', 'مهام'), $w('All', 'الكل')];
                foreach ($rows as $r) {
                    $out[] = [$name($r), (int) $r['note'], (int) $r['call'], (int) $r['email'], (int) $r['meeting'], (int) $r['task'], (int) $r['total']];
                }
                break;
            case 'leads':
                $header = [$w('From', 'المصدر'), $w('New', 'جديد'), $w('Converted', 'حُوّل'), $w('Not a fit', 'غير مناسب'), $w('Still open', 'ما زال مفتوحًا'), $w('Conversion rate', 'نسبة التحويل'), $w('Average days to convert', 'متوسط أيام التحويل')];
                foreach ($rows as $r) {
                    $out[] = [self::source((string) $r['key'], $ar), (int) $r['new'], (int) $r['converted'], (int) $r['disqualified'], (int) $r['open'], self::percent($r['conversion_rate']), self::days($r['average_days_to_convert'])];
                }
                break;
            default:
                $header = [];
        }

        return [$header, $out];
    }

    /**
     * @param mixed $lines
     * @return list<array<string, mixed>>
     */
    private static function lines(mixed $lines): array
    {
        return is_array($lines) ? array_values(array_filter($lines, 'is_array')) : [];
    }

    private static function label(mixed $label, bool $ar): string
    {
        if (is_array($label)) {
            return (string) ($label[$ar ? 'ar' : 'en'] ?? $label['en'] ?? (reset($label) ?: ''));
        }

        return (string) $label;
    }

    private static function source(string $source, bool $ar): string
    {
        $words = $ar
            ? ['manual' => 'أُضيف يدويًا', 'lead' => 'من عميل محتمل', 'form' => 'من نموذج', 'chat' => 'من محادثة', 'import' => 'مستورد', 'agent' => 'اقترحه مساعد']
            : ['manual' => 'Added by hand', 'lead' => 'From a lead', 'form' => 'From a form', 'chat' => 'From a chat', 'import' => 'Imported', 'agent' => 'Suggested by an agent'];

        return $words[$source] ?? $source;
    }

    /** An amount in normal units with the currency's decimals, Western digits. */
    private static function amount(mixed $minor, string $currency): string
    {
        if (!is_int($minor) || $currency === '') {
            return '';
        }
        $decimals = \Whity\Core\Money\Currency::exponentFor($currency);
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        if ($decimals === 0) {
            return $sign . (string) $abs;
        }
        $unit = 10 ** $decimals;

        return $sign . intdiv($abs, $unit) . '.' . str_pad((string) ($abs % $unit), $decimals, '0', STR_PAD_LEFT);
    }

    private static function percent(mixed $rate): string
    {
        return is_float($rate) || is_int($rate) ? number_format((float) $rate * 100, 1, '.', '') . '%' : '';
    }

    private static function days(mixed $days): string
    {
        return is_float($days) || is_int($days) ? number_format((float) $days, 1, '.', '') : '';
    }
}
