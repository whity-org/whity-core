<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/**
 * One rule a platform's owner sets for the whole platform (SDK 1.194, design
 * section 45 §4.3): its key, what it may be, and what it is until somebody sets
 * it. Values are kept append-only with a date, so what a rule WAS when an order
 * was made can always be read.
 *
 * A plugin's keys start with its own name and a dot, such as
 * `delivery.base_fee_minor`.
 */
final class PlatformRule
{
    public const INT = 'int';
    public const BOOL = 'bool';
    public const CHOICE = 'choice';

    /**
     * @param string                $key         Lower case words joined by dots.
     * @param int|bool|string       $default     Until the owner sets it.
     * @param array<string, string> $label       `en` and `ar`, what the owner reads.
     * @param array<string, string> $help        `en` and `ar`, one sentence under it.
     * @param array<string, array<string, string>> $choices For CHOICE: value => its label in `en` and `ar`.
     * @param string|null           $unit        How an INT is shown: `percent` (basis points), `money` (minor units of the platform's currency), `minutes`, `days`, or null for a plain number.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly int|bool|string $default,
        public readonly array $label,
        public readonly array $help = [],
        public readonly ?int $min = null,
        public readonly ?int $max = null,
        public readonly array $choices = [],
        public readonly ?string $unit = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $key) !== 1 || strlen($key) > 100) {
            throw new \InvalidArgumentException("'{$key}' is not a rule key: lower case words joined by dots, at most 100 characters");
        }
        if (!in_array($type, [self::INT, self::BOOL, self::CHOICE], true)) {
            throw new \InvalidArgumentException("{$key}: '{$type}' is not a kind of rule");
        }
        if (trim($label['en'] ?? '') === '' || trim($label['ar'] ?? '') === '') {
            throw new \InvalidArgumentException("{$key} needs a label in English and Arabic");
        }
        if (!in_array($unit, [null, 'percent', 'money', 'minutes', 'days'], true)) {
            throw new \InvalidArgumentException("{$key}: '{$unit}' is not a unit");
        }
        if ($type === self::CHOICE && $choices === []) {
            throw new \InvalidArgumentException("{$key} needs its choices");
        }
        $problem = $this->problem($default);
        if ($problem !== null) {
            throw new \InvalidArgumentException("{$key}: its default is refused by its own rule: {$problem}");
        }
    }

    /** Why this value can't be the rule's, in plain words; null when it can. */
    public function problem(mixed $value): ?string
    {
        if ($this->type === self::BOOL) {
            return is_bool($value) ? null : 'It is on or off.';
        }
        if ($this->type === self::CHOICE) {
            return is_string($value) && isset($this->choices[$value]) ? null : 'Choose one of: ' . implode(', ', array_keys($this->choices)) . '.';
        }
        if (!is_int($value)) {
            return 'It is a whole number.';
        }
        if ($this->min !== null && $value < $this->min) {
            return "It is at least {$this->min}.";
        }
        if ($this->max !== null && $value > $this->max) {
            return "It is at most {$this->max}.";
        }

        return null;
    }
}
