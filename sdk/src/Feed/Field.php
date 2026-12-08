<?php

declare(strict_types=1);

namespace Whity\Sdk\Feed;

/**
 * One column of a plugin's feed dataset (SDK 1.202, WHIT-1554, design section
 * 43 §4.4, §5.5).
 *
 * The NAME is a stable English identifier in snake_case (`reward_name`), the
 * same in every language, so a Power BI model keeps working after a language
 * switch. Both labels go to `$metadata`. Renaming or removing a field breaks
 * the tools that read it: only add fields.
 *
 * What a row holds for each type:
 * - `int`: a whole number.
 * - `string`: text.
 * - `decimal`: a decimal STRING in normal units (`312.000`), never a float
 *   and never minor units; give money a `currency` field beside it.
 * - `date`: `Y-m-d`.
 * - `datetime`: UTC, `Y-m-d H:i:s` or ISO 8601.
 * - `boolean`: true or false.
 * Any of them may be null.
 */
final class Field
{
    public const INT = 'int';
    public const STRING = 'string';
    public const DECIMAL = 'decimal';
    public const DATE = 'date';
    public const DATETIME = 'datetime';
    public const BOOLEAN = 'boolean';

    public const TYPES = [self::INT, self::STRING, self::DECIMAL, self::DATE, self::DATETIME, self::BOOLEAN];

    /** Names core adds to every dataset itself. */
    public const RESERVED = ['updated_at', 'deleted'];

    /**
     * @param array{en: string, ar: string} $label
     * @param bool $filterable whether `$filter` may compare it; your `rows()`
     *        and `count()` must then honour a {@see Condition} on it
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly array $label,
        public readonly bool $filterable = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $name) !== 1) {
            throw new \InvalidArgumentException('A feed field is named in snake_case: ' . $name);
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('A feed field\'s type is one of ' . implode(', ', self::TYPES));
        }
        if (trim($label['en']) === '' || trim($label['ar']) === '') {
            throw new \InvalidArgumentException('A feed field has a label in English and Arabic: ' . $name);
        }
        if ($type === self::DECIMAL && $filterable) {
            throw new \InvalidArgumentException('A decimal field cannot be filtered on: ' . $name);
        }
    }

    /** @param array{en: string, ar: string} $label */
    public static function int(string $name, array $label, bool $filterable = false): self
    {
        return new self($name, self::INT, $label, $filterable);
    }

    /** @param array{en: string, ar: string} $label */
    public static function string(string $name, array $label, bool $filterable = false): self
    {
        return new self($name, self::STRING, $label, $filterable);
    }

    /** @param array{en: string, ar: string} $label */
    public static function decimal(string $name, array $label): self
    {
        return new self($name, self::DECIMAL, $label);
    }

    /** @param array{en: string, ar: string} $label */
    public static function date(string $name, array $label, bool $filterable = false): self
    {
        return new self($name, self::DATE, $label, $filterable);
    }

    /** @param array{en: string, ar: string} $label */
    public static function dateTime(string $name, array $label, bool $filterable = false): self
    {
        return new self($name, self::DATETIME, $label, $filterable);
    }

    /** @param array{en: string, ar: string} $label */
    public static function boolean(string $name, array $label, bool $filterable = false): self
    {
        return new self($name, self::BOOLEAN, $label, $filterable);
    }
}
