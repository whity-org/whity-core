<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/**
 * One thing a plugin asks on a platform (SDK 1.198, design section 45 §4.5): a
 * question on its sign-up, or a field of its categories.
 *
 * ```php
 * new PlatformField('area', PlatformField::CHOICE, ['en' => 'Where do you deliver?', 'ar' => 'أين توصل الطلبات؟'],
 *     choices: ['amman' => ['en' => 'Amman', 'ar' => 'عمّان'], 'irbid' => ['en' => 'Irbid', 'ar' => 'إربد']], required: true)
 * ```
 *
 * The answer is kept under the plugin's own name, `delivery.area` here.
 */
final class PlatformField
{
    public const TEXT = 'text';
    public const LONG_TEXT = 'long_text';
    public const NUMBER = 'number';
    public const CHOICE = 'choice';
    public const YES_NO = 'yes_no';

    public const TYPES = [self::TEXT, self::LONG_TEXT, self::NUMBER, self::CHOICE, self::YES_NO];

    private const LONGEST = [self::TEXT => 300, self::LONG_TEXT => 2000];

    /**
     * @param string                $key     Lower case letters, digits and underscores; a letter first.
     * @param string                $type    One of {@see self::TYPES}.
     * @param array<string, string> $label   `en` and `ar`.
     * @param array<string, string> $help    `en` and `ar`, one sentence under it.
     * @param array<string, array<string, string>> $choices For CHOICE: value => its label in `en` and `ar`.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly array $label,
        public readonly array $help = [],
        public readonly array $choices = [],
        public readonly bool $required = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) !== 1) {
            throw new \InvalidArgumentException("'{$key}' is not a field key: up to 60 lower case letters, digits and underscores, starting with a letter");
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("{$key}: '{$type}' is not a kind of field");
        }
        if (trim($label['en'] ?? '') === '' || trim($label['ar'] ?? '') === '') {
            throw new \InvalidArgumentException("{$key} needs a label in English and Arabic");
        }
        if ($type === self::CHOICE && $choices === []) {
            throw new \InvalidArgumentException("{$key} needs its choices");
        }
    }

    /** Why this can't be the answer, in plain words; null when it can. Nothing given is `null`. */
    public function problem(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return $this->required ? 'Answer this one.' : null;
        }

        return match ($this->type) {
            self::NUMBER => is_int($value) || is_float($value) ? null : 'It is a number.',
            self::YES_NO => is_bool($value) ? null : 'It is yes or no.',
            self::CHOICE => is_string($value) && isset($this->choices[$value]) ? null : 'Choose one of: ' . implode(', ', array_keys($this->choices)) . '.',
            default => !is_string($value) ? 'It is text.' : (mb_strlen($value) > self::LONGEST[$this->type] ? 'It is at most ' . self::LONGEST[$this->type] . ' characters.' : null),
        };
    }
}
