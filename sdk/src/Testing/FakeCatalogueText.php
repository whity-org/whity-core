<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Catalogue\CatalogueRejected;

/** A name as the catalogue's fakes take it: text, or text by language, kept in the order of the languages' codes as on the host (SDK 1.208). */
final class FakeCatalogueText
{
    /** @return array<string, string> */
    public static function of(mixed $raw, string $field): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            return ['en' => trim($raw)];
        }
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $language => $text) {
                if (is_string($language) && is_string($text) && trim($text) !== '') {
                    $out[$language] = trim($text);
                }
            }
            if ($out !== []) {
                ksort($out);

                return $out;
            }
        }

        throw new CatalogueRejected($field . ' is needed', 422, $field);
    }
}
