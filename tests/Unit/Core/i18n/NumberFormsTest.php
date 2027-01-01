<?php

declare(strict_types=1);

namespace Tests\Unit\Core\i18n;

use PHPUnit\Framework\TestCase;
use Whity\Core\i18n\NumberForms;
use Whity\Core\i18n\TranslationKeyExtractor;

/** #3481: a translation that changes with its number, on the server. Whole sentences: {@see ServerCountsInArabicTest}. */
final class NumberFormsTest extends TestCase
{
    public function testTheServerReadsTheOtherFormWithAPlainHole(): void
    {
        self::assertSame(
            'بعد {days} يوم من {place}',
            NumberForms::plain('بعد {days: one يوم واحد | two يومين | few # أيام | many # يومًا | other # يوم} من {place}'),
        );
    }

    /** The screens read the same table, so both pick the same form. */
    public function testTheServerPicksTheFormTheScreensDo(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/packages/features/src/i18n/__tests__/number-forms.json'), true);
        self::assertGreaterThan(15, count($table['ar']));
        foreach ($table['ar'] as [$days, $words]) {
            self::assertSame($words, NumberForms::fill($table['text'], ['days' => $days], 'ar'));
        }
        self::assertSame('بعد 1,011 يومًا', NumberForms::fill($table['text'], ['days' => '1,011'], 'ar-JO'));
    }

    public function testOtherLanguagesHaveOneAndOther(): void
    {
        $text = '{n: one # file | other # files}, {n} of {max} in {place}';
        self::assertSame('1 file, 1 of 3 in {place}', NumberForms::fill($text, ['n' => 1, 'max' => 3], 'en'));
        self::assertSame('0 files, 0 of 3 in {place}', NumberForms::fill($text, ['n' => 0, 'max' => 3], 'en'));
    }

    public function testOtherPatternsAreLeftAlone(): void
    {
        foreach (['{SEQ:4}', '{ANSWER:question|yes=A|no=B}', '{n: some words}', '{n: one a day}', 'Note: {n}'] as $text) {
            self::assertSame($text, NumberForms::plain($text));
            self::assertSame($text === 'Note: {n}' ? 'Note: 1' : $text, NumberForms::fill($text, ['n' => 1], 'ar'));
        }
    }

    /**
     * Forms only show where the screen hands the number to `t()`, or the server to
     * {@see \Whity\Core\i18n\ServerLabels::label()}. Anywhere else the
     * `other` form shows for every number, which reads worse than one chosen by hand.
     */
    public function testEveryTextWithFormsIsGivenItsNumber(): void
    {
        $base    = dirname(__DIR__, 4);
        $sources = [];
        $server  = '';
        $php     = [];
        foreach (TranslationKeyExtractor::SOURCE_ROOTS as $root) {
            if (!is_dir("{$base}/{$root}")) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$base}/{$root}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                $text = (string) file_get_contents($file->getPathname());
                if ($file->getExtension() === 'php') {
                    $server .= str_contains($text, TranslationKeyExtractor::KEYS_TAG) ? $text : '';
                    $php[] = $text;
                } elseif (in_array($file->getExtension(), ['ts', 'tsx'], true) && !str_contains($file->getPathname(), '__tests__')) {
                    $sources[] = $text;
                }
            }
        }

        $checked = 0;
        foreach (glob("{$base}/database/i18n/*/*.json") ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true)['keys'] as $key => $text) {
                preg_match_all('/\{(\w+): (?:zero|one|two|few|many|other) /', $text, $holes);
                if ($holes[1] === []) {
                    continue;
                }
                $checked++;
                if (preg_match('/^\s*\*\s+' . preg_quote($key, '/') . ' = /m', $server) === 1) {
                    self::assertTrue(self::isHandedOver($php, $key), "{$key} is filled in by the server, which hands over no number");
                    continue;
                }
                foreach ($holes[1] as $name) {
                    self::assertTrue(self::isGiven($sources, $key, $name), basename($file) . ": no call of {$key} hands in {$name}");
                }
            }
        }
        self::assertGreaterThan(100, $checked);
    }

    /** @param list<string> $php */
    private static function isHandedOver(array $php, string $key): bool
    {
        // The call ends with the key, the English words and the numbers.
        $call = '/\'' . preg_quote($key, '/') . '\',\s*\'[^\']*\',\s*(?:\$numbers|\[\')/';

        return array_filter($php, static fn (string $text): bool => preg_match($call, $text) === 1) !== [];
    }

    /** @param list<string> $sources */
    private static function isGiven(array $sources, string $key, string $name): bool
    {
        $call = '/\(\s*(?:\/\/[^\n]*\n\s*)?[\'"]' . preg_quote($key, '/') . '[\'"]\s*,(.{0,900})/s';
        foreach ($sources as $source) {
            if (!str_contains($source, $key) || preg_match_all($call, $source, $calls) < 1) {
                continue;
            }
            foreach ($calls[1] as $rest) {
                // The words themselves hold `{name}`, so they come out first.
                $rest = (string) preg_replace('/([\'"`])(?:\\\\.|(?!\1).)*\1/s', '', $rest);
                if (preg_match('/^[^{;]*\{[^}]*\b' . $name . '\b/s', $rest) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
