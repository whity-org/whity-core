<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Report\ReportColumn;

/**
 * One column of a feed dataset (WHIT-1469, design section 43 §5.5).
 *
 * The NAME is a stable English identifier (`invoice_number`), whatever the
 * reader's language, so a Power BI model keeps working after a language switch
 * (DF.9). Both labels travel in `$metadata` as `Core.Description` annotations.
 *
 * The EXPRESSION is the SQL the dataset's own query selects and filters this
 * column by. It is CODE, written in the dataset's file, never built from
 * anything a caller sent: a `$filter` names a column, and the column's
 * expression is what the query compares, with the value bound as a parameter
 * (DF.5).
 */
final class FeedColumn
{
    public const INT = 'Edm.Int64';
    public const STRING = 'Edm.String';
    public const DECIMAL = 'Edm.Decimal';
    public const DATE = 'Edm.Date';
    public const DATETIME = 'Edm.DateTimeOffset';
    public const BOOLEAN = 'Edm.Boolean';

    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $labelEn,
        public readonly string $labelAr,
        public readonly ?string $expression,
        public readonly bool $filterable,
        public readonly bool $nullable,
        public readonly bool $isBranch = false,
    ) {
    }

    public static function key(string $name, string $en, string $ar, string $expression): self
    {
        return new self($name, self::INT, $en, $ar, $expression, true, false);
    }

    public static function int(string $name, string $en, string $ar, ?string $expression = null, bool $filterable = false): self
    {
        return new self($name, self::INT, $en, $ar, $expression, $filterable && $expression !== null, true);
    }

    public static function string(string $name, string $en, string $ar, ?string $expression = null, bool $filterable = false): self
    {
        return new self($name, self::STRING, $en, $ar, $expression, $filterable && $expression !== null, true);
    }

    /** Money or a quantity: a decimal in normal units, never minor units (DF.8). */
    public static function decimal(string $name, string $en, string $ar): self
    {
        return new self($name, self::DECIMAL, $en, $ar, null, false, true);
    }

    public static function date(string $name, string $en, string $ar, ?string $expression = null, bool $filterable = false): self
    {
        return new self($name, self::DATE, $en, $ar, $expression, $filterable && $expression !== null, true);
    }

    public static function dateTime(string $name, string $en, string $ar, ?string $expression = null, bool $filterable = false): self
    {
        return new self($name, self::DATETIME, $en, $ar, $expression, $filterable && $expression !== null, true);
    }

    public static function boolean(string $name, string $en, string $ar, ?string $expression = null, bool $filterable = false): self
    {
        return new self($name, self::BOOLEAN, $en, $ar, $expression, $filterable && $expression !== null, true);
    }

    /** The change column; never null, always filterable. */
    public static function changed(string $expression): self
    {
        return new self('updated_at', self::DATETIME, 'Last changed', 'آخر تغيير', $expression, true, false);
    }

    /** The deletion flag every dataset carries (DF.7). */
    public static function deleted(): self
    {
        return new self('deleted', self::BOOLEAN, 'Deleted', 'محذوف', null, true, false);
    }

    /**
     * A branch (organizational unit) column. Filtering on one branch checks
     * that the caller holds the dataset's permission there.
     */
    public static function branch(string $name, string $en, string $ar, string $expression): self
    {
        return new self($name, self::INT, $en, $ar, $expression, true, true, true);
    }

    public function label(string $language): string
    {
        return str_starts_with(strtolower($language), 'ar') ? $this->labelAr : $this->labelEn;
    }

    /** The column as a printed report sees it. */
    public function reportColumn(string $language): ReportColumn
    {
        $label = $this->label($language);

        return match ($this->type) {
            self::INT => ReportColumn::number($this->name, $label),
            self::DECIMAL => ReportColumn::amount($this->name, $label),
            self::DATE => ReportColumn::date($this->name, $label),
            self::DATETIME => ReportColumn::dateTime($this->name, $label),
            self::BOOLEAN => ReportColumn::boolean($this->name, $label),
            default => ReportColumn::text($this->name, $label),
        };
    }
}
