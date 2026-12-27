<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Agent;

use PHPUnit\Framework\TestCase;
use Whity\Core\Agent\HeldBack;
use Whity\Core\Agent\NotSentNotice;

/**
 * The notices say what is true for every kind that waits (WHIT-2154): an order
 * is never sent to the supplier, so "it was not sent" would promise that it is.
 */
final class NotSentNoticeWordsTest extends TestCase
{
    public function testEveryReasonHasWordsInBothLanguagesThatNeverSaySent(): void
    {
        $words = (new \ReflectionClassConstant(NotSentNotice::class, 'WHY'))->getValue();
        self::assertIsArray($words);
        foreach ((new \ReflectionClass(HeldBack::class))->getConstants() as $reason) {
            if ($reason === HeldBack::PERSON_OUT) {
                continue; // The administrators are told instead.
            }
            self::assertArrayHasKey($reason, $words);
            [$en, $ar] = $words[$reason];
            self::assertDoesNotMatchRegularExpression('/\b(sent|went out|go)\b/i', $en);
            self::assertDoesNotMatchRegularExpression('/يُرسل|أُرسل|إرسال/u', $ar);
        }
    }
}
