<?php

declare(strict_types=1);

namespace Whity\Core\Text;

/**
 * Folding text so a search matches what a person meant (WHIT-783).
 *
 * Arabic is written several ways for one word: the alef with or without hamza
 * or madda, taa marbuta or haa at the end, alef maqsura or yaa, with or without
 * diacritics and tatweel. A search for "احمد" has to find "أحمد", and one for
 * "مدرسه" has to find "مدرسة". Arabic-Indic digits are folded to Western ones,
 * which is how Whity shows numbers anyway, and Latin text is lower-cased.
 *
 * Two halves that must agree: {@see self::fold()} folds the query in PHP, and
 * {@see self::sqlFold()} folds a column in SQL the same way, as nested
 * `REPLACE()` calls that PostgreSQL and SQLite both have. No extension and no
 * stored column is needed. A test runs both over the same fixtures on the real
 * engine, so they cannot drift apart unnoticed.
 *
 * The SQL half folds letters, not digits: Whity stores numbers in Western
 * digits, so folding them in every row would cost twenty more REPLACE calls for
 * nothing. Only the query's digits are folded.
 */
final class SearchText
{
    /** Letter variants folded to one form, in both halves. */
    private const LETTERS = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ة' => 'ه',
        'ى' => 'ي',
    ];

    /** Marks removed entirely, in both halves: the harakat, the superscript alef and tatweel. */
    private const REMOVED = [
        "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}", "\u{0650}", "\u{0651}", "\u{0652}",
        "\u{0670}", "\u{0640}",
    ];

    /** Arabic-Indic and Eastern Arabic-Indic digits, folded in the query only. */
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** The folded form of a query: letters, marks and digits folded, lower-cased, spaces collapsed. */
    public static function fold(string $text): string
    {
        $text = strtr($text, self::LETTERS + self::DIGITS + array_fill_keys(self::REMOVED, ''));
        $text = mb_strtolower($text, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The words of a folded text: its runs of letters and digits.
     *
     * @return list<string>
     */
    public static function words(string $folded): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * A folded word without what is only grammar: "the" and "and" written onto an
     * Arabic word, and an English plural. Loose on purpose, and never shorter than
     * three letters.
     */
    public static function stem(string $word): string
    {
        $stem = (string) preg_replace('/^(?:وال|بال|كال|فال|لل|ال)(?=\p{Arabic}{3})/u', '', $word);
        if ($stem === $word) {
            $stem = (string) preg_replace('/(?<=[a-z]{3})(?:(?<=ch|sh|x|s)es|(?<!s|u|i)s)$/', '', $word);
        }

        return $stem;
    }

    /**
     * A SQL expression folding $column the way {@see self::fold()} folds a
     * query (letters and marks; see the class note on digits). $column must be
     * a trusted identifier or expression, never user input.
     */
    public static function sqlFold(string $column): string
    {
        $expr = 'LOWER(' . $column . ')';
        foreach (self::LETTERS as $from => $to) {
            $expr = "REPLACE({$expr}, '{$from}', '{$to}')";
        }
        foreach (self::REMOVED as $mark) {
            $expr = "REPLACE({$expr}, '{$mark}', '')";
        }

        return $expr;
    }

    /**
     * {@see self::sqlFold()} for PostgreSQL alone, in one pass: what the search
     * indexes are built on, so a changed fold needs them built again.
     */
    public static function postgresFold(string $column): string
    {
        return "TRANSLATE(LOWER({$column}), '" . implode('', array_keys(self::LETTERS)) . implode('', self::REMOVED) . "', '" . implode('', self::LETTERS) . "')";
    }

    /**
     * A regular expression for PostgreSQL's `~*` matching the ways a folded word
     * is written: any of a letter's variants, with or without marks after it.
     * `_` is any one letter. The word holds letters, digits and `_` only.
     *
     * Matching a whole table this way takes a tenth of the time folding it does.
     */
    public static function unfold(string $word): string
    {
        $variants = [];
        foreach (self::LETTERS as $variant => $letter) {
            $variants[$letter] = ($variants[$letter] ?? $letter) . $variant;
        }
        $marks = '[' . implode('', self::REMOVED) . ']*';
        $pattern = '';
        foreach (mb_str_split($word) as $letter) {
            $pattern .= match (true) {
                $letter === '_'            => '.',
                isset($variants[$letter])  => "[{$variants[$letter]}]",
                default                    => $letter,
            };
            if ($letter !== '_' && preg_match('/\p{Arabic}/u', $letter) === 1) {
                $pattern .= $marks;
            }
        }

        return $pattern;
    }

    /**
     * A `LIKE` pattern matching $folded anywhere, with `%`, `_` and `\` escaped.
     * Use it with `ESCAPE '\'`: SQLite has no default escape character.
     */
    public static function containsPattern(string $folded): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $folded) . '%';
    }
}
