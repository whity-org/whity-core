<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use PHPUnit\Framework\TestCase;
use Whity\Core\Learning\Marking;

/** Design 57, section 3: the server marks the same way as the phone. */
final class MarkingTest extends TestCase
{
    public function testOneAnswerNeedsExactlyTheRightChoice(): void
    {
        $key = ['correct' => ['b']];
        self::assertTrue(Marking::isCorrect('mcq_single', $key, ['choices' => ['b']]));
        self::assertFalse(Marking::isCorrect('mcq_single', $key, ['choices' => ['a']]));
        self::assertFalse(Marking::isCorrect('mcq_single', $key, ['choices' => ['a', 'b']]));
        self::assertFalse(Marking::isCorrect('mcq_single', $key, ['choices' => []]));
        self::assertTrue(Marking::isCorrect('true_false', ['correct' => ['true']], ['choices' => ['true']]));
    }

    public function testSeveralAnswersNeedTheWholeSetAndNoMore(): void
    {
        $key = ['correct' => ['a', 'c']];
        self::assertTrue(Marking::isCorrect('mcq_multi', $key, ['choices' => ['c', 'a']]));
        self::assertTrue(Marking::isCorrect('mcq_multi', $key, ['choices' => ['a', 'c', 'a']]));
        self::assertFalse(Marking::isCorrect('mcq_multi', $key, ['choices' => ['a']]));
        self::assertFalse(Marking::isCorrect('mcq_multi', $key, ['choices' => ['a', 'b', 'c']]));
    }

    public function testANumberWithinTheToleranceIsRight(): void
    {
        $key = ['value' => 93, 'tolerance' => 1, 'unit' => 'mmHg'];
        self::assertTrue(Marking::isCorrect('numeric', $key, ['value' => 93]));
        self::assertTrue(Marking::isCorrect('numeric', $key, ['value' => 92]));
        self::assertTrue(Marking::isCorrect('numeric', $key, ['value' => 93.9]));
        self::assertFalse(Marking::isCorrect('numeric', $key, ['value' => 94.5]));
        self::assertFalse(Marking::isCorrect('numeric', ['value' => 2], ['value' => 2.1]));
        self::assertTrue(Marking::isCorrect('numeric', ['value' => 0.3], ['value' => 0.1 + 0.2]));
    }

    public function testMalformedAnswersAreWrongNotErrors(): void
    {
        self::assertFalse(Marking::isCorrect('mcq_single', ['correct' => ['a']], ['choices' => 'a']));
        self::assertFalse(Marking::isCorrect('mcq_single', ['correct' => ['a']], ['choices' => [1]]));
        self::assertFalse(Marking::isCorrect('numeric', ['value' => 1], ['value' => '1']));
        self::assertFalse(Marking::isCorrect('numeric', ['value' => 1], ['value' => NAN]));
        self::assertFalse(Marking::isWellFormed('mcq_multi', ['choices' => []]));
        self::assertTrue(Marking::isWellFormed('numeric', ['value' => 1.5]));
        self::assertFalse(Marking::isWellFormed('essay', ['text' => 'x']));
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Marking::isCorrect('essay', [], []);
    }
}
