<?php

declare(strict_types=1);

namespace Whity\Sdk\Accounting;

/**
 * A money report as one table (SDK 1.183, WHIT-1461): what a
 * {@see \Whity\Sdk\Contribute\WorkspaceReports} answers, and what core prints
 * to PDF and writes to Excel.
 *
 * Each column is `{key, label, type}`, where type is `text`, `number`,
 * `amount` or `date`. An `amount` is an exact decimal string in the
 * currency's own decimals (`116.500`), never a float and never minor units.
 * Each row holds its values by column key; a missing key is an empty cell.
 */
final class ReportSheet
{
    public const TYPES = ['text', 'number', 'amount', 'date'];

    /**
     * @param list<array{key: string, label: string, type: string}> $columns
     * @param list<array<string, string|int|float|null>>            $rows
     */
    public function __construct(
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows,
        public readonly string $currency = '',
    ) {
        foreach ($columns as $column) {
            if (!in_array($column['type'], self::TYPES, true)) {
                throw new \InvalidArgumentException('A report column type is one of ' . implode(', ', self::TYPES));
            }
        }
    }
}
