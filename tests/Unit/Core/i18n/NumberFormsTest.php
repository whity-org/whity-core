<?php

declare(strict_types=1);

namespace Tests\Unit\Core\i18n;

use PHPUnit\Framework\TestCase;
use Whity\Core\i18n\NumberForms;
use Whity\Core\i18n\TranslationKeyExtractor;

/** #3481: a translation that changes with its number, and what the server reads of it. */
final class NumberFormsTest extends TestCase
{
    public function testTheServerReadsTheOtherFormWithAPlainHole(): void
    {
        self::assertSame(
            'بعد {days} يوم من {place}',
            NumberForms::plain('بعد {days: one يوم واحد | two يومين | few # أيام | many # يومًا | other # يوم} من {place}'),
        );
    }

    public function testOtherPatternsAreLeftAlone(): void
    {
        foreach (['{SEQ:4}', '{ANSWER:question|yes=A|no=B}', '{n: some words}', '{n: one a day}', 'Note: {n}'] as $text) {
            self::assertSame($text, NumberForms::plain($text));
        }
    }

    /**
     * Forms only show where the screen hands the number to `t()`. Anywhere else the
     * `other` form shows for every number, which reads worse than one chosen by hand.
     */
    public function testEveryTextWithFormsIsGivenItsNumber(): void
    {
        $base    = dirname(__DIR__, 4);
        $sources = [];
        $server  = '';
        foreach (TranslationKeyExtractor::SOURCE_ROOTS as $root) {
            if (!is_dir("{$base}/{$root}")) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$base}/{$root}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                $text = (string) file_get_contents($file->getPathname());
                if ($file->getExtension() === 'php') {
                    $server .= str_contains($text, TranslationKeyExtractor::KEYS_TAG) ? $text : '';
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
                self::assertDoesNotMatchRegularExpression('/^\s*\*\s+' . preg_quote($key, '/') . ' = /m', $server, "{$key} is filled in by the server");
                foreach ($holes[1] as $name) {
                    self::assertTrue(self::isGiven($sources, $key, $name), basename($file) . ": no call of {$key} hands in {$name}");
                }
            }
        }
        self::assertGreaterThan(100, $checked);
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
