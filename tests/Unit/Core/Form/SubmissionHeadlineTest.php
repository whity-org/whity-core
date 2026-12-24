<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Form;

use PHPUnit\Framework\TestCase;
use Whity\Core\Form\SubmissionHeadline;

/** WHIT-1858: what one application is about. */
final class SubmissionHeadlineTest extends TestCase
{
    /**
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    private static function fields(array $keys, string $type = 'text'): array
    {
        return array_map(static fn (string $key): array => ['field_key' => $key, 'field_type' => $type], $keys);
    }

    public function testItIsTheFirstTitleTheFormAsksForThatHasAnAnswer(): void
    {
        $fields = self::fields(['name', 'job_title_code', 'project_title', 'title']);

        self::assertSame('Orbit study', SubmissionHeadline::of($fields, ['name' => 'Huda', 'project_title' => " Orbit\n study ", 'title' => 'Other']));
        self::assertSame('Other', SubmissionHeadline::of($fields, ['project_title' => '  ', 'title' => 'Other']));
    }

    public function testNothingIsGuessedFromAFormThatAsksForNoTitle(): void
    {
        self::assertNull(SubmissionHeadline::of(self::fields(['name', 'subtitles']), ['name' => 'Huda', 'subtitles' => 'x']));
        self::assertNull(SubmissionHeadline::of(self::fields(['title'], 'select'), ['title' => 'dr']));
        self::assertNull(SubmissionHeadline::of(self::fields(['title']), ['title' => ['a']]));
        self::assertNull(SubmissionHeadline::of(self::fields(['title']), null));
    }

    public function testAVeryLongOneIsCut(): void
    {
        $said = SubmissionHeadline::of(self::fields(['title']), ['title' => str_repeat('ب', 400)]);

        self::assertSame(200, mb_strlen((string) $said));
        self::assertStringEndsWith('…', (string) $said);
    }
}
