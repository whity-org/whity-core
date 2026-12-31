<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;

/**
 * The bilingual text of the catalog (WHIT-1472, section 44 §4): names,
 * summaries, includes, excludes and limits in English and Arabic, stored as
 * LocalizedText JSON. A bare string is English. The customer's contract is
 * read in either language, so publishing needs both wherever there is text
 * ({@see self::missingArabic()}).
 */
final class ProposalText
{
    /**
     * Required text, such as a name.
     *
     * @return array<string, string>
     */
    public static function required(mixed $raw, string $field, int $max): array
    {
        try {
            $text = LocalizedText::label($raw, $field);
        } catch (LocalizedTextRejected $e) {
            throw ProposalsRejectedException::field($field, $e->getMessage(), code: $e->details['code'] ?? null, more: isset($e->details['max']) ? ['max' => $e->details['max']] : []);
        }

        return self::bounded($text, $field, $max);
    }

    /**
     * Text that may be left out; null or blank is none.
     *
     * @return array<string, string>
     */
    public static function optional(mixed $raw, string $field, int $max): array
    {
        if ($raw === null || $raw === [] || (is_string($raw) && trim($raw) === '')) {
            return [];
        }
        if (is_array($raw) && array_filter($raw, static fn (mixed $v): bool => is_string($v) && trim($v) !== '') === []) {
            return [];
        }

        return self::required($raw, $field, $max);
    }

    /** @param array<string, string> $text */
    public static function encode(array $text): ?string
    {
        return $text === [] ? null : LocalizedText::encode($text);
    }

    /** @return array<string, string> */
    public static function decode(mixed $stored): array
    {
        return LocalizedText::decode($stored);
    }

    /**
     * The fields among these that have text in one language and not the other.
     *
     * @param array<string, array<string, string>> $fields
     * @return list<string>
     */
    public static function missingArabic(array $fields): array
    {
        $missing = [];
        foreach ($fields as $field => $text) {
            if ($text === []) {
                continue;
            }
            if (trim($text['en'] ?? '') === '' || trim($text['ar'] ?? '') === '') {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, string> $text
     * @return array<string, string>
     */
    private static function bounded(array $text, string $field, int $max): array
    {
        foreach ($text as $value) {
            if (mb_strlen($value) > $max) {
                throw ProposalsRejectedException::field($field, $field . ' is at most ' . number_format($max) . ' characters', code: 'text_long', more: ['max' => $max]);
            }
        }

        return $text;
    }
}
