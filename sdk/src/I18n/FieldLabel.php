<?php

declare(strict_types=1);

namespace Whity\Sdk\I18n;

/**
 * What people call a column or a field, in English and Arabic (SDK 1.276).
 *
 * The schema-driven screens name a property from its key: `is_published`
 * becomes "Is Published", in Arabic too. Add a label to the property in your
 * route's OpenAPI `schema` and they use it instead:
 *
 *     'is_published' => ['type' => 'boolean'] + FieldLabel::of('Published', 'منشور'),
 *
 * The list, its sorting and filters, a printed or exported list, the forms and
 * the record page all show the same name. A property without a label keeps the
 * name made from its key. Older hosts ignore the label.
 *
 * Declare it on the row a list returns and on the body a create or update
 * takes. This names the field; for text people write in two languages see
 * {@see LocalizedText}. Both fit on one property.
 */
final class FieldLabel
{
    /** The OpenAPI vendor extension that names a property for people. */
    public const MARKER = 'x-whity-label';

    /**
     * The fragment to add to a property.
     *
     * With one name only, everybody reads that one.
     *
     * @return array{'x-whity-label': array{ar?: string, en: string}}
     * @throws \InvalidArgumentException when a name is blank
     */
    public static function of(string $english, ?string $arabic = null): array
    {
        if (trim($english) === '' || ($arabic !== null && trim($arabic) === '')) {
            throw new \InvalidArgumentException('A field label can\'t be blank; leave it out instead.');
        }

        return [self::MARKER => ($arabic === null ? [] : ['ar' => $arabic]) + ['en' => $english]];
    }

    /**
     * The name of a property for someone reading in `$language`, or null when
     * it has no label. The same rule as the screens: the reader's language,
     * then the other one.
     *
     * @param array<string, mixed> $property an OpenAPI property
     */
    public static function resolve(array $property, string $language): ?string
    {
        $label = $property[self::MARKER] ?? null;
        if (is_string($label)) {
            return trim($label) === '' ? null : $label;
        }

        return is_array($label) ? LocalizedText::resolve($label, $language) : null;
    }

    /**
     * Static helpers only: never instantiated.
     */
    private function __construct()
    {
    }
}
