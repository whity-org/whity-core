<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Chat\IncomingText;

/** What programs that post to Slack send, as words (WHIT-1501). */
final class IncomingTextTest extends TestCase
{
    /** @param array<array-key, mixed> $body */
    #[DataProvider('bodies')]
    public function testItReadsTheWords(array $body, string $expected): void
    {
        self::assertSame($expected, IncomingText::from($body));
    }

    /** @return iterable<string, array{array<array-key, mixed>, string}> */
    public static function bodies(): iterable
    {
        yield 'plain' => [['text' => " Hello\nthere "], "Hello\nthere"];
        yield 'nothing' => [[], ''];
        yield 'not words' => [['text' => ['a' => 1], 'attachments' => 'x', 'blocks' => [1, null]], ''];
        yield 'links' => [['text' => '<https://a.example/1|Order 1> <https://a.example/2> <mailto:shop@a.example|shop@a.example>'], 'Order 1 (https://a.example/1) https://a.example/2 shop@a.example'];
        yield 'calls to people' => [['text' => '<!channel> <!here|here> <@U123> <#C9|orders> <!subteam^S1|@bakers>'], '@channel @here @U123 #orders @bakers'];
        yield 'signs' => [['text' => 'a &lt; b &amp;amp; 3 < 4 > 2 <b>x</b>'], 'a < b &amp; 3 < 4 > 2 <b>x</b>'];
        yield 'attachments' => [
            ['text' => 'Build failed', 'attachments' => [['title' => 'Run 12', 'title_link' => 'https://ci.example/12', 'text' => 'Tests', 'fields' => [['title' => 'Branch', 'value' => 'main'], ['value' => 7]]], ['fallback' => 'Only this']]],
            "Build failed\nRun 12 (https://ci.example/12)\nTests\nBranch: main\n7\nOnly this",
        ];
        yield 'blocks say it in full' => [
            ['text' => 'Short', 'blocks' => [
                ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => 'New order']],
                ['type' => 'divider'],
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '*Order 7*'], 'fields' => [['type' => 'mrkdwn', 'text' => 'JOD 12.000']]],
                ['type' => 'context', 'elements' => [['type' => 'image', 'image_url' => 'https://x.example/a.png'], ['type' => 'mrkdwn', 'text' => 'Online shop']]],
                ['type' => 'actions', 'elements' => [['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open']]]],
            ]],
            "New order\n*Order 7*\nJOD 12.000\nOnline shop",
        ];
    }
}
