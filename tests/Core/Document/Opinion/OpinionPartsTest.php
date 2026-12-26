<?php

declare(strict_types=1);

namespace Tests\Core\Document\Opinion;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Opinion\OpinionParts;

/** WHIT-1864: an opinion part by part, and as the one note the ordinary page shows. */
final class OpinionPartsTest extends TestCase
{
    public function testAnOpinionWrittenAsOneText(): void
    {
        self::assertSame([null, 'Too low.', 'Too low.'], self::whole([self::note('original', 'Too low.')]));
        self::assertSame(['kept', 'Too low.', 'Too low.'], self::whole([self::note('original', 'Too low.'), self::note('edited', 'Raise it.'), self::note('kept', 'Too low.')]));
        self::assertSame(['edited', 'Raise it.', 'Too low.'], self::whole([self::note('original', 'Too low.'), self::note('edited', 'Raise it.')]));
        self::assertSame(['removed', null, 'Too low.'], self::whole([self::note('original', 'Too low.'), self::note('removed', null)]));
        // Only "good as it is": nothing was written, and nothing is to be decided.
        self::assertSame([null, null, null], self::whole([]));
    }

    public function testEachPartIsDecidedByItself(): void
    {
        $written = [self::note('original', 'Too low.', 'money', ['en' => 'Money', 'ar' => 'المال']), self::note('original', 'لا بأس.', 'people', ['en' => 'People', 'ar' => 'المشاركون']), self::note('original', 'Well done.', '')];
        self::assertSame([null, "Money\nToo low.\n\nالمشاركون\nلا بأس.\n\nWell done.", "Money\nToo low.\n\nالمشاركون\nلا بأس.\n\nWell done."], self::whole($written));

        $some = [...$written, self::note('kept', 'Too low.', 'money'), self::note('removed', null, 'people')];
        self::assertSame(['kept', 'removed', null], array_column(OpinionParts::of($some), 'decision'));
        self::assertNull(self::whole($some)[0], 'One part is still open.');

        $all = [...$some, self::note('edited', 'Good work.', '')];
        self::assertSame(['Too low.', null, 'Good work.'], array_column(OpinionParts::of($all), 'text'));
        self::assertSame(['edited', "Money\nToo low.\n\nGood work."], array_slice(self::whole($all), 0, 2));
    }

    public function testAChoiceAboutAllOfItCountsForEveryPart(): void
    {
        $written = [self::note('original', 'A', 'a'), self::note('original', 'B', 'b')];
        self::assertSame(['kept', 'kept'], array_column(OpinionParts::of([...$written, self::note('removed', null, 'b'), self::note('kept', "A\n\nB")]), 'decision'));
        self::assertSame([null, null], array_column(OpinionParts::of([...$written, self::note('removed', null)]), 'text'));

        // One new text for all of it: the first part carries it, the others are gone.
        $edited = OpinionParts::of([...$written, self::note('edited', 'Both.')]);
        self::assertSame(['Both.', null], array_column($edited, 'text'));
        self::assertSame(['edited', 'Both.'], array_slice(self::whole([...$written, self::note('edited', 'Both.')]), 0, 2));
        // And a part can be taken up again after that.
        self::assertSame(['Both.', 'B'], array_column(OpinionParts::of([...$written, self::note('edited', 'Both.'), self::note('kept', 'B', 'b')]), 'text'));
    }

    /**
     * @param array<string, string>|null $title
     * @return array{kind: string, body: ?string, by: ?int, at: string, part: ?string, title: array<string, string>|null}
     */
    private static function note(string $kind, ?string $body, ?string $part = null, ?array $title = null): array
    {
        return ['kind' => $kind, 'body' => $body, 'by' => 1, 'at' => '2026-12-21 09:00:00', 'part' => $part, 'title' => $title];
    }

    /**
     * @param list<array{kind: string, body: ?string, by: ?int, at: string, part?: ?string, title?: array<string, string>|null}> $history
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private static function whole(array $history): array
    {
        $whole = OpinionParts::whole(OpinionParts::of($history));

        return [$whole['decision'], $whole['text'], $whole['original']];
    }
}
