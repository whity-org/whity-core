<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

/**
 * A translation whose words change with its number (#3481):
 *
 *     {days: one يوم واحد | two يومان | few # أيام | many # يومًا | other # يوم}
 *
 * The screens pick the form (`packages/features/src/i18n/numberForms.ts`). The
 * server fills its own `{days}` after it has asked for the words, so it reads the
 * `other` form with the plain hole in it, as if the string had no forms.
 */
final class NumberForms
{
    /** The space after the colon keeps `{SEQ:4}` a pattern of its own. */
    private const HOLE = '/\{(\w+): ([^{}]*)\}/u';

    /** The string with every hole plain. */
    public static function plain(string $text): string
    {
        if (!str_contains($text, ': ') || !str_contains($text, '{')) {
            return $text;
        }

        return preg_replace_callback(self::HOLE, static function (array $hole): string {
            $other = null;
            foreach (explode('|', $hole[2]) as $part) {
                if (preg_match('/^(zero|one|two|few|many|other)(?: (.*))?$/su', trim($part), $form) !== 1) {
                    return $hole[0];
                }
                if ($form[1] === 'other') {
                    $other = $form[2] ?? '';
                }
            }

            return $other === null ? $hole[0] : str_replace('#', '{' . $hole[1] . '}', $other);
        }, $text) ?? $text;
    }
}
