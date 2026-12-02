<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * One comparison from `$filter`: a declared column, an operator from the short
 * list, and a literal value (DF.5). The parser makes these; the dataset binds
 * the value as a parameter against the column's own expression.
 */
final class FeedFilter
{
    public const OPERATORS = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='];

    public function __construct(
        public readonly string $column,
        public readonly string $operator,
        public readonly string|int|bool|null $value,
    ) {
    }

    public function sqlOperator(): string
    {
        return self::OPERATORS[$this->operator];
    }
}
