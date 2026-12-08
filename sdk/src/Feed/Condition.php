<?php

declare(strict_types=1);

namespace Whity\Sdk\Feed;

/**
 * One comparison a feed request asks for (SDK 1.203, WHIT-1554): a field, an
 * operator and a value, already checked by core against the field's type.
 *
 * The field is `id`, `updated_at`, `deleted` or one of yours marked
 * filterable. Values are typed as in {@see Field}: a date is `Y-m-d`, a time
 * `Y-m-d H:i:s` in UTC. Null is compared with `eq` and `ne` only.
 *
 * Bind the value as a parameter in your query; never put it into SQL text.
 */
final class Condition
{
    public const OPERATORS = ['eq', 'ne', 'gt', 'ge', 'lt', 'le'];

    public function __construct(
        public readonly string $field,
        public readonly string $operator,
        public readonly string|int|bool|null $value,
    ) {
        if (!in_array($operator, self::OPERATORS, true)) {
            throw new \InvalidArgumentException('A feed condition\'s operator is one of ' . implode(', ', self::OPERATORS));
        }
    }

    /** The SQL operator for it: `=`, `<>`, `>`, `>=`, `<` or `<=`. */
    public function sqlOperator(): string
    {
        return match ($this->operator) {
            'eq' => '=',
            'ne' => '<>',
            'gt' => '>',
            'ge' => '>=',
            'lt' => '<',
            default => '<=',
        };
    }

    /**
     * Whether a row's value meets it, for rows kept in memory. Times compare
     * as UTC text, so give `updated_at` as `Y-m-d H:i:s`.
     */
    public function matches(mixed $actual): bool
    {
        if ($this->value === null) {
            return $this->operator === 'eq' ? $actual === null : $actual !== null;
        }
        if ($actual === null) {
            // As in SQL: an empty value meets no comparison with a value.
            return false;
        }
        if (is_bool($this->value)) {
            $actual = (bool) $actual;
        } elseif (is_int($this->value)) {
            $actual = (int) $actual;
        } else {
            $actual = (string) $actual;
        }
        $order = is_string($this->value) ? strcmp((string) $actual, $this->value) : ($actual <=> $this->value);

        return match ($this->operator) {
            'eq' => $order === 0,
            'ne' => $order !== 0,
            'gt' => $order > 0,
            'ge' => $order >= 0,
            'lt' => $order < 0,
            default => $order <= 0,
        };
    }
}
