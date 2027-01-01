<?php

declare(strict_types=1);

namespace Whity\Core\Inventory\Import;

use Whity\Core\Accounting\Taxes;
use Whity\Core\Text\SearchText;

/**
 * The tax a file gives an item (WHIT-2334), as the item screen has it: one of
 * the workspace's own sales taxes by its name, its rate or its category, No tax,
 * or Not set.
 *
 * A workspace with no tax codes yet has nothing to check a category against, so
 * any other word is kept as written.
 */
final class ItemTaxWords
{
    /** Without punctuation and with Arabic letters folded, as {@see self::key()} leaves them. */
    private const NO_TAX = ['no tax', 'without tax', 'zero', 'zero rated', 'بدون ضريبه', 'بلا ضريبه', 'لا ضريبه'];
    private const NOT_SET = ['not set', 'غير محدد', 'غير محدده'];
    private const EXEMPT = ['exempt', 'tax exempt', 'معفي', 'معفاه', 'معفي من الضريبه'];

    /** @var array<array-key, ?string> what may be written => the category; null when several are called that */
    private array $known = [];

    /** @var array<array-key, string> a category or a code, as they are written => the category */
    private array $exact = [];

    /** @param list<array{category: string, code: string, name: string, names: array<string, string>, rate_bp: int, ...}> $taxes */
    public function __construct(private readonly array $taxes)
    {
        foreach ($taxes as $tax) {
            $this->exact[strtolower($tax['category'])] = $tax['category'];
            $this->exact[strtolower($tax['code'])] ??= $tax['category'];
        }
        foreach ($taxes as $tax) {
            $called = [];
            foreach ([$tax['name'], ...array_values($tax['names'])] as $name) {
                $called[] = self::key($name);
                $called[] = self::key($name . ' ' . $tax['rate_bp'] / 100);
                // As the list writes two taxes with one name and one rate.
                $called[] = self::key($name . ' ' . $tax['rate_bp'] / 100 . ' ' . $tax['code']);
            }
            foreach (array_unique($called) as $key) {
                $this->known[$key] = array_key_exists($key, $this->known) ? null : $tax['category'];
            }
        }
        $this->known += array_fill_keys(self::NO_TAX, Taxes::NO_TAX) + array_fill_keys(self::NOT_SET, '');
        if ($taxes === [] || in_array('exempt', array_column($taxes, 'category'), true)) {
            $this->known += array_fill_keys(self::EXEMPT, 'exempt');
        }
    }

    /** The category to keep, empty for Not set; null when nothing here is called that. */
    public function category(string $typed): ?string
    {
        return $this->exact[strtolower(trim($typed))] ?? $this->known[self::key($typed)] ?? $this->atRate($typed) ?? ($this->taxes === [] ? trim($typed) : null);
    }

    /** By its rate: "16%", "16", or the 0.16 a spreadsheet keeps for a cell shown as 16%. */
    private function atRate(string $typed): ?string
    {
        if (preg_match('/^(\d{1,3}(?:[.,٫]\d+)?)\s*([%٪]?)$/u', trim($typed), $found) !== 1) {
            return null;
        }
        $number = (float) strtr($found[1], [',' => '.', '٫' => '.']);
        if ($number === 0.0) {
            return Taxes::NO_TAX;
        }

        return $this->sold((int) round($number * 100))
            ?? ($found[2] === '' && $number < 1 ? $this->sold((int) round($number * 10000)) : null);
    }

    /** The one category sold at a rate; of several, the standard one, or none: that would be a guess. */
    private function sold(int $rateBp): ?string
    {
        $at = array_column(array_filter($this->taxes, static fn (array $t): bool => $t['rate_bp'] === $rateBp), 'category');

        return count($at) === 1 ? $at[0] : (in_array('standard', $at, true) ? 'standard' : null);
    }

    private static function key(string $text): string
    {
        return implode(' ', SearchText::words(SearchText::fold($text)));
    }
}
