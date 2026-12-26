<?php

declare(strict_types=1);

namespace Whity\Sdk\Settings;

/**
 * Your answer to a {@see SettingChange} (SDK 1.284, WHIT-2114): fine, a
 * warning the person must confirm before it is saved, or a refusal. Say why
 * in plain words, in English and, when you have it, Arabic; the person reads
 * the one in their language.
 */
final class SettingAnswer
{
    public const FINE = 'fine';
    public const WARN = 'warn';
    public const REFUSE = 'refuse';

    private function __construct(
        public readonly string $kind,
        public readonly string $en = '',
        public readonly ?string $ar = null,
    ) {
    }

    public static function fine(): self
    {
        return new self(self::FINE);
    }

    /** Saved only after the person confirms, having read this. */
    public static function warn(string $en, ?string $ar = null): self
    {
        return new self(self::WARN, $en, $ar);
    }

    /** Not saved. Tell the person what to do first, such as "Clear the limits first". */
    public static function refuse(string $en, ?string $ar = null): self
    {
        return new self(self::REFUSE, $en, $ar);
    }

    /** The words for a reader of $language, English when there are none in it. */
    public function message(string $language): string
    {
        return str_starts_with(strtolower($language), 'ar') && $this->ar !== null && $this->ar !== '' ? $this->ar : $this->en;
    }
}
