<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;

/**
 * A change to the menu, its add-ons or opening hours that can't be made as
 * asked (WHIT-1520). `clientMessage` is written for the person and safe to
 * show; `extra` may name the `field` or a `code`.
 */
final class CatalogueRejectedException extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $clientMessage,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($clientMessage);
    }

    public static function notFound(string $what): self
    {
        return new self($what . ' not found', 404);
    }

    /**
     * @param string|null $code what a screen words the refusal by (#3480)
     * @param array<string, int|string> $values what those words need
     */
    public static function field(string $field, string $message, ?string $code = null, array $values = []): self
    {
        return new self($message, 422, ['field' => $field] + ($code === null ? [] : ['code' => $code]) + $values);
    }

    /**
     * Text in English and Arabic; a bare string is English.
     *
     * @return array<string, string>
     */
    public static function text(mixed $raw, string $field, int $max, bool $required = true): array
    {
        if (!$required && ($raw === null || $raw === '' || $raw === [])) {
            return [];
        }
        try {
            return LocalizedText::normalize($raw, $field, 'en', LocalizedText::BILINGUAL, $max, $required);
        } catch (LocalizedTextRejected $e) {
            throw self::field($field, $e->getMessage(), $e->details['code'] ?? null, isset($e->details['max']) ? ['max' => $e->details['max']] : []);
        }
    }
}
