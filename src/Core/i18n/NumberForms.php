<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

/**
 * A translation whose words change with its number (#3481):
 *
 *     {days: one يوم واحد | two يومان | few # أيام | many # يومًا | other # يوم}
 *
 * The screens pick the form (`packages/features/src/i18n/numberForms.ts`), and
 * {@see self::fill()} picks the same one for a text the server writes. A caller that
 * hands over no number reads the `other` form with the plain hole in it, as if the
 * string had no forms, and fills `{days}` itself.
 */
final class NumberForms
{
    /** The space after the colon keeps `{SEQ:4}` a pattern of its own. */
    private const HOLE = '/\{(\w+): ([^{}]*)\}/u';

    /** The string with every hole plain. */
    public static function plain(string $text): string
    {
        return self::forms($text, [], '');
    }

    /**
     * The string with each number in its place, in the form its language gives it.
     * Holes nobody hands a number for stay, plain.
     *
     * Fill a text before names and titles are joined to it: what a person typed may
     * look like a hole too.
     *
     * @param array<string, int|float|string> $numbers by hole; a string is a number already written out (`1,234`)
     */
    public static function fill(string $text, array $numbers, string $language): string
    {
        $plain = [];
        foreach ($numbers as $name => $number) {
            $plain['{' . $name . '}'] = (string) $number;
        }

        return strtr(self::forms($text, $numbers, $language), $plain);
    }

    /**
     * Which form a number takes: what `Intl.PluralRules` answers on the screens.
     * Written out because `intl` is not in the image the server runs in. Languages
     * other than Arabic have one and other here, as English does.
     */
    private static function rule(int|float|string $number, string $language): string
    {
        $text = trim(str_replace(',', '', (string) $number));
        if (!is_numeric($text) || fmod((float) $text, 1.0) !== 0.0) {
            return 'other';
        }
        $n = abs((float) $text);
        if (strtolower(substr($language, 0, 2)) !== 'ar') {
            return $n === 1.0 ? 'one' : 'other';
        }
        $last = fmod($n, 100.0);

        return match (true) {
            $n === 0.0 => 'zero',
            $n === 1.0 => 'one',
            $n === 2.0 => 'two',
            $last >= 3.0 && $last <= 10.0 => 'few',
            $last >= 11.0 => 'many',
            default => 'other',
        };
    }

    /** @param array<string, int|float|string> $numbers */
    private static function forms(string $text, array $numbers, string $language): string
    {
        if (!str_contains($text, ': ') || !str_contains($text, '{')) {
            return $text;
        }

        return preg_replace_callback(self::HOLE, static function (array $hole) use ($numbers, $language): string {
            $forms = [];
            foreach (explode('|', $hole[2]) as $part) {
                if (preg_match('/^(zero|one|two|few|many|other)(?: (.*))?$/su', trim($part), $form) !== 1) {
                    return $hole[0];
                }
                $forms[$form[1]] = $form[2] ?? '';
            }
            if (!isset($forms['other'])) {
                return $hole[0];
            }
            $number = $numbers[$hole[1]] ?? null;

            return $number === null
                ? str_replace('#', '{' . $hole[1] . '}', $forms['other'])
                : str_replace('#', (string) $number, $forms[self::rule($number, $language)] ?? $forms['other']);
        }, $text) ?? $text;
    }
}
