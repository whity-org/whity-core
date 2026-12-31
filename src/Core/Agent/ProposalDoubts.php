<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * What an assistant says about its own request, for the person who decides it
 * (WHIT-2192): what it didn't check, and its best reason against.
 *
 * Its own words, so nothing here is relied on: they change neither what runs nor
 * what the person's approval stands for, and anything unusable is left out
 * rather than costing the assistant its call.
 */
final class ProposalDoubts
{
    public const MAX_LENGTH = 300;

    private function __construct(public readonly ?string $notChecked, public readonly ?string $against)
    {
    }

    public static function from(mixed $sent): self
    {
        $sent = is_array($sent) ? $sent : [];

        return new self(self::text($sent['notChecked'] ?? null), self::text($sent['against'] ?? null));
    }

    /** One line of plain text, cut to length; null when there is nothing to read. */
    private static function text(mixed $value): ?string
    {
        $text = self::line($value);
        if ($text !== null && mb_strlen($text) > self::MAX_LENGTH) {
            $text = rtrim(mb_substr($text, 0, self::MAX_LENGTH - 1)) . '…';
        }

        return $text;
    }

    /** What an assistant wrote, as one line of plain text of any length; null when there is nothing to read. */
    public static function line(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        // Controls, and the marks that turn the direction of what stands after them.
        $text = trim(preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\s]+/u', ' ', $value) ?? '');

        return $text === '' ? null : $text;
    }
}
