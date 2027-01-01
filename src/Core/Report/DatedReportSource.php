<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Core\i18n\ServerLabels;
use Whity\Core\Inventory\InventoryDb;

/**
 * A list report between two days (WHIT-1484), both left out for everything.
 * Each source keeps its own literal SQL, with its own `tenant_id`.
 */
abstract class DatedReportSource implements QueryableReportSource
{
    final public function __construct(
        protected readonly InventoryDb $db,
        private readonly ServerLabels $labels,
        protected readonly string $from = '0001-01-01',
        protected readonly string $to = '9999-12-31',
    ) {
    }

    public function queryKeys(): array
    {
        return ['from', 'to'];
    }

    public function withQuery(array $query, string $language): ReportSourceInterface
    {
        unset($language); // ServerLabels answers in the request's language.
        $date = static function (string $field, string $open) use ($query): string {
            $value = $query[$field] ?? '';
            if ($value === '') {
                return $open;
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                throw new InvalidReportQueryException($field . ' is a date written YYYY-MM-DD', $field, 'date_wrong');
            }

            return $value;
        };
        $from = $date('from', '0001-01-01');
        $to = $date('to', '9999-12-31');
        if ($from > $to) {
            throw new InvalidReportQueryException('from is on or before to', 'from', 'dates_order');
        }

        return new static($this->db, $this->labels, $from, $to);
    }

    protected function t(string $key, string $english): string
    {
        return $this->labels->label('admin', $key, $english);
    }

    /** Minutes as hours with two decimals, such as 7.25. */
    protected static function hours(mixed $minutes): float
    {
        return round((int) $minutes / 60, 2);
    }

    /** The whole of the last day, for a column that keeps the time too. */
    protected function afterTo(): string
    {
        return $this->to === '9999-12-31' ? '9999-12-31' : (new \DateTimeImmutable($this->to))->modify('+1 day')->format('Y-m-d');
    }
}
